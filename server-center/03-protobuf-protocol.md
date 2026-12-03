# 03. 核心 Protobuf 协议定义草案

协议层统一归口于 `proto/servercenter/v1/`，采用 **控制流（`NodeControlService`）与数据流（`NodeTelemetryService`）服务级双通道分离** 设计，彻底避免单节点高频日志与大报文上报阻塞心跳与紧急控制指令。

---

## 1. 通道隔离与降级传输规范

| 维度 | 控制流 (`NodeControlService`) | 数据流 (`NodeTelemetryService`) |
| :--- | :--- | :--- |
| **承载内容** | 节点注册、10s 心跳、进程启停、Cron 快照同步、手动触发/强杀、灰度自升级 | 15s 宿主机指标、进程列表快照、实时日志批流（`LogBatch`）、离线 Cron 批量补传 |
| **消息体积限制** | 单帧 ≤ `1MB`，平均 `< 2KB` | 单帧 ≤ `4MB`，日志单批封顶 `32KB` |
| **拥塞策略** | 独立高优发送队列，严禁丢包，超时立即重连 | 有界环形缓冲（128 批），满载采样丢弃最旧日志并统计 `dropped_lines` |
| **默认传输** | gRPC over HTTP/2 + TLS 1.3 / mTLS | 同左（复用底层连接但独立 HTTP/2 Stream 与应用层 Worker） |
| **严苛七层网关降级** | `wss://<host>/grpc-ws` WebSocket Binary Frame 封装为 `net.Conn` 供 gRPC Dialer 使用 | 同左 |

---

## 2. `common.proto` — 通用模型与枚举

```protobuf
syntax = "proto3";

package servercenter.v1;

option go_package = "server-center/proto/gen/go/servercenter/v1;scv1";

// 节点运行状态
enum NodeStatus {
  NODE_STATUS_UNSPECIFIED = 0;
  NODE_STATUS_ONLINE      = 1;
  NODE_STATUS_OFFLINE     = 2;
  NODE_STATUS_UPGRADING   = 3;
  NODE_STATUS_DRAINING    = 4;
}

// 进程标准运行态（屏蔽 Supervisor / Systemd / Docker 底层差异）
enum ProcessState {
  PROCESS_STATE_UNSPECIFIED = 0;
  PROCESS_STATE_STOPPED     = 1;
  PROCESS_STATE_STARTING    = 2;
  PROCESS_STATE_RUNNING     = 3;
  PROCESS_STATE_BACKOFF     = 4;
  PROCESS_STATE_STOPPING    = 5;
  PROCESS_STATE_EXITED      = 6;
  PROCESS_STATE_FATAL       = 7;
  PROCESS_STATE_UNKNOWN     = 8;
}

// 控制指令动作类型
enum CommandAction {
  COMMAND_ACTION_UNSPECIFIED     = 0;
  COMMAND_ACTION_PROC_LIST       = 1;  // 刷新进程列表
  COMMAND_ACTION_PROC_START      = 2;  // 启动进程
  COMMAND_ACTION_PROC_STOP       = 3;  // 停止进程
  COMMAND_ACTION_PROC_RESTART    = 4;  // 重启进程
  COMMAND_ACTION_PROC_RELOAD     = 5;  // 重载配置 (reread + update)
  COMMAND_ACTION_PROC_WRITE_CONF = 6;  // 下发托管配置并重载
  COMMAND_ACTION_CRON_TRIGGER    = 7;  // 立即触发一次定时任务（手动补跑/RANDOM 调度）
  COMMAND_ACTION_CRON_KILL       = 8;  // 强杀执行中的任务进程组 (-pgid)
  COMMAND_ACTION_LOG_TAIL_START  = 9;  // 开启按需日志追踪
  COMMAND_ACTION_LOG_TAIL_STOP   = 10; // 停止日志追踪释放句柄
  COMMAND_ACTION_SELF_UPGRADE    = 11; // 执行灰度自升级
}

// 指令执行状态
enum CommandStatus {
  COMMAND_STATUS_UNSPECIFIED = 0;
  COMMAND_STATUS_ACCEPTED    = 1;
  COMMAND_STATUS_RUNNING     = 2;
  COMMAND_STATUS_SUCCEEDED   = 3;
  COMMAND_STATUS_FAILED      = 4;
  COMMAND_STATUS_TIMEOUT     = 5;
}

// 定时任务防重入并发策略
enum ConcurrencyPolicy {
  CONCURRENCY_POLICY_UNSPECIFIED = 0;
  CONCURRENCY_POLICY_SKIP        = 1; // 前序未结束则跳过本次触发
  CONCURRENCY_POLICY_PARALLEL    = 2; // 允许并发重入执行
  CONCURRENCY_POLICY_REPLACE     = 3; // 强杀前序进程组后启动新实例
}

// 宿主机静态画像
message HostInfo {
  string hostname          = 1;
  repeated string ip_addrs = 2;
  string os                = 3; // linux / windows
  string platform          = 4; // centos / ubuntu / debian / rocky
  string platform_version  = 5; // 7.9 / 22.04
  string kernel_version    = 6;
  string arch              = 7; // amd64 / arm64
  int32  cpu_cores         = 8;
  uint64 mem_total_bytes   = 9;
  uint64 disk_total_bytes  = 10;
  string agent_version     = 11;
  repeated string drivers  = 12; // ["supervisor", "systemd"]
}

// 常驻进程摘要
message ProcessInfo {
  string driver         = 1; // supervisor / systemd
  string name           = 2;
  string group          = 3;
  ProcessState state    = 4;
  int32  pid            = 5;
  int64  uptime_sec     = 6;
  double cpu_percent    = 7;
  uint64 rss_bytes      = 8;
  string stdout_logfile = 9;
  string stderr_logfile = 10;
  string description    = 11;
}
```

---

## 3. `control.proto` — 注册握手与双向控制流

```protobuf
syntax = "proto3";

package servercenter.v1;

option go_package = "server-center/proto/gen/go/servercenter/v1;scv1";

import "servercenter/v1/common.proto";

service NodeControlService {
  // 首次或重连握手：认证身份并获取短期会话 JWT 与心跳参数
  rpc RegisterNode(RegisterNodeRequest) returns (RegisterNodeResponse);

  // 高优先级双向控制长连接：心跳保活、异步指令下发与回执、Cron 快照同步、自升级触发
  rpc ControlStream(stream AgentControlFrame) returns (stream CenterControlFrame);
}

message RegisterNodeRequest {
  string node_id              = 1; // 首次注册为空，重连携带本地 bbolt 持久化的 ID
  string bootstrap_token      = 2; // 首次接入环境注册令牌
  string node_secret          = 3; // 已注册节点专属密钥
  HostInfo host_info          = 4;
  map<string, string> labels  = 5; // 如 {"env":"prod","role":"queue-worker","region":"hz"}
  uint64 local_cron_version   = 6; // 本地 bbolt 当前缓存的 Cron 快照版本号
}

message RegisterNodeResponse {
  string node_id              = 1;
  string node_secret          = 2; // 首次注册或密钥轮换时下发
  string session_jwt          = 3; // Stream 鉴权 Bearer Token
  int32  heartbeat_sec        = 4; // 默认 10s
  int32  metrics_sec          = 5; // 默认 15s
  uint64 center_cron_version  = 6; // 若大于 local_cron_version，随后通过 ControlStream 推送快照
  int64  server_unix_ms       = 7; // 用于检测宿主机时钟漂移告警
}

// Agent -> Center 上行控制帧
message AgentControlFrame {
  int64 timestamp_ms = 1;
  oneof payload {
    HeartbeatPing       heartbeat      = 2;
    CommandAck          command_ack    = 3;
    CommandResult       command_result = 4;
    CronSyncApplied     cron_applied   = 5;
    CronExecutionReport cron_report    = 6; // 在线实时 Cron 状态快速上报
  }
}

// Center -> Agent 下行控制帧
message CenterControlFrame {
  int64 timestamp_ms = 1;
  oneof payload {
    HeartbeatPong    heartbeat_pong = 2;
    CommandRequest   command_req    = 3;
    CronSyncSnapshot cron_snapshot  = 4;
  }
}

message HeartbeatPing {
  uint64 seq                = 1;
  int64  agent_uptime_sec   = 2;
  uint64 agent_rss_bytes    = 3; // 自监控探针内存水位（监控 <= 30MB 目标）
  double load1              = 4;
  int32  running_procs      = 5;
  int32  active_cron_runs   = 6;
  uint64 local_cron_version = 7;
}

message HeartbeatPong {
  uint64 seq            = 1;
  int64  server_unix_ms = 2;
}

// 异步控制指令请求（带幂等键 command_id）
message CommandRequest {
  string        command_id  = 1; // 全局唯一幂等 UUID
  string        task_id     = 2; // 关联的父异步任务单号
  CommandAction action      = 3;
  int32         timeout_sec = 4;
  oneof target {
    ProcessActionTarget proc_target    = 10;
    CronTriggerTarget   cron_target    = 11;
    LogTailTarget       log_target     = 12;
    SelfUpgradeTarget   upgrade_target = 13;
  }
}

message ProcessActionTarget {
  string driver         = 1; // supervisor / systemd
  string program_name   = 2; // 如 "order-worker:order-worker_00" 或 "order-worker:*"
  string config_name    = 3; // 写配置时的文件名，如 "order-worker.conf"
  string config_content = 4; // 托管配置全文
}

message CronTriggerTarget {
  uint64 job_id        = 1;
  string run_uuid      = 2; // Center 预分配执行唯一号
  string trigger_type  = 3; // MANUAL / SCHEDULED_RANDOM / RETRY
  CronJobSpec job_spec = 4; // 用于未驻留本地快照的 RANDOM 动态路由任务立即执行
}

message LogTailTarget {
  string stream_id    = 1;
  string driver       = 2; // supervisor / file
  string program_name = 3;
  string log_path     = 4; // 直接文件路径或由驱动解析路径
  string stream_type  = 5; // stdout / stderr
  int32  tail_lines   = 6; // 初始回溯行数，默认 200
}

message SelfUpgradeTarget {
  string target_version = 1;
  string download_url   = 2;
  string sha256_hex     = 3;
  uint64 size_bytes     = 4;
}

message CommandAck {
  string        command_id = 1;
  CommandStatus status     = 2; // ACCEPTED / RUNNING
  string        message    = 3;
}

message CommandResult {
  string               command_id  = 1;
  string               task_id     = 2;
  CommandStatus        status      = 3; // SUCCEEDED / FAILED / TIMEOUT
  int32                exit_code   = 4;
  string               message     = 5;
  string               output      = 6;
  repeated ProcessInfo processes   = 7; // PROC_* 操作后顺带回传最新进程状态列表
}

// 定时任务单条规约（持久化至 Agent 本地 bbolt 支持断网自治）
message CronJobSpec {
  uint64              job_id             = 1;
  string              name               = 2;
  string              cron_expr          = 3; // 6 字段秒级表达式，如 "0 */5 * * * *"
  string              command            = 4;
  string              work_dir           = 5;
  string              run_as_user        = 6;
  map<string, string> env                = 7;
  int32               timeout_sec        = 8;
  int32               max_retries        = 9;
  int32               retry_interval_sec = 10;
  ConcurrencyPolicy   concurrency_policy = 11;
  bool                enabled            = 12;
}

message CronSyncSnapshot {
  uint64               version = 1;
  repeated CronJobSpec jobs    = 2; // 该节点应本地自治执行的完整任务集（SPECIFIED 命中本机 + BROADCAST）
}

message CronSyncApplied {
  uint64 version    = 1;
  int32  jobs_count = 2;
}

message CronExecutionReport {
  string run_uuid      = 1;
  uint64 job_id        = 2;
  string trigger_type  = 3; // SCHEDULED / MANUAL / RETRY / OFFLINE_SYNC
  string status        = 4; // RUNNING / SUCCEEDED / FAILED / TIMEOUT / SKIPPED / KILLED
  int64  started_at_ms = 5;
  int64  ended_at_ms   = 6;
  int32  exit_code     = 7;
  string output_tail   = 8; // 截断保留末尾最大 64KB 输出
  string error_msg     = 9;
}
```

---

## 4. `telemetry.proto` — 指标上报、实时日志批流与离线补传

```protobuf
syntax = "proto3";

package servercenter.v1;

option go_package = "server-center/proto/gen/go/servercenter/v1;scv1";

import "servercenter/v1/common.proto";
import "servercenter/v1/control.proto";

service NodeTelemetryService {
  // 周期上报宿主机资源指标与受管进程快照
  rpc ReportMetrics(stream MetricsReport) returns (TelemetryAck);

  // 上行实时日志批流（100ms 或 32KB 聚合封包 + 背压丢行统计）
  rpc PushLogStream(stream LogBatch) returns (TelemetryAck);

  // 网络恢复后批量幂等补传 bbolt 中积压的离线定时任务记录
  rpc SyncOfflineCronRuns(SyncOfflineCronRunsRequest) returns (SyncOfflineCronRunsResponse);
}

message MetricsReport {
  string               node_id          = 1;
  int64                collected_at_ms  = 2;
  double               cpu_usage_pct    = 3;
  double               mem_usage_pct    = 4;
  uint64               mem_used_bytes   = 5;
  double               disk_usage_pct   = 6;
  uint64               disk_used_bytes  = 7;
  double               load1            = 8;
  double               load5            = 9;
  double               load15           = 10;
  uint64               net_rx_bytes_sec = 11;
  uint64               net_tx_bytes_sec = 12;
  repeated ProcessInfo processes        = 13;
}

message LogBatch {
  string          stream_id     = 1;
  string          node_id       = 2;
  uint64          seq           = 3;
  int64           produced_ms   = 4;
  repeated string lines         = 5; // 单行上限 16KB，单批累计上限 32KB
  uint64          dropped_lines = 6; // 距离上一批因背压环形缓冲满丢弃的行数
  bool            rotated       = 7; // 本批是否发生了 logrotate 文件切换
  bool            eof           = 8;
}

message TelemetryAck {
  bool   ok      = 1;
  string message = 2;
}

message SyncOfflineCronRunsRequest {
  string                       node_id = 1;
  repeated CronExecutionReport reports = 2; // 单批上限 100 条
}

message SyncOfflineCronRunsResponse {
  repeated string acked_run_uuids = 1; // Center 已落库确认的 run_uuid，Agent 收到后从 bbolt 删除
}
```

---

## 5. `buf.yaml` 与零 C++ 依赖生成约定

- **开箱即编译**：生成产物统一提交在 `proto/gen/go/servercenter/v1/*.pb.go`，任何开发机或 CI 容器只需 `go build ./...` 即可直接构建，无需预装 C++ `protoc`。
- **协议演进命令**：当修改 `.proto` 时，直接在仓库根目录运行纯 Go 命令：
  ```powershell
  go run github.com/bufbuild/buf/cmd/buf@v1.47.2 generate proto
  ```
