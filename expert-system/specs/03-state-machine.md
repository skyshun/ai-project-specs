# 核心状态机与随机抽取算法工程规范 (03-state-machine.md)

## 一、 专家生命周期状态机 (`n_expert.status`)

### 1. 状态枚举定义
- `unsubmitted`：待完善资料（C 端两步渐进式轻量建账后初始状态，不产生空白待审版本，不可被抽取）
- `pending_audit`：待审核（首次提交完整入驻申报或批量导入待审核状态）
- `normal`：正常（唯一可进入抽取候选池的状态）
- `rejected`：审核驳回
- `suspended`：暂停抽取（手动暂停或连续3次差评自动触发）
- `blacklisted`：黑名单（禁止登录，仅超管可见）
- `removed`：已移出（终态不可逆，禁止登录，仅超管只读可查）

### 2. 合法状态流转表
| 当前状态 | 触发动作 | 执行角色 | 目标状态 | 关键前置校验与副作用 |
| :--- | :--- | :--- | :--- | :--- |
| `unsubmitted` | 首次提交入驻申报资料 | `expert` | `pending_audit` | 写入首个 `n_expert_version`（`submit_type='register', version_no=1, audit_status='pending'`），主档 `has_pending_version=1`，绝不覆盖主档生效字段 |
| `pending_audit` | 审核通过 | `auditor` / `super_admin` | `normal` | 写入 `op_log`；发送审核通过站内信 |
| `pending_audit` | 审核驳回 | `auditor` / `super_admin` | `rejected` | `audit_opinion` 必填；发送驳回短信/站内信 |
| `rejected` | 重新提交资料 | `expert` | `pending_audit` | 写入新 `n_expert_version` 记录 |
| `normal` | 提交资料修改 | `expert` | `normal` | **不改主档状态**；写入 `n_expert_version` (`pending`)，主档 `has_pending_version=1` |
| `normal` | 暂停抽取 | `auditor` / `super_admin` | `suspended` | 写入 `op_log` |
| `normal` | 连续 N 次差评(<60分) | `system` | `suspended` | 评分提交后触发；`consecutive_low_score >= 3` 时自动变更并通知审核员 |
| `suspended` | 恢复抽取资格 | `auditor` / `super_admin` | `normal` | 重置 `consecutive_low_score = 0`；写入 `op_log` |
| `normal`/`suspended` | 拉入黑名单 | `super_admin` | `blacklisted` | 强制使该专家所有登录 Token 失效；写入 `op_log` |
| `blacklisted` | 恢复入库 | `super_admin` | `normal` | 必须填写恢复审批说明并写入 `op_log` |
| `normal`/`suspended` | 移出专家库 | `super_admin` | `removed` | **不可逆终态**；强制 Token 失效；写入 `op_log` |

---

## 二、 抽取任务状态流转 (`n_extract_task.task_status`)

### 1. 单向流转链路
`draft` (草稿) $\rightarrow$ `pending_review` (待复核) $\rightarrow$ `archived` (已归档) $\rightarrow$ `notified` (已通知) $\rightarrow$ `scoring` (评分中) $\rightarrow$ `completed` (已完结)

### 2. 流转与回退约束
- **唯一允许回退**：`pending_review` $\rightarrow$ `draft`（经办人对未归档结果不满意，清空明细重新发起随机抽取，操作写入 `op_log`）。
- **归档锁定铁律**：一旦流转至 `archived` 及后续状态，API 层强制禁止 `DELETE` 任何任务或明细记录，禁止修改抽取条件与名单快照。
- **自动完结规则**：当任务处于 `scoring` 状态，且所有 `is_active_main = 1` 的有效主选专家均已提交评分记录后，系统自动将任务推进至 `completed`。

---

## 三、 考前随机抽取核心算法伪代码 (`ExtractEngineService`)

### Step 1：候选池SQL硬过滤
筛选基础集合 $Pool_0$：
1. `n_expert.status = 'normal'`
2. 满足前端传入的组合条件：`major_category_id`（精确）、`title_code`（可选）、`region`（可选）、`tag_ids`（通过 `n_expert_tag` 交集或并集匹配，按原型为多标签组合筛选）。
3. 排除同项目已抽取人员：`expert_id NOT IN (SELECT expert_id FROM n_extract_item WHERE project_id = :project_id)`。
4. 若 `high_score_priority == 1`：追加硬过滤条件 `avg_score >= :high_score_threshold`（默认 `90.0`）。

### Step 2：双入口回避过滤（内存/SQL联查）
对 $Pool_0$ 中的每位专家 $E$ 执行冲突检测：
1. **自动剔除规则（命中即移出候选池）**：
   - 专家工作单位规范化后（`trim` + 全角转半角） $\in$ 任务录入的【被考单位清单】；
   - 专家声明的 `n_avoidance(type='unit')` $\in$ 任务录入的【被考单位清单】；
   - 专家自身 `id_card_hash` $\in$ 任务录入的【被考人员身份证哈希清单】；
   - 专家声明的 `n_avoidance(type='person')` 匹配到任务录入的【被考人员】（有身份证号则比对哈希；无身份证号则比对 `姓名 + 单位` 完全一致）。
2. **疑似提示规则（不自动剔除，生成 `warning_list` 供复核页高亮展示）**：
   - 专家工作单位或回避单位与【被考单位清单】存在子串包含关系（模糊命中）；
   - 专家声明的回避人员（无身份证号）与【被考人员】仅“姓名相同但单位不同”。

### Step 3：前置人数校验与可复算伪随机抽取
1. 设过滤后最终有效候选池为 $Pool_{valid}$，其数量为 $K$。
2. **人数不足阻断**：若 $K < (N + M)$，立即中断抛出业务异常：`有效候选专家仅 {K} 人，不足所需的 {N+M} 人，请放宽筛选条件或调整人数`。
3. **可复算随机算法**：
   - 生成唯一随机种子 `seed`（如 `bin2hex(random_bytes(16))`）。
   - 使用确定性伪随机数生成器（如 PHP `mt_srand(crc32($seed))` 配合 Fisher-Yates 洗牌算法）对按 `expert_id ASC` 排序的 $Pool_{valid}$ 进行确定性洗牌。
   - 取前 $N$ 名写入 `n_extract_item`（`pool_type = 'main'`, `sort_order = 1..N`, `is_active_main = 1`）。
   - 取第 $N+1$ 至 $N+M$ 名写入 `n_extract_item`（`pool_type = 'backup'`, `sort_order = 1..M`, `is_active_main = 0`）。

### Step 4：复核剔除与履职请假候补自动顺延事务
当主选明细 `item_A` 被标记剔除（`review`）或登记请假（`duty_leave`）时，在数据库悲观锁事务中执行：
1. 查询当前任务中 `pool_type = 'backup' AND is_eliminated = 0 AND is_active_main = 0` 且 `sort_order` 最小的一条候补记录 `item_B`。
2. 若不存在可用 `item_B`：抛出提示 `候补名单已用尽，请使用【追加补抽】功能补充名额`。
3. 更新 `item_A`：`is_active_main = 0`, `is_eliminated = 1`, `replaced_by_item_id = item_B.item_id`。
4. 更新 `item_B`：`is_active_main = 1`（正式转正为主选）。
5. 写入 `n_op_log` 记录顺延轨迹。