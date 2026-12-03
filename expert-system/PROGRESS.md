# 专家库管理系统 — 研发进度看板 (PROGRESS.md)

## 一、 当前状态总览
- **当前所处阶段**：🎉 **Phase 0 ~ Phase 6 全部 24 项研发任务（含 C+B 双端全流程闭环）100% 完成验收！** 专家端 (C端) 官网门户、两步渐进式实名建账与双通道登录、四分区动态入驻与双版本填报、个人中心后端契约及移动端+PC端全量自适应工作台已全部交付并通过 C+B 全链路端到端验收。
- **已完成 Task（Phase 0 ~ Phase 6 共 24 项，100%）**：
  - `T0.1` ~ `T5.3`（Phase 0 ~ Phase 5 管理端与核心引擎共 19 项 Task 100% 完成验收）
  - `T6.1` 专家端 (C端) 工程底座、官网首页门户与视觉配图体系（政务蓝+暖橙点缀，含 4 张定制配图与双入口编译验收）
  - `T6.2` 专家端注册入驻引导与双通道安全登录（方案 B 两步渐进式建账消除空白待审单 + 手机号/18位身份证国标 MOD 11-2 前后端双重严格校验 + 验证码/密码双通道登录与 5 次失败锁定 30 分钟 + 短信重置密码解锁）
  - `T6.3` 专家入驻申报与双版本信息填报中心（零硬编码全量动态字典与多级专业分类树 + 四分区表单 + 身份证提取性别/出生年月 + PDF/JPG/PNG ≤10MB 证书上传 + 回避申报与身份证 MOD 11-2 校验 + 驳回原因高亮自动回填 + 字段级 Diff 查看 + 本地草稿防丢暂存）
  - `T6.4` 专家端个人中心后端契约补齐（受邀任务可见性隔离、线上履职确认/请假悲观锁候补自动顺延与通知/`op_log`、C-09 历史四维评分及评语脱敏档案、站内信防越权已读与一键全读、登录态安全改密）
  - `T6.5` 专家端个人中心前端工作台与 C+B 双端全链路联调验收（`src/viewsindex/center/` 移动端+PC端全量自适应工作台 + `pnpm build` 双入口 0 错误构建 + `test:e2e-t65` C→B→C 端到端 20/20 全通过）
- **当前待执行 Task**：无（Phase 0 ~ Phase 6 Backlog 已全部清零，进入上线部署与后续迭代期）
- **业务确认项（已与用户确认落地）**：
  - C-01 单位模糊匹配人工复核提示：启用（已在 T3.1 落地 unit_fuzzy 与 person_same_name 实时高亮告警）
  - C-03 高分优先阈值：默认 90 分（后台字典可配，T3.1 已支持自定义与硬过滤）
  - C-04 证件号后 4 位冗余展示：保留
  - C-05 专业分类层级：数据库按树形建表，前端支持树形展开与父级向下穿透联动
  - C-06 评分步长：1 分
  - C-07 专家端入驻流程模式（已确认）：采用**方案 B“两步渐进式入驻（手机号+短信验证码极速建账 → 登录态自动跳转独立分步入驻信息填报向导）”**
  - C-08 专家端官网配图方案（已确认）：AI 直接生成高清政务蓝橙插画并归档于 `frontend/src/assets/images/portal/`，经 `portalAssets.ts` 统一声明便于随时替换
  - C-09 专家端查看评分与评语脱敏规则（默认建议）：向专家本人展示历次任务总分、四维得分及评语，后台打分经办人匿名展示为“考务评价组”
  - C-10 专家端 (C端) 页面目录规范（已确认）：所有官网与专家端页面统一存放在 `frontend/src/viewsindex/` 目录（如 `home/`、`auth/`、`onboarding/`、`center/`），公共底座（api/store/router/layout/utils/config）留存 `frontend/src/portal/`，严禁再向 `portal/views/` 写入页面
  - C-11 专家端 (C端) 移动端 + PC 端全量自适应规范（已确认）：鉴于手机端访问占比高，官网首页及所有后续专家端页面（入驻填报、个人中心、履职反馈、评分查看等）必须同步做好移动端（360px~768px，含底部快捷 TabBar、iOS 安全区适配、手机首屏直达表单、大触控热区）与 PC 端响应式自适应

## 二、 分阶段任务清单 (Backlog)
### Phase 0：契约与底座 (已完成 100%)
- [x] **T0.1** 初始化前后端工程目录、环境变量模板、AES/HMAC 加解密工具类、统一异常处理与 `op_log` 审计中间件
- [x] **T0.2** 基于《设计图表集》E-R 图编写完整 MySQL DDL 建表脚本（13张核心表）及 6 类基础字典初始 Seed SQL
- [x] **T0.3** 输出完整 `openapi.yaml` 接口契约文档，实现 4 类角色（专家/审核员/经办人/超管）JWT 鉴权与 RBAC 权限拦截

### Phase 1：专家入库与双版本审核 (已完成 100%)
- [x] **T1.1** 专家端注册与双通道登录（验证码/密码 + 5次失败锁定30分钟 + 身份证防重）
- [x] **T1.2** 专家信息填报与双版本流转（修改写入 `pending` + 生成字段级 Diff JSON）
- [x] **T1.3** 后台专家库列表（脱敏展示/多条件检索）与 Excel 批量导入（24列模板、部分成功+错误明细导出）
- [x] **T1.4** 后台专家审核中心（含回避信息变更置顶、同屏字段级 Diff 渲染、通过覆写/驳回通知）

### Phase 2：标签与专业分类管理 (已完成 100%)
- [x] **T2.1** 标签字典维护（内置3类+自定义）与专家多标签批量绑定
- [x] **T2.2** 专业分类树形维护接口与前端筛选联动

### Phase 3：考前随机抽取引擎 (已完成 100%)
- [x] **T3.1** 抽取向导 Step 1-2：任务创建、双入口回避过滤（精确剔除 + 模糊告警提示）及实时候选池计数
- [x] **T3.2** 伪随机抽取引擎（高分阈值筛选 + 固定随机种子落库 + 一次性生成主选与候补队列）
- [x] **T3.3** 抽取结果复核（人工剔除触发候补自动顺延事务 + 候补耗尽追加补抽）与任务归档锁定
- [x] **T3.4** 抽取回执单 PDF 导出（含防伪校验码、落款区与水印开关）+ 短信/站内信通知调度（目前主要是线下通知）

### Phase 4：履职登记与考核评分 (已完成 100%)
- [x] **T4.1** 已归档任务联系结果登记（已确认/请假/失联，登记“请假”一键触发候补顺延）
- [x] **T4.2** 经办人四维打分录入（权重校验=100%）与专家综合平均分自动重算
- [x] **T4.3** 连续 N 次差评（<60分）自动触发专家状态变更为“暂停抽取”

### Phase 5：看板统计与全局审计 (已完成 100%)
- [x] **T5.1** 管理后台数据看板 6 类统计指标聚合接口与下钻查询
- [x] **T5.2** 专家台账、抽取记录、评分档案的 Excel/PDF 导出中心
- [x] **T5.3** 全局操作日志审计查询与全链路集成验收测试

### Phase 6：专家端 (C端) 官网门户与全流程闭环 (已完成 100%)
- [x] **T6.1** 专家端 (C端) 工程底座、官网首页门户与视觉配图体系：改造多入口 `index.html` / `src/index.ts` 与公共路由放行，封装专家专属 Axios 客户端与 `useExpertStore`；结合《专家库管理系统介绍.docx》面向专家受众规划政务蓝+暖橙点缀首页（Hero 主视觉、命题/阅卷/面试三大业务场景、四大入驻优势保障、四步入驻流程、隐私加密声明）并生成/预留视觉配图
- [x] **T6.2** 专家端注册入驻引导与双通道安全登录：采用“轻量实名建账 → 自动跳转入驻填报向导”两步闭环；强制大陆 11 位手机号注册+短信验证码（60s 冷却），支持验证码/密码双通道登录（含 5 次失败锁定 30 分钟提示），实现手机号与 18 位身份证号国标 MOD 11-2 校验码前后端双重严格校验，消除未填完资料即产生空白待审单的问题
- [x] **T6.3** 专家入驻申报与双版本信息填报中心：全量动态对接 `/api/expert/meta/dicts`（政治面貌、学历、职称、考试类型）与 `/api/expert/meta/major-categories`（多级专业分类树），零硬编码；实现四分区填报表单、身份证自动提取性别与出生年月、执业资格证书附件上传（PDF/JPG/PNG <=10MB）、利害关系回避申报、驳回原因高亮重提、双版本 `pending` 提交与字段级 Diff 查看、本地草稿防丢暂存
- [x] **T6.4** 专家端个人中心后端契约补齐：在 `specs/02-openapi.yaml` 与 `backend/app/api/controller/expert/` 补齐受邀参加考试任务列表（`GET /api/expert/notices/tasks`）、专家线上履职确认/请假反馈（`POST /api/expert/tasks/{task_id}/respond`，联动悲观锁候补自动顺延与 `op_log`）、专家个人历史评分及评语脱敏查询（`GET /api/expert/scores`）及站内信已读接口，并配套自动化验收测试
- [x] **T6.5** 专家端个人中心前端工作台与 C+B 双端联调验收：构建简洁专业的个人中心（档案概览与入库状态提示、被抽取参加记录与履职反馈、历史四维评分及文字评语卡片、站内信通知与密码管理），完成双入口 `pnpm build` 零报错编译及 C 端入驻→B 端审核抽取打分→C 端查看全链路端到端验收

## 三、 最近一次变更摘要 (Session Handover)
- **更新时间**：2026-11-27
- **变更内容**：
  1. **Task T6.2 接入正式短信发送通道 `sendSmsGateway()` 并保留独立短信调试模式**：
     - 在 `backend/app/service/ExpertAuthService.php` 的 `sendCode()` 中新增 `isSmsDebugMode()` 与 `dispatchSmsViaGateway()`：
       - **调试模式（`SMS_DEBUG=true`，未配置时跟随 `APP_DEBUG`）**：不调用外部真实短信接口，写入验证码与 60s 冷却缓存并在响应中回显 `mock_code`，保障本地联调与自动化自测零费用离线运行；
       - **正式模式（`SMS_DEBUG=false`）**：先调用 `backend/app/common.php` 中的短信网关封装函数（占位名 `sendSmsGateway($mobile, $valid_code)`）实际下发短信，确认通道返回 `code=1` 后再写入 300s 验证码与 60s 冷却缓存（发送异常或失败时记录脱敏日志并报错、不误锁冷却），且绝不返回 `mock_code`。
     - 在 `backend/.env` 显式新增 `SMS_DEBUG = true` 配置项，支持独立于 `APP_DEBUG` 随时切换。
     - **验收结果**：`php -l` 0 语法错误；`php backend/think test:expert-auth-t62` **47/47 断言 100% 通过**；调试/正式双模式切换及失败防误锁逻辑专项校验全部通过。
  2. **修复 T1.4 后台审核 Diff / 完整档案与 T1.3 专家台账字典编码/专业分类 ID 展示问题 + 规范化 Excel 导入映射**：
     - **后端统一字典与专业分类树翻译**：在 `backend/app/service/AdminAuditService.php` 新增 `loadDictTranslators()`、`translateDiffList()` 与 `translateFieldValue()`，在 `getVersionDiff()` 中自动将 `diff_list`（`old_val`/`new_val`）中的 `political_code`、`education_code`、`title_code`、`major_category_id`（支持多级树路径拼接）、`allowed_exam_types`、`gender`、`accept_business_trip` 翻译为中文 `dict_name`（零信息丢失兼容历史直接存中文的数据），并在 `snapshot_json` / `current_expert` 追加 `*_name` 中文翻译字段；同步在 `backend/app/service/AdminExpertService.php` 的 `getExpertList()`、`getExpertDetail()`（含历史审核版本 `audit_history[*].diff_json`）与 `exportToExcel()` 接入统一中文翻译，并在 `importExperts()` 补全学历/政治面貌常见别名映射与 `allowed_exam_types` 中文→`dict_code` 转换，避免后续导入产生中英文混存。
     - **前端展示升级**：更新 `frontend/src/views/audit/components/diffModal.vue`（Tab 4 完整档案补全字段并优先渲染 `*_name`）、`frontend/src/views/expert/components/detail.vue` 与 `frontend/src/views/expert/index.vue`（职务/职称、专业分类、可参与考试类型等全量展示中文名称）。
     - **验收结果**：`php -l` 0 语法错误；`php think test:admin-audit` **44/44 通过**、`php think test:admin-expert` **76/76 通过**；实测线上待审版本 Diff 字段（如 `cpc_member`→`中共党员`、`doctor`→`博士研究生`、`senior`→`正高级`、`38`→`计算机科学与技术`、`interview,proposition`→`面试、命题`）全部准确翻译；`pnpm --prefix frontend run build` 双入口 0 错误构建通过。
  3. **打通资质证书上传 → 后台审核同屏核验与在线预览全链路（联动 T1.3 / T1.4 / T6.3 / T6.5）**：
     - **后端补齐**：在 `backend/app/service/AdminAuditService.php` 的 `getVersionDiff()` 透传 `current_expert.qualification_cert` / `cert_attachments` 与待审版 `snapshot_json.cert_attachments`，并在 `FIELD_LABEL_MAP` / `buildDiffList()` 补齐 `cert_attachments` 差异比对；在 `backend/app/middleware/RbacMiddleware.php` 放行 `/storage/` 静态附件前缀。
     - **通用高清预览组件**：新建 `frontend/src/components/CertAttachmentPreview.vue`，支持 JPG/PNG 图片缩略图直显与 50%~250% 放大核验、PDF 证书弹窗内嵌原件在线审阅及新窗口下载。
     - **四端全链路接入**：
       - **后台审核中心（T1.4）**：升级 `frontend/src/views/audit/components/diffModal.vue` 新增【资质证书核验】专属页签（左右同屏对比生效主档证书 vs 待审版新证书），Diff 表内增加【立即预览证书 →】快捷跳转，完整档案页签同步展示所在地区与证书预览；
       - **后台专家台账详情（T1.3）**：升级 `frontend/src/views/expert/components/detail.vue` 在基本档案中接入资质证书在线预览；
       - **C 端填报中心（T6.3）与个人中心（T6.5）**：升级 `frontend/src/viewsindex/onboarding/index.vue` 与 `frontend/src/viewsindex/center/index.vue` 支持上传后图片/PDF 在线自检预览。
     - **验收结果**：`php think test:admin-audit` **44/44 断言 100% 通过**；`php -l` 0 语法错误；`pnpm --prefix frontend run build` 双入口 0 错误构建通过。
  4. **完成 Task T6.3 体验与数据规范专项优化（行政区划级联选择 + 提交成功回执视图）**：
     - **后端公共行政区划接口**：新增 `GET /api/expert/meta/regions`（`backend/app/service/MetaService.php`、`backend/app/api/controller/expert/Meta.php`、`backend/app/api/route/app.php`、`backend/app/middleware/RbacMiddleware.php` 与 [02-openapi.yaml](./specs/02-openapi.yaml)），基于 `n_region` 表（3,664 条省-市-区三级区划）O(N) 构建带规范化全路径 `full_name` 的多级树并开启 1 小时缓存（缓存命中 10.9ms）。
     - **数据存储全链路兼容**：`n_expert.region` 统一存储规范化中文级联全路径（如 `江西省 / 南昌市 / 东湖区`），零破坏兼容 B 端抽取引擎省/市/区任意层级 `LIKE` 筛选、Excel 24 列导入导出、报表及审核 Diff，前端自动智能匹配回显历史无分隔符手填地区。
     - **前端填报与提交闭环升级**：在 `frontend/src/viewsindex/onboarding/index.vue` 将“所在地区”升级为可搜索 `<n-cascader>` 级联选择器；提交成功后**立即隐藏编辑表单与提交按钮**，切换为专属「电子申报回执页」（展示版本号、变更项数、回避置顶状态及【前往个人中心查看进度】/【查看本次提交 Diff】/【发现漏填？返回重新修改】三级出口），彻底消除未提交错觉与误重复点击。
     - **验收结果**：`php -l` 0 语法错误；`GET /api/expert/meta/regions` 与白名单实测 100% 通过；`pnpm --prefix frontend run build` 双入口 5,796 模块 0 错误构建通过。
  5. **已完成 Phase 0 ~ Phase 6 全部 24 项研发任务（100%）**：含 C 端官网门户、两步实名建账与双通道登录、四分区动态入驻填报中心、个人中心后端契约与移动端+PC端全量自适应工作台及 C+B 全链路端到端验收（`test:e2e-t65` 20/20 通过）。
- **下一步指令**：全系统 Phase 0 ~ Phase 6 已全部开发并验收完毕，可按需开展浏览器真机/移动端页面走查、ShowDoc 文档同步或生产环境部署发布。
