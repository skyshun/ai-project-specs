# 统一运维管控平台（Server Center）架构规划总览与环境评估报告

> 本文档体系基于 [server-center.md](./server-center.md) 需求底稿编制，作为后续在 `<PROJECT_ROOT>` 目录直接落地全栈编码的**唯一工程蓝图与执行基准**。

---

## 1. 规划文档导航索引

| 编号 | 文档名称 | 核心覆盖内容 | 对应底稿章节 |
| :--- | :--- | :--- | :--- |
| 00 | [00-README.md](./00-README.md) | 架构总览、本地开发环境核验结论、技术选型定案 | 第 4、6、7 节 |
| 01 | [01-architecture-and-dataflow.md](./01-architecture-and-dataflow.md) | 分层架构全景图、注册认证流、异步指令流、日志背压流、断网自治恢复流 | 第 2、3、6.1 节 |
| 02 | [02-monorepo-structure.md](./02-monorepo-structure.md) | `<PROJECT_ROOT>` 完整目录树、模块边界与依赖方向约束 | 第 6.2、6.8、7.4 节 |
| 03 | [03-protobuf-protocol.md](./03-protobuf-protocol.md) | 控制流与数据流分离的 Protobuf v1 完整协议草案及 WebSocket 降级帧规范 | 第 3.1、6.3 节 |
| 04 | [04-domain-model-and-schema.md](./04-domain-model-and-schema.md) | ER 关系图、Center 七大核心域表结构设计、Agent 本地 `bbolt` Bucket 结构 | 第 6.4 节 |
| 05 | [05-core-interfaces.md](./05-core-interfaces.md) | `ProcessDriver`、`QueueDriver`、`PayloadDecoder`、`AlertChannel` Go 接口定义 | 第 3.2~3.4、6.5 节 |
| 06 | [06-ha-exception-and-security.md](./06-ha-exception-and-security.md) | 退避重连算法、指令幂等状态机、日志限流参数、进程组强杀、RBAC 与审计边界 | 第 3.3~3.6、6.6 节 |
| 07 | [07-deployment-cicd-and-linux-ops.md](./07-deployment-cicd-and-linux-ops.md) | 静态交叉编译、`go:embed` 单体打包、`systemd` 模板、Nginx 配置、CentOS/Ubuntu 运维指南 | 第 6.7、7.2 节 |
| 08 | [08-coding-execution-checklist.md](./08-coding-execution-checklist.md) | Phase 1 ~ Phase 3 文件级编码执行清单、模块验收指标与联调步骤 | 第 5、6.8、7.3 节 |

---

## 2. 本地开发环境（Windows 11）核验与兼容性结论

经实测核验当前本地开发环境，**现有 Go 与 Node 版本完全满足全部研发与跨平台构建需求，无需升级更高版本**：

| 环境项 | 本地实测状态 | 架构要求评估 | 工程适配策略 |
| :--- | :--- | :--- | :--- |
| **Go 编译器** | `go1.24.5 windows/amd64` | **完全满足**（无需升级） | 原生支持 `CGO_ENABLED=0` 静态交叉编译 Linux `amd64/arm64` 二进制 |
| **Go 环境变量** | `CGO_ENABLED=0`, `GOPROXY=https://goproxy.cn,direct` | **开箱即用** | SQLite 驱动选用纯 Go 实现 `github.com/glebarez/sqlite`，彻底规避 Windows 无 GCC 编译报错 |
| **Node.js / 包管理** | `v20.19.5`（及 `22.x`）、`npm 10.8.2`、`pnpm` | **完全满足**（无需升级） | 完美支持 Vite 6 + Vue 3.5 + TypeScript 5 + Naive UI + `@xterm/xterm` |
| **Protobuf 工具链** | 当前系统 `PATH` 未预装 `protoc` / `buf` | **免装 C++ 依赖兼容** | ① 仓库内置预生成 `.pb.go` 契约代码，拉取即 `go build`；② 协议变更通过 `go run github.com/bufbuild/buf/cmd/buf@latest` 纯 Go 方式生成 |
| **Windows 本地联调** | 开发机为 Windows，生产机为 Linux | **双平台条件编译** | 通过 Go Build Tags（`!windows` / `windows`）隔离 `Setpgid` 进程组强杀、Unix Socket 与文件 `inode` 追踪，保障本地 Windows 可直接编译调试，生产 Linux 发挥完整内核特性 |

---

## 3. 技术栈最终收敛定案

针对需求底稿中的多选技术项（如 `Gin 或 Echo`、`GORM 或 Ent`），为保证代码结构统一与长期低成本维护，定案如下：

| 模块层级 | 最终定案选型 | 定案理由与关键约束 |
| :--- | :--- | :--- |
| **前端控制台** | Vue 3.5 + TypeScript 5 + Vite 6 + Pinia + Naive UI + `@xterm/xterm` | 深色运维视觉、虚拟表格支撑千级节点/队列项，`@xterm/xterm` 承接实时 ANSI 彩色日志流 |
| **前端实时通道** | 原生 `EventSource` (SSE) + REST 异步指令 | 全局单实例 `useRealtimeHub` 复用单条 SSE 连接分发心跳、任务进度与告警事件 |
| **中心端 Web 框架** | **Gin** (`github.com/gin-gonic/gin`) | 路由性能稳定、生态成熟，原生契合 SSE 流式 Flush、审计中间件与静态资源 `http.FS` 挂载 |
| **中心端 ORM 与存储** | **GORM v2** + MySQL 8 / PostgreSQL 15 / 纯 Go SQLite | 单二进制演练/中小规模直接启用内置 SQLite（零外部数据库依赖）；生产环境配置切换 MySQL/PG |
| **节点通信协议** | **gRPC (`google.golang.org/grpc`) + Protobuf v3** + WebSocket 降级层 | 控制流与数据流双 Stream 隔离；提供 `WebSocketConn` 适配 `net.Conn` 以穿透严苛七层代理 |
| **Agent 本地存储** | **bbolt** (`go.etcd.io/bbolt`) | 纯 Go 嵌入式事务 KV，常驻内存极低，支撑定时任务快照与断网执行记录持久化 |
| **定时调度与指标** | `robfig/cron/v3` + `shirou/gopsutil/v4` | 秒级解析器 `cron.WithSeconds()`；纯 Go 采集 CPU/内存/磁盘/负载与进程信息 |
| **Agent 内存目标** | 常驻 RSS **≤ 25MB** | 禁用多余反射缓存、限制日志批处理环形队列上限（≤ 4MB）、按需启停 `TailLog` 协程 |

---

## 4. 核心设计红线（编码阶段强制检查项）

1. **零业务运行时耦合**：Agent 仅通过 Unix Domain Socket、系统调用与标准协议交互，绝不调用宿主机 Python/PHP 解释器实现管控逻辑。
2. **写操作全异步化**：任何跨节点进程控制、批量任务补跑、大队列重推/清理，HTTP 接口必须在 **50ms 内**落库并返回 `task_id`，严禁同步等待 Agent 执行完成。
3. **控制面与数据面隔离**：心跳与控制指令走独立高优 `ControlStream`；日志流与监控指标走低优限流 `TelemetryStream`，杜绝日志洪峰引发节点假死离线。
4. **进程树干净回收**：Linux 下所有子进程强制 `Setpgid: true`，超时或人工强杀先发 `SIGTERM`（宽限期可配，默认 3s）再对 `-pgid` 发送 `SIGKILL`，零孤儿进程残留。
5. **变更必留痕**：所有写接口统一经过审计拦截器，记录操作人、来源 IP、变更前后快照 JSON 与文本 Diff。
