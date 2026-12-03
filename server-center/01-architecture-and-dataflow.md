# 01. 详细系统架构图与核心数据流向说明

## 1. 总体分层架构全景图

系统严格遵循 **控制面（Control Center）与执行面（Node Agent）彻底解耦**、**反向主动注册（零入站端口）** 与 **控制流/数据流双通道隔离** 原则。

```mermaid
flowchart TB
    subgraph Client["前端交互层 (Web Console - Vue3 + NaiveUI + xterm.js)"]
        UI_Dash["资产与指标大盘"]
        UI_Proc["Supervisor / 进程管控"]
        UI_Cron["分布式定时任务编排"]
        UI_Queue["队列监控与死信重推"]
        UI_Audit["RBAC 权限与操作审计"]
        SSE_Hub["全局单连接复用中心 (SSE Multiplexer)"]
    end

    subgraph Gateway["接入网关层 (Nginx / Caddy / APISIX)"]
        GW_HTTPS["HTTPS 终结 / IP 白名单"]
        GW_API["REST API 转发 (/api/v1/*)"]
        GW_SSE["流式路由 (/api/v1/stream, proxy_buffering off)"]
        GW_GRPC["Agent 接入端点 (gRPC h2/mTLS 或 WSS 降级)"]
    end

    subgraph Center["控制中心 (Control Center - Golang 单二进制含 go:embed)"]
        API_Srv["Gin HTTP Server + RBAC / Audit 中间件"]
        Stream_Hub["实时事件总线 (EventBroker -> SSE)"]
        Task_Disp["异步指令编排器 (TaskDispatcher)"]
        Cron_Sched["Cron 路由与版本分发器 (SPECIFIED/RANDOM/BROADCAST)"]
        Queue_Mgr["中心化队列管理器 (QueueDriver + PayloadDecoder 链)"]
        Alert_Eng["告警规则引擎 (静默窗口 / 指纹收敛 / Webhook 模板)"]
        Upgrade_Srv["Agent 灰度包托管与 SHA256 校验服务"]
        GRPC_Srv["gRPC 双通道服务端 (SessionRegistry)"]
    end

    subgraph Infra["中心侧基础设施与受管中间件"]
        DB[("MySQL / PostgreSQL / SQLite\n(元数据 / 执行历史 / 审计日志)")]
        MQ[("受管业务消息中间件\nRedis / RabbitMQ / Kafka")]
        SSO["企业统一认证 (OIDC / OAuth2)"]
        IM["告警通知终端 (飞书 / 企微 / 钉钉 / 邮件)"]
    end

    subgraph Node["业务宿主机 / 容器节点 (无需开放任何入站端口)"]
        subgraph Agent["节点探针 (Node Agent - CGO_ENABLED=0, RSS <= 25MB)"]
            Conn_Mgr["反向长连接管理器 (mTLS + 指数退避 + WS 降级)"]
            Ctrl_Chan["高优控制通道 (ControlStream: 心跳/指令/任务同步)"]
            Data_Chan["限流数据通道 (TelemetryStream: 指标/批量日志/补传)"]
            Bolt_DB[("bbolt 本地快照库\n(任务快照 / 离线待补传记录 / 幂等键)")]
            Proc_Drv["ProcessDriver 实现\n(Supervisor Unix Socket / Systemd)"]
            Cron_Exec["本地调度执行器\n(robfig/cron/v3 + Setpgid 进程组管控)"]
            Log_Tail["日志追踪引擎\n(inode 轮转感知 + 100ms/32KB 批处理背压)"]
            Host_Col["系统指标采集器 (gopsutil/v4)"]
            Self_Upg["原子自升级器 (下载校验 + Rename + Exit)"]
        end
        Sup_Sock["/var/run/supervisor.sock"]
        Biz_Procs["受管业务常驻进程 / Cron 子进程树"]
        Biz_Logs["业务滚动日志文件 (logrotate)"]
    end

    Client --> GW_HTTPS
    GW_HTTPS --> GW_API & GW_SSE
    GW_API --> API_Srv
    GW_SSE --> Stream_Hub
    API_Srv --> Task_Disp & Cron_Sched & Queue_Mgr & Alert_Eng & Upgrade_Srv
    API_Srv --> DB
    API_Srv -.-> SSO
    Queue_Mgr --> MQ
    Alert_Eng --> IM
    Task_Disp & Cron_Sched & Upgrade_Srv --> GRPC_Srv
    GRPC_Srv --> Stream_Hub

    Conn_Mgr ===>|"反向主动建连 (Outbound Only)"| GW_GRPC
    GW_GRPC ===> GRPC_Srv
    Conn_Mgr --- Ctrl_Chan & Data_Chan
    Ctrl_Chan --> Proc_Drv & Cron_Exec & Self_Upg
    Cron_Exec <--> Bolt_DB
    Data_Chan <-- Host_Col & Log_Tail & Bolt_DB
    Proc_Drv -->|"Unix Domain Socket XML-RPC"| Sup_Sock
    Sup_Sock --> Biz_Procs
    Cron_Exec -->|"Setpgid: true / Kill(-pgid)"| Biz_Procs
    Log_Tail -->|"监听 inode 与截断"| Biz_Logs
```

---

## 2. 四大核心业务数据流向详解

### 2.1 节点反向注册、双向认证与双通道隔离流

**设计要点**：
1. 首次接入采用 **mTLS 双向证书** 或 **一次性/环境级 Bootstrap Token** 完成 `RegisterNode` 握手，Center 校验通过后签发节点专属 `node_id` 与可轮换 `node_secret`。
2. 握手成功后立即分别建立两条独立 gRPC Stream（底层共享单条 TCP/TLS HTTP/2 连接，但应用层 Goroutine 与 Channel 完全隔离；若经过不支持 gRPC 的七层网关则自动回退至 `/grpc-ws` WebSocket 二进制帧封装）。
3. Center 以 `heartbeat_interval = 10s`、`offline_threshold = 30s`（连续丢失 3 次心跳）判定节点离线，并触发 `NODE_OFFLINE` 告警事件与前端 SSE 状态广播。

```mermaid
sequenceDiagram
    autonumber
    participant A as Node Agent
    participant C as Control Center (gRPC)
    participant DB as Center DB
    participant W as Web Console (SSE)

    A->>A: 加载本地 bbolt 中的 node_id / node_secret（首次为空则用 bootstrap_token）
    A->>C: RegisterNode(hostname, ips, os, arch, agent_ver, labels, token) [mTLS]
    C->>DB: 校验凭证，Upsert 节点记录并签发短期会话会话令牌 session_jwt
    C-->>A: RegisterNodeResp(node_id, node_secret, session_jwt, heartbeat_sec=10, cron_version)
    A->>A: 持久化 node_id / node_secret 至 bbolt

    par 控制流通道（高优先级、无阻塞）
        A->>C: 建立双向流 ControlStream(Authorization: Bearer session_jwt)
        loop 每 10s 心跳保活
            A->>C: ControlFrame(Heartbeat{uptime, load1, running_procs, local_cron_ver})
            C->>DB: 刷新 last_heartbeat_at & 在线缓存
            C-->>W: SSE 推送 event:node.heartbeat (节流聚合)
            alt local_cron_ver < center_cron_ver
                C-->>A: ControlFrame(CronSyncSnapshot{version, jobs[]})
                A->>A: 原子更新 bbolt 快照并热重载 robfig/cron/v3
            end
        end
    and 数据流通道（限流与背压保护）
        A->>C: 建立上行流 ReportMetrics / StreamLogs
        loop 每 15s 指标上报
            A->>C: MetricsSnapshot(cpu, mem, disk, net, top_processes)
        end
    end
```

---

### 2.2 异步控制指令下发与全链路进度回传流

**设计要点**：
- 严禁 HTTP 请求同步阻塞等待远程节点操作（如 Supervisor 优雅停止耗时 10~30s、批量重启 50 台机器）。
- 所有控制操作统一遵循 **“审计校验 -> 生成异步任务单 (`task_id`) -> 202 立即响应 -> ControlStream 异步下发 -> Agent 幂等执行并分段回报 -> SSE 实时刷新”** 闭环。

```mermaid
sequenceDiagram
    autonumber
    participant W as Web Console
    participant H as Center HTTP API
    participant DB as Center DB
    participant G as Center SessionRegistry
    participant A as Node Agent
    participant S as Supervisor (/var/run/supervisor.sock)

    W->>H: POST /api/v1/processes/batch-restart {node_ids, program_name}
    H->>H: RBAC 权限校验 + 提取变更前快照
    H->>DB: 写入 async_tasks(status=PENDING) + 子任务明细 + audit_logs(INITIATED)
    H-->>W: 202 Accepted {task_id, total_nodes}

    H->>G: 投递 CommandRequest(command_id, task_id, action=PROC_RESTART, payload)
    alt 节点在线
        G-->>A: ControlStream 下发 CommandRequest
        A->>A: 查询 bbolt executed_commands 校验 command_id 幂等性
        A-->>G: ControlStream 回传 CommandAck(command_id, status=RUNNING)
        G-->>W: SSE 推送 event:task.progress {task_id, node_id, status: "RUNNING"}
        A->>S: Unix Socket XML-RPC: supervisor.stopProcess -> startProcess
        S-->>A: 返回最新进程 PID 与 RUNNING 状态
        A->>A: 记录 command_id 结果至 bbolt（防止重发重复执行）
        A-->>G: ControlStream 回传 CommandResult(command_id, status=SUCCEEDED, output)
        G->>DB: 更新子任务与汇总任务状态，补全 audit_logs 执行结果
        G-->>W: SSE 推送 event:task.completed {task_id, node_id, status: "SUCCEEDED"}
    else 节点离线
        G->>DB: 标记该节点子任务 FAILED(reason="NODE_OFFLINE")
        G-->>W: SSE 推送 event:task.completed {task_id, node_id, status: "FAILED"}
    end
```

---

### 2.3 高吞吐实时日志推送、轮转感知与背压流

**设计要点**：
1. **按需采集**：无前端订阅时，Agent 不启动任何日志文件读取协程，零额外 CPU/IO 开销。
2. **无缝跟随 `logrotate`**：Agent 采集器同时监控文件字节偏移量、文件大小缩减（`copytruncate` 截断归零）及路径对应的 `inode` 变更（`rename + create` 切割），自动无缝切换至新文件句柄。
3. **三级背压防护**：
   - **L1 单行截断**：单行超 `16KB` 自动截断并标记 `[TRUNCATED]`；
   - **L2 定时定量批处理**：每 `100ms` 或累计满 `32KB` 打包为单个 `LogBatch` Protobuf 帧发送；
   - **L3 有界环形缓冲采样**：当网络抖动或死循环刷屏（如 100MB/s）塞满本地有界缓冲（`128` 批，约 `4MB`）时，自动丢弃最旧批次并累加 `dropped_lines` 计数，前端 `xterm.js` 渲染黄色告警横幅 `[WARN] 日志速率过高，已背压保护丢弃 N 行`，保障 Agent 内存恒定在 25MB 内且绝不影响控制流心跳。

```mermaid
sequenceDiagram
    autonumber
    participant W as Web Console (xterm.js)
    participant C as Center LogBroker
    participant A as Node Agent (LogTailer)
    participant F as 宿主机日志文件

    W->>C: GET /api/v1/stream/logs?node_id=N1&program=worker (SSE)
    C->>C: 注册订阅者；若为首个订阅者则分配 stream_id
    C-->>A: ControlStream 下发 StartLogTail(stream_id, source=SUPERVISOR_STDOUT, tail_lines=200)
    A->>F: 打开文件读取末尾 200 行，记录初始 inode 与 offset

    loop 直至收到 StopLogTail 或上下文取消
        F-->>A: 新增日志行 / 检测到 truncate 或 inode 变化自动重开新文件
        A->>A: 100ms 定时器或 32KB 缓冲满触发封包（超限则写入环形队列计入 dropped_lines）
        A->>C: TelemetryStream 上报 LogBatch(stream_id, seq, lines_bytes, dropped_lines)
        C-->>W: SSE 扇出给所有同源订阅端 -> xterm.js 高性能写入
    end

    W->>C: 关闭页面 / 断开 SSE 连接
    C->>C: 引用计数归零（最后一个订阅者离开）
    C-->>A: ControlStream 下发 StopLogTail(stream_id)
    A->>A: 立即关闭文件句柄并回收 Tail Goroutine 与缓冲区
```

---

### 2.4 离线自治与网络恢复补传流

**设计要点**：
- 节点与 Center 网络中断或 Center 重启维护期间，Agent 本地 `robfig/cron/v3` 基于 `bbolt` 中持久化的最新任务快照**照常按秒级精度调度执行**（支持本地 `SKIP/PARALLEL/REPLACE` 防重入与 `Setpgid` 超时强杀）。
- 仅路由策略为“由 Center 动态选点（`RANDOM`）”的任务在离线期间由在线节点接管；配置为绑定本机执行（`SPECIFIED` / `BROADCAST`）的本地自治任务 100% 不受断网影响。
- 离线产生的执行记录写入 `bbolt` 的 `pending_runs` Bucket（上限保留最近 `5,000` 条，超出淘汰最旧已完成记录），网络恢复后通过 `SyncOfflineCronRuns` 按每批 `100` 条幂等补传（以 `run_uuid` 去重），收到 Center `Ack` 后从本地 `pending_runs` 删除。

```mermaid
sequenceDiagram
    autonumber
    participant A as Node Agent
    participant B as Agent bbolt DB
    participant C as Control Center
    participant DB as Center DB

    Note over A,C: 网络中断 / Center 升级维护窗口
    A->>C: ControlStream 断连 -> 启动指数退避重连 (1s -> 2s -> 4s ... max 60s + Jitter)
    loop 离线期间定时任务触发
        A->>B: 读取本地 cron_jobs 快照
        A->>A: 启动子进程 (Setpgid: true)，执行并监控超时
        A->>B: 事务写入 pending_runs[run_uuid] = CronRunRecord(exit_code, duration, output_tail)
    end

    Note over A,C: 网络恢复
    A->>C: 重新握手建立 ControlStream & TelemetryStream
    C-->>A: 下发最新 CronSyncSnapshot（若断网期间任务有增删改）
    A->>B: 更新本地 cron_jobs 快照并重载调度器

    loop 分批清空 pending_runs（每批 <= 100 条）
        A->>B: 读取最早一批待补传记录
        A->>C: TelemetryStream.SyncOfflineCronRuns(batch[])
        C->>DB: INSERT IGNORE / ON CONFLICT(run_uuid) DO NOTHING 幂等归档
        C-->>A: SyncOfflineCronRunsResp(acked_run_uuids[])
        A->>B: 事务删除已确认的 acked_run_uuids
    end
```
