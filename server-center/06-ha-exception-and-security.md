# 06. 核心异常处理、高可用与安全边界设计方案

## 1. 断线重连退避算法（防惊群风暴）

当 Center 滚动升级或跨机房网络闪断时，若成百上千台 Agent 同时固定间隔重连，极易引发 TLS 握手与数据库写入惊群风暴。Agent 强制采用 **带全抖动的指数退避（Exponential Backoff with Jitter）**：

- **计算公式**：
  $$\text{sleep\_ms} = \min(\text{max\_ms},\ \text{base\_ms} \times 2^{\text{attempt}}) \times (0.8 + \text{rand}(0, 0.4))$$
- **工程参数**：
  - `base_ms = 1000`（首次断线约 `0.8s ~ 1.2s` 内快速重连）；
  - `multiplier = 2.0`；
  - `max_ms = 60000`（封顶约 `48s ~ 72s` 随机分布）；
  - **快速重置条件**：`ControlStream` 连续稳定存活达到 `30s` 后，将 `attempt` 归零。
- **心跳判定与优雅摘流**：
  - Agent 每 `10s` 发送 `HeartbeatPing`，若 `5s` 内未收到 `HeartbeatPong`，主动关闭旧连接重拨，防止 TCP 半开连接黑洞；
  - Center 后台巡检器每 `5s` 扫描会话表，超过 `30s` 未更新心跳的节点原子更新为 `OFFLINE` 并发布告警事件。

---

## 2. 异步控制指令幂等性状态机

网络抖动可能导致 Center 已下发 `CommandRequest` 但未收到回执，或重连后补偿下发。为防止“重复重启线上关键进程”或“重复执行非幂等补跑脚本”，建立双端幂等防线：

```mermaid
stateDiagram-v2
    [*] --> PENDING : Center 落库 async_task_items(command_id)
    PENDING --> RUNNING : Agent 首次接收并写入 bbolt(RUNNING)
    RUNNING --> SUCCEEDED : 执行成功，回传并持久化结果至 bbolt(24h TTL)
    RUNNING --> FAILED : 执行异常，回传错误详情
    RUNNING --> TIMEOUT : 超时触发 -pgid 强杀
    PENDING --> FAILED : 节点离线或派发超时
```

1. **Agent 端去重拦截**：收到 `CommandRequest(command_id)` 时，先在本地 `bbolt` 的 `executed_cmds` 桶执行事务查询：
   - 若状态为 `RUNNING`：直接回传 `CommandAck(RUNNING)`，**绝不二次拉起执行**；
   - 若状态为 `SUCCEEDED / FAILED / TIMEOUT`：直接将缓存的 `CommandResult` 原样重发给 Center；
   - 若不存在：原子写入 `RUNNING` 后再调用底层驱动。
2. **Center 端 CAS 状态收敛**：Center 更新 `async_task_items` 时强制携带 `WHERE status IN ('PENDING', 'RUNNING')` 条件更新，防止乱序延迟包回退终态。

---

## 3. 高吞吐日志背压参数与内存硬边界

针对业务异常死循环打印（如每秒数十万行错误栈）场景，从 Agent -> Center -> Web 浏览器实施端到端限流：

| 防护层级 | 参数名称 | 设定阈值 | 超限处置策略 |
| :--- | :--- | :--- | :--- |
| **Agent 文件读取层** | `max_line_bytes` | `16 KB` | 单行超出立即截断并追加 `...[LINE_TRUNCATED]`，防止超长 JSON 行撑爆缓冲 |
| **Agent 批处理聚合层** | `flush_interval` / `batch_max_bytes` | `100 ms` 或 `32 KB` | 任一条件满足立即封包推送，兼顾低延迟体验与系统调用合并 |
| **Agent 环形发送队列** | `ring_buffer_capacity` | `128 批`（封顶 `4 MB`） | 队列满时**淘汰最旧批次**（保留最新现场日志），累加 `dropped_lines` 随下一批上报 |
| **Agent 自动回收保护** | `max_tail_streams` / `idle_ttl` | 单机最多 `8` 路 / 最长 `30 min` | Center 异常失联导致未发 `StopLogTail` 时，断流或超 30 分钟自动停止采集释放句柄 |
| **Center SSE 扇出层** | `subscriber_chan_size` | `64 批` | 慢速浏览器客户端消费跟不上时非阻塞跳过旧帧，绝不拖慢同源其他订阅者 |
| **前端 `xterm.js` 渲染层** | `scrollback` + `requestAnimationFrame` | `5,000 行` 回滚上限 | 将 16ms 内的多个 SSE 日志帧合并为单次 `term.write()`，保障浏览器主线程 60fps 不卡死 |

---

## 4. 子进程组隔离与无残留强杀机制

1. **Linux 生产环境（`pkg/procgroup/procgroup_unix.go`）**：
   - 启动 Cron 子进程时强制配置：
     ```go
     cmd.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
     ```
   - 触发超时（`context.DeadlineExceeded`）或人工强杀（`CRON_KILL`）时执行**两阶段清理**：
     1. 先向整个进程组发送优雅终止信号：`syscall.Kill(-cmd.Process.Pid, syscall.SIGTERM)`；
     2. 等待 `grace_period`（默认 `3s`），若进程组仍未完全退出，立即执行 `syscall.Kill(-cmd.Process.Pid, syscall.SIGKILL)`，彻底清理 Shell 派生的全部孙进程，杜绝孤儿进程占满宿主机资源。
2. **Windows 开发联调环境（`pkg/procgroup/procgroup_windows.go`）**：
   - 使用 `CREATE_NEW_PROCESS_GROUP` 配合 Windows Job Object（`JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE`）或 `taskkill /T /F /PID`，确保 Windows 11 本地调试与单测行为一致。

---

## 5. 企业级安全防护与权限校验边界

### 5.1 通信与凭据安全
- **双向身份认证**：生产推荐开启 gRPC **mTLS**（Center 校验 Agent 客户端证书 OU/CN，Agent 校验服务端证书）；同时支持 Bootstrap Token 首次注册换取每节点独立高熵 `node_secret`（服务端仅存哈希）。
- **静态敏感数据加密**：数据库中的队列连接密码（Redis/MQ DSN）、告警 Webhook 加签密钥、OIDC Client Secret 全部使用 **AES-256-GCM**（主密钥通过环境变量 `SC_MASTER_KEY` 注入）加密存储，API 返回一律掩码脱敏为 `******`。

### 5.2 Agent 宿主机安全收口
- **配置写入目录沙箱**：`WriteConfig` 严格校验 `filepath.Clean` 必须落在配置的受管目录（如 `/etc/supervisor/conf.d/`）内，拒绝任何包含 `..` 或软链逃逸的路径遍历请求，并校验后缀必须为 `.conf` / `.ini`。
- **自升级防篡改**：Agent 下载升级包采用流式写入临时文件（限制体积 `≤ 64MB`），下载完成后先校验 **SHA256** 与指令下发值完全一致，再执行 ` binary --version` 自检通过后才原子 `os.Rename` 覆盖旧二进制，最后以退出码 `0` 退出交由 `systemd`（`Restart=always`）无缝拉起。

### 5.3 RBAC 细粒度节点作用域与不可篡改审计
- **二维权限矩阵**：每次操作同时校验 **功能权限码**（如 `process:restart`、`cron:edit`、`queue:replay`）与 **节点标签选择器（Node Scope）**（例如某研发组角色仅被授予 `{"team":"order","env":"staging"}` 匹配的节点，越权操作生产节点直接拦截并记入 `DENIED` 审计日志）。
- **审计日志防篡改**：`audit_logs` 仓储层仅暴露 `Append(ctx, entry)` 方法，代码层面不定义任何 Update/Delete 接口；生产 MySQL/PostgreSQL 建议对业务数据库账号回收 `audit_logs` 表的 `UPDATE`、`DELETE`、`TRUNCATE` 权限。
