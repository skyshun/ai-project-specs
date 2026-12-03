# 08. 全量编码执行清单（Phase 1 ~ Phase 3 落地任务书）

本清单将架构规划拆解为可直接落入 `<PROJECT_ROOT>` 的工程编码任务与验证门禁，严格对齐需求底稿的三阶段演进路线。

> **当前进度与跨 Chat 接力状态（Handoff）**
> - **已完成模块**：
>   - `Stage 0`（`0.1` Go Module / `pkg/version` / `pkg/crypto`、`0.2` Protobuf v1 契约与 `proto/gen/go/servercenter/v1/*.pb.go`、`0.3` 跨平台 `pkg/procgroup` 与 `pkg/transport`）。
>   - `Phase 1` **全部完成**：
>     - `1A`：`pkg/processdriver`（统一接口 + 沙箱原子配置写入 + `supervisor` Unix Socket 纯 Go XML-RPC 驱动 + `mock` 本地模拟驱动）与 `pkg/logtail`（末尾 N 行回溯、16KB 截断、100ms/32KB 封包、128 批淘汰最旧环形缓冲、`logrotate` 双模式跟随）。
>     - `1B`：`agent/internal/{config,boltstore,client,collector,procmgr,logmgr}` 与 `agent/cmd/agent/main.go`。
>     - `1C`：`center/ui` `go:embed` SPA、`center/internal/{config,auth,model,store,eventhub,logbroker,session,grpcserver,httpapi}` 与 `center/cmd/center/main.go`。
>     - `1D`：`web/`（Vue 3 + TypeScript + Vite + Pinia + Naive UI + `@xterm/xterm` 深色运维控制台，含登录页、全局唯一 `useRealtimeStream.ts` SSE 复用器、`AsyncTaskDrawer.vue`、`DashboardView.vue`、`NodesView.vue` 含引导令牌向导、`ProcessesView.vue` 含配置下发与 `LogTerminal.vue` 16ms `rAF` 渲染/5,000 行回滚/背压丢行提示横幅），已构建嵌入 `center/ui/dist` 并通过 `pnpm --dir web build`（零 TS 错误）、`go test -count=1 ./...`、`go vet ./...` 及 Windows / Linux `amd64`（`CGO_ENABLED=0`）四目标单二进制编译（`server-center` + `server-agent`）。
>   - `Phase 2` **全部完成**：
>     - `2.1`：`agent/internal/cronrunner`（集成 `robfig/cron/v3` 秒级调度器、离线从 `bbolt` 自治启动、`CronSyncSnapshot` 持久化与无损差量热重载、`SKIP`/`PARALLEL`/`REPLACE` 防重入并发策略、基于 `pkg/procgroup` 的超时与 `CRON_KILL` 进程组/Windows Job Object 两阶段强杀、失败重试、断网写入 `pending_runs` 桶与重连按 `100` 条/批基于 `run_uuid` 幂等补传），已接入 `agent/internal/client`、`agent/cmd/agent/main.go` 及 `pkg/procgroup` 加固。
>     - `2.2`：`center/internal/scheduler`、`center/internal/model`（`CronJob`/`SystemMeta`）、`center/internal/store`（事务递增全局 `cron_version`、Cron 任务 CRUD、幂等 `UpsertCronRun`、分页执行历史查询）、`center/internal/grpcserver`、`center/internal/httpapi/cron.go` 及 `center/cmd/center/main.go` 集成，覆盖 `SPECIFIED`/`BROADCAST` 自治快照路由与 `RANDOM` 在线最少负载/随机动态选点 `CRON_TRIGGER`。
>     - `2.3`：`pkg/alert`（飞书、企微、钉钉 HMAC-SHA256 加签、通用 Webhook HMAC 签名、SMTP 邮件五类 `AlertChannel` + Go `text/template` + 敏感凭据脱敏）与 `center/internal/alertengine`（AES-256-GCM 静态加密存储、五类规则判定、`duration_sec` 持续窗口、`fingerprint` 冷却收敛、跨午夜与一次性静默窗及自动 `RESOLVED`），已接入 `session`、`grpcserver`、`httpapi/alerts.go` 及 `center/cmd/center/main.go`。
>     - `2.4`：`center/internal/rbac`（`super_admin`/`ops_engineer`/`viewer` 内置与自定义角色、二维权限码 + 节点标签选择器 `Label Selector` 作用域拦截，越权返回 `403` 并落盘 `DENIED` 审计）与 `center/internal/audit`（纯 Go LCS Unified Diff 生成器、JSON/INI 敏感凭据自动脱敏、只追加 `AppendAuditLog` 仓储层与 Gin 写操作自动审计拦截器），新增 `/api/v1/rbac/*` 与只读 `/api/v1/audit-logs` 接口。
>     - `2.5`：`web/` Phase 2 前端页面全面落地，新增 `DiffViewer.vue`（Unified Diff 行号/增删高亮 + 脱敏前后快照对比）、`CronJobsView.vue`（秒级任务编排、版本推送、执行历史、64KB 输出查看与运行中强杀）、`AlertsView.vue`（事件中心、五类规则与维护静默窗、五类通知渠道与连通性测试）、`AuditRbacView.vue`（不可篡改审计台、自定义角色权限/节点作用域与用户管理），复用全局唯一 SSE 通道（`onRealtimeEvent`），已通过 `pnpm --dir web build`（零 TS 错误）嵌入 `center/ui/dist`、`go test -count=1 ./...`（19 个测试包全绿）、Windows/Linux `go vet` 及四目标 `CGO_ENABLED=0` 静态编译。
>   - `Phase 3` **全部完成**：
>     - `3.1`：`pkg/decoder`（`PayloadDecoder` 接口、可插拔注册表与 `Pipeline` 链式 `Inspect`/`Reencode`、标准/URL-Safe `base64`、带 `2MB` 防解压炸弹上限的 `gzip`/`zlib`、`json_pretty` 业务键提取、纯 Go 零 RCE 安全 `php_serialize` 解析器并自动解包 Laravel `CallQueuedHandler` `data.command` 嵌套序列化对象）、`pkg/queuedriver` & `pkg/queuedriver/redis`（零重依赖纯 Go RESP2 连接池与 TLS/ACL `AUTH`/`SELECT`、非阻塞 `SCAN` 发现、List/Stream/ZSet/Laravel/BullMQ 水位聚合与滑动窗口消费速率、无损 `PeekReady`/`PeekDelayed`/`PeekDeadLetters`、Lua 原子脚本 `ReplayDeadLetters`/`DeleteDeadLetters`/`PurgeQueue`）、`center/internal/{model,store,queue,httpapi/queues.go}` 及 `center/cmd/center/main.go` 集成（`queue_connections`/`queue_pipelines` AES-256-GCM 静态加密与脱敏展示、`QUEUE_BACKLOG` 定时巡检告警联动、双确认异步 `QUEUE_PURGE` `AsyncTask` + SSE、RBAC `queue:read`/`queue:operate` 与 `QUEUE` 审计）。
>     - `3.2`：`pkg/processdriver/systemd`（Linux `SystemdDriver` 完整实现，支持 `list-units`/`show` 状态归一化、PID/内存/运行时间/文件日志路径解析、`group:*` 通配启停、防逃逸原子 unit 写入与 `daemon-reload` 变更追踪，并接入 `agent/internal/config` 与 `agent/cmd/agent`）、`center/internal/auth/oidc.go`（纯 Go 标准 OIDC Discovery + OAuth2 Authorization Code + PKCE `S256`、`state`/`nonce` 防重放、RSA/ECDSA JWKS 验签、支持点分路径的群组→RBAC 角色映射与 `UpsertOIDCUser` 自动建号，暴露 `/api/v1/auth/oidc/{config,login,callback}`）、`center/internal/release` & `agent/internal/upgrader`（多架构 Agent 二进制 64MB 限额流式上传与 SHA-256 自动计算、HMAC 限时签名下载 `/api/v1/releases/:id/download`、按节点/标签/灰度数量及 OS/Arch 匹配下发 `COMMAND_ACTION_SELF_UPGRADE` 异步任务；Agent 端流式下载校验 SHA-256、`--version` 自检、原子替换二进制并延时优雅退出交由 `systemd` 重启）。
>     - `3.3`：`web/` Phase 3 前端全面落地，新增 `QueuesView.vue`（Redis 连接与解码管道管理、实时水位监控、无损消息解码预览与调试台、死信勾选 Lua 原子单条/批量重推及双确认异步清空）、`ReleasesView.vue`（多架构版本上传、SHA-256 校验展示与按节点/标签灰度下发面板）、`LoginView.vue` OIDC 自动探测与回调令牌接管，复用全局唯一 SSE 通道（含 `queue.updated` 实时刷新）；交付 `build.ps1`、`Makefile`、`deploy/systemd/{server-center.service,server-agent.service}`、`deploy/nginx/server-center.conf`、`deploy/config/{center.example.yaml,agent.example.yaml}`、`deploy/scripts/{install-center.sh,install-agent.sh}` 及根 `README.md`。已通过最终全量验收门禁：`pnpm --dir web build`（零 TS 错误）嵌入 `center/ui/dist`、`build.ps1 -Version v1.0.0 -RunTests`（26 个 Go 测试包全绿）、Windows/Linux `go vet` 零警告，成功产出带 `.sha256` 校验的 Windows `amd64` 与 Linux `amd64`（`CGO_ENABLED=0`）全静态单二进制发布包。
> - **已锁定技术约定**：Go 1.24.5 原生兼容（`go.mod` 锁定 `go 1.24.0`、`grpc v1.73.0`、`protobuf v1.36.6`、`bbolt v1.4.0`、`robfig/cron/v3 v3.0.1`、`gopsutil/v4 v4.25.5`、`gin v1.10.1`、`gorm v1.25.12`、`glebarez/sqlite v1.11.0`、`jwt/v5 v5.2.2`）；前端锁定 Node 20 + pnpm 10 + Vue 3.5 + Naive UI 2 + Vite 6（`build.outDir: '../center/ui/dist'`）；Center 默认账号 `admin` / `admin123`、默认引导令牌 `bt_dev_default_token`。
> - **当前状态**：`Stage 0` ~ `Phase 3` 全量规划模块已全部完成并通过最终交付验收门禁。

---

## Stage 0：Monorepo 工程底座与契约层初始化

- [x] **0.1 初始化 Go Module 与基础配置**
  - 创建 `<PROJECT_ROOT>\go.mod`（`go 1.24.0`），配置公共编译信息包 `pkg/version` 与 AES-256-GCM/SHA256/Token 工具包 `pkg/crypto`。
- [x] **0.2 编写 Protobuf v1 契约并产出强类型 Go 代码**
  - 落地 `proto/servercenter/v1/{common,control,telemetry}.proto` 及 `buf.yaml`、`buf.gen.yaml`。
  - 生成并校验 `proto/gen/go/servercenter/v1/` 下的消息模型与 `NodeControlService`、`NodeTelemetryService` gRPC 客户端/服务端桩代码。
- [x] **0.3 跨平台底层系统原语包（双平台编译保障）**
  - `pkg/procgroup`：实现 Linux `Setpgid: true` + `-pgid` 两阶段强杀（`!windows`）与 Windows 进程树清理（`windows`），编写单测验证子孙进程退出。
  - `pkg/transport`：实现 TLS/mTLS 凭据加载器及 WebSocket 二进制帧 `net.Conn` / `WSListener` 降级适配器，通过单测验证。

---

## Phase 1：通信主干、资产大盘、Supervisor 管控与实时日志闭环

### 1A. 公共驱动与日志背压引擎
- [x] **1.1 实现 `ProcessDriver` 与零端口 `SupervisorDriver`**
  - `pkg/processdriver/driver.go`：定义统一接口。
  - `pkg/processdriver/supervisor/`：基于 Unix Domain Socket（`/var/run/supervisor.sock`）手写轻量纯净 XML-RPC 客户端，完整实现 `List`、`Start`、`Stop`、`Restart`、`Reload`、`WriteConfig`（路径防逃逸 + 原子重命名）、`ResolveLogPath`。
  - `pkg/processdriver/mock/`：提供本地 Windows 开发演示用内存态模拟进程驱动，支持本地一键联调全套启停与模拟日志输出。
- [x] **1.2 实现 `LogTailer` 三级背压与 `logrotate` 跟随器**
  - `pkg/logtail/`：实现末尾 N 行回溯、Linux `inode` 变更与文件截断监听、单行 `16KB` 截断、`100ms / 32KB` 定量封包、`128 批` 环形缓冲丢弃计数与单测验证。

### 1B. Node Agent 核心通信与采集
- [x] **1.3 实现 Agent 本地存储与反向长连接守护**
  - `agent/internal/boltstore/`：基于 `bbolt` 封装节点身份（`node_id`/`node_secret`）、命令幂等缓存（`executed_cmds` 24h TTL）。
  - `agent/internal/client/`：实现 `RegisterNode` 握手、全抖动指数退避重连、`ControlStream`（10s 心跳 + 异步指令接收回执）与 `TelemetryStream`（独立发送队列）。
- [x] **1.4 实现宿主机指标采集与进程/日志指令执行**
  - `agent/internal/collector/`：基于 `gopsutil/v4` 采集 CPU、内存、磁盘、负载、网络速率与 Agent 自身 RSS 指标。
  - `agent/internal/procmgr/` & `logmgr/`：对接 `CommandRequest`，执行进程启停/写配置及按需启停日志流。

### 1C. Control Center 核心服务与 SSE 总线
- [x] **1.5 实现 Center 存储层与会话中心**
  - `center/internal/model/` & `store/`：基于 GORM 支持纯 Go SQLite（默认开箱即用）及 MySQL/PostgreSQL 自动迁移。
  - `center/internal/session/` & `grpcserver/`：维护在线节点连接表、30s 心跳超时离线巡检、异步任务单（`async_tasks`）派发与回执推进。
  - `center/internal/eventhub/` & `logbroker/`：实现全局单连接 SSE 多路复用推送中心，及多浏览器同源日志订阅引用计数（首订阅 `START_TAIL`，末退订 `STOP_TAIL`）。

### 1D. Web 控制台（Phase 1 核心界面）
- [x] **1.6 初始化 Vue 3 + TypeScript + Vite + Pinia + Naive UI + `@xterm/xterm` 工程**
  - 实现深色运维主题布局、登录鉴权页、全局唯一 `useRealtimeStream.ts` SSE 连接复用器、全局异步任务实时进度抽屉 `AsyncTaskDrawer.vue`。
  - 实现 **资产监控大盘（`DashboardView.vue`）**、**节点列表与接入向导（`NodesView.vue`）**、**Supervisor 进程管控与配置下发（`ProcessesView.vue`）**、**高性能终端日志组件（`LogTerminal.vue`，含背压丢行提示横幅）**。

> **Phase 1 验收门禁**：`go test ./...` 通过；前端 `pnpm build` 嵌入 `center/ui/dist` 后单二进制启动 Center + 本地启动 Agent，可在浏览器看到实时心跳指标、异步启停进程并流畅查看实时滚动日志。

---

## Phase 2：分布式秒级调度引擎、告警收敛、RBAC 与全量安全审计

- [x] **2.1 Agent 端离线自治 Cron 执行器**
  - `agent/internal/cronrunner/`：集成 `robfig/cron/v3`（开启秒级解析），监听 `CronSyncSnapshot` 持久化至 `bbolt` 并无损热更新调度表。
  - 实现防重入策略（`SKIP` / `PARALLEL` / `REPLACE`）、超时 `-pgid` 进程树强杀、失败重试、断网写入 `pending_runs` 桶及重连后按批（100 条/批）基于 `run_uuid` 幂等补传。
- [x] **2.2 Center 端分布式 Cron 路由与历史归档**
  - `center/internal/scheduler/`：实现配置版本递增推送；针对 `SPECIFIED` / `BROADCAST` 下发快照由 Agent 自治执行，针对 `RANDOM` 由 Center 调度器从匹配在线节点池随机/最少负载选点下发 `CRON_TRIGGER`；支持手动立即补跑与运行中任务远程强杀。
- [x] **2.3 模板化告警规则引擎**
  - `pkg/alert/` & `center/internal/alertengine/`：实现飞书、企微、钉钉（含 HMAC-SHA256 加签）、通用 Webhook 与邮件渠道；落地节点离线、高负载、进程 `FATAL`、Cron 失败/超时、队列积压规则判定，支持 `fingerprint` 收敛冷却与维护静默时间窗。
- [x] **2.4 RBAC 细粒度鉴权与全量 Diff 审计**
  - `center/internal/rbac/`：落地 `super_admin` / `ops_engineer` / `viewer` 角色模型与节点标签作用域（`Label Selector`）拦截。
  - `center/internal/audit/`：落地只追加写操作审计拦截器，自动计算配置/任务变更前后 Unified Diff 文本并脱敏敏感凭据。
- [x] **2.5 Web 控制台 Phase 2 页面**
  - 完成 `CronJobsView.vue`（任务编排、执行历史与输出查看）、`AlertsView.vue`（渠道、规则与事件中心）、`AuditRbacView.vue`（角色授权与带 `DiffViewer.vue` 高亮的操作审计台）。

> **Phase 2 验收门禁**：模拟停止 Center 期间 Agent 照常触发秒级定时任务，重启 Center 后执行记录完整幂等补传且无重复；超时脚本被整棵进程组干净强杀；所有写操作均可在审计台查看完整 Diff。

---

## Phase 3：异构队列中心、远程灰度自升级、OIDC 单点登录与交付套件

- [x] **3.1 可插拔 `PayloadDecoder` 解码链与 Redis `QueueDriver`**
  - `pkg/decoder/`：实现 `base64`、`gzip`（防解压炸弹）、`json_pretty` 及纯 Go 安全 `php_serialize` 解析器，覆盖多级串联单测。
  - `pkg/queuedriver/redis/` & `center/internal/queue/`：中心化连接池直连 Redis，支持 List / Stream / ZSet 延迟队列水位监控、消息无损预览解码、死信队列 Lua 脚本原子单条/批量重推与异步清空。
- [x] **3.2 Agent 远程灰度自升级与 OIDC/OAuth2 接入**
  - `center/internal/release/` & `agent/internal/upgrader/`：上传多架构 Agent 二进制自动计算 SHA256，按节点或标签灰度下发 `SELF_UPGRADE`，Agent 下载校验、自检、原子重命名并退出触发 `systemd` 重启。
  - `center/internal/auth/oidc.go`：实现标准 OIDC Discovery / OAuth2 Authorization Code + PKCE 登录回调与角色自动映射。
  - `pkg/processdriver/systemd/`：扩展 Linux `SystemdDriver` 实现（满足多引擎平滑演进）。
- [x] **3.3 Web 控制台 Phase 3 页面与全套生产部署脚本**
  - 完成 `QueuesView.vue`（队列水位、解码器链可视化查看、死信勾选重推）、`ReleasesView.vue`（版本仓库与灰度升级面板）、登录页 OIDC 跳转。
  - 交付 `build.ps1`、`Makefile`、`deploy/systemd/*.service`、`deploy/nginx/server-center.conf`、`deploy/scripts/{install-center.sh,install-agent.sh}` 及根 `README.md`。

> **最终全量交付验收门禁**：
> 1. Windows 11 本地 `go test ./...` 全绿，`pnpm --dir web build` 零类型错误；
> 2. 成功构建包含嵌入式前端静态资源的 Windows 本地可执行包与 Linux `amd64` 全静态生产二进制（`CGO_ENABLED=0`）。
