# 05. 关键接口抽象定义（Go Interface 规范）

所有核心能力均在 `pkg/` 下通过强类型 Go 接口解耦，确保未来扩展 `SystemdDriver`、`DockerDriver`、`RabbitMQDriver`、`KafkaDriver` 时对上层调度与 HTTP API **零侵入修改**。

---

## 1. 常驻进程管控抽象：`ProcessDriver`（`pkg/processdriver/driver.go`）

```go
package processdriver

import "context"

type State string

const (
	StateStopped  State = "STOPPED"
	StateStarting State = "STARTING"
	StateRunning  State = "RUNNING"
	StateBackoff  State = "BACKOFF"
	StateStopping State = "STOPPING"
	StateExited   State = "EXITED"
	StateFatal    State = "FATAL"
	StateUnknown  State = "UNKNOWN"
)

type Process struct {
	Driver        string  `json:"driver"`
	Name          string  `json:"name"`
	Group         string  `json:"group"`
	State         State   `json:"state"`
	PID           int32   `json:"pid"`
	UptimeSec     int64   `json:"uptime_sec"`
	CPUPercent    float64 `json:"cpu_percent"`
	RSSBytes      uint64  `json:"rss_bytes"`
	StdoutLogfile string  `json:"stdout_logfile"`
	StderrLogfile string  `json:"stderr_logfile"`
	Description   string  `json:"description"`
}

// ProcessDriver 屏蔽 Supervisor / Systemd / Docker 进程管理差异
type ProcessDriver interface {
	// Name 返回驱动唯一标识，如 "supervisor" / "systemd"
	Name() string

	// Available 探测当前宿主机是否具备该驱动运行条件（如 /var/run/supervisor.sock 是否存在可读写）
	Available(ctx context.Context) bool

	// List 获取当前受管全量进程状态
	List(ctx context.Context) ([]Process, error)

	// Start / Stop / Restart 控制单个或进程组（支持 "group:*" 语法）
	Start(ctx context.Context, name string, wait bool) error
	Stop(ctx context.Context, name string, wait bool) error
	Restart(ctx context.Context, name string) error

	// Reload 触发配置重读与差异平滑应用（如 Supervisor reread + add/remove changed groups）
	Reload(ctx context.Context) (added, changed, removed []string, err error)

	// WriteConfig 原子写入托管配置文件（先写临时文件校验再 rename）并可选触发 Reload
	WriteConfig(ctx context.Context, fileName string, content []byte, autoReload bool) error

	// ResolveLogPath 获取指定进程的 stdout / stderr 宿主机真实日志文件路径，供 LogTailer 直接监听 inode
	ResolveLogPath(ctx context.Context, name string, stream string) (string, error)
}
```

### `SupervisorDriver` 零端口对接核心要点
- 使用标准库 `net/http.Client` 自定义 `Transport.DialContext` 直连 Unix Domain Socket（默认 `/var/run/supervisor.sock`，支持配置覆盖）：
  ```go
  DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
      var d net.Dialer
      return d.DialContext(ctx, "unix", socketPath)
  }
  ```
- 请求 URL 固定为 `http://unix/RPC2`，封装轻量纯 Go XML-RPC 编解码器（调用 `supervisor.getAllProcessInfo`、`supervisor.startProcess`、`supervisor.stopProcess`、`supervisor.reloadConfig`），**零第三方重依赖、无需宿主机开放 9001 TCP 端口**。

---

## 2. 队列中心化管控抽象：`QueueDriver`（`pkg/queuedriver/driver.go`）

```go
package queuedriver

import (
	"context"
	"time"
)

type QueueStats struct {
	QueueName       string  `json:"queue_name"`
	ReadyCount      int64   `json:"ready_count"`       // 待消费积压数
	DelayedCount    int64   `json:"delayed_count"`     // 延迟队列消息数 (如 ZSet)
	ReservedCount   int64   `json:"reserved_count"`    // 处理中未 Ack 数
	DeadLetterCount int64   `json:"dead_letter_count"` // 死信积压数
	ConsumeRateSec  float64 `json:"consume_rate_sec"`  // 基于滑动窗口计算的每秒消费速率
}

type RawMessage struct {
	ID          string            `json:"id"`           // 消息唯一标识或偏移索引
	Queue       string            `json:"queue"`
	Payload     []byte            `json:"payload"`      // 原始字节流，交由 PayloadDecoder 管道解码展示
	ScoreOrETA  int64             `json:"score_or_eta"` // 延迟队列到期时间戳
	Attempts    int               `json:"attempts"`
	Headers     map[string]string `json:"headers,omitempty"`
	EnqueuedAt  *time.Time        `json:"enqueued_at,omitempty"`
}

type ReplayResult struct {
	Requested int `json:"requested"`
	Replayed  int `json:"replayed"`
	Skipped   int `json:"skipped"`
}

// QueueDriver 由 Center 统一维护长连接池直连消息中间件
type QueueDriver interface {
	Type() string
	Ping(ctx context.Context) error
	Close() error

	// DiscoverQueues 自动发现或按配置模式列出队列及实时水位
	ListQueueStats(ctx context.Context, pattern string) ([]QueueStats, error)

	// PeekReady / PeekDelayed / PeekDeadLetters 无损预览消息（不弹出正常待消费消息）
	PeekReady(ctx context.Context, queue string, offset, limit int64) ([]RawMessage, error)
	PeekDelayed(ctx context.Context, delayedQueue string, offset, limit int64) ([]RawMessage, error)
	PeekDeadLetters(ctx context.Context, dlq string, offset, limit int64) ([]RawMessage, error)

	// ReplayDeadLetters 通过原子脚本（如 Redis Lua）将指定死信安全重推回目标消费队列
	ReplayDeadLetters(ctx context.Context, dlq, targetQueue string, msgIDs []string, batchLimit int) (ReplayResult, error)

	// DeleteDeadLetters 清理确认废弃的死信消息
	DeleteDeadLetters(ctx context.Context, dlq string, msgIDs []string) (int, error)

	// PurgeQueue 高危操作：清空指定队列（强制要求上层异步任务 + 二次确认 + 全量审计）
	PurgeQueue(ctx context.Context, queue string) (int64, error)
}
```

---

## 3. 可插拔异构消息解码管道：`PayloadDecoder`（`pkg/decoder/pipeline.go`）

解决同一套 Redis/MQ 中同时存在 **Go/Node 标准 JSON**、**Gzip 压缩报文**、**Laravel/Symfony PHP `serialize()` 序列化对象** 的可视化排障痛点，且**绝不调用宿主机 PHP 进程（防反序列化 RCE 漏洞）**。

```go
package decoder

import "context"

type DecodedView struct {
	DecoderChain []string          `json:"decoder_chain"` // 实际经过的解码器名称链
	ContentType  string            `json:"content_type"`  // "application/json" | "text/plain" | "hex"
	Formatted    string            `json:"formatted"`     // 可读格式化字符串（供前端高亮查看）
	Metadata     map[string]string `json:"metadata,omitempty"`
	Lossless     bool              `json:"lossless"`      // 是否支持编辑后无损逆向编码重推
}

// PayloadDecoder 单个编解码算子
type PayloadDecoder interface {
	Name() string
	Decode(ctx context.Context, input []byte) (output []byte, meta map[string]string, err error)
	// Encode 可选支持（如 json / gzip / base64 支持修改参数后重编码；只读解析器返回 ErrReadOnlyCodec）
	Encode(ctx context.Context, edited []byte) ([]byte, error)
}

// Pipeline 按队列配置串联多个解码算子，例如：base64 -> gzip -> php_serialize -> json_pretty
type Pipeline struct {
	steps []PayloadDecoder
}

func (p *Pipeline) Inspect(ctx context.Context, raw []byte) (*DecodedView, error)
```

- **内置解码器清单**：
  1. `base64`：标准与 URL-Safe Base64 自动识别解码；
  2. `gzip` / `zlib`：带解压炸弹防护（`io.LimitReader` 限制单条解压后最大 `2MB`）；
  3. `php_serialize`：纯 Go 词法/语法分析器，安全解析 PHP `s:/i:/d:/b:/N;/a:/O:` 结构（包括 Laravel `Illuminate\Queue\CallQueuedHandler` 的 `command` 字段嵌套反序列化展示），输出清晰缩进 JSON，彻底杜绝 PHP `__wakeup`/`__destruct` 注入风险；
  4. `json_pretty`：美化缩进并提取关键业务追踪键（如 `job`, `uuid`, `trace_id`）。

---

## 4. 模板化告警分发抽象：`AlertChannel`（`pkg/alert/channel.go`）

```go
package alert

import (
	"context"
	"time"
)

type Severity string

const (
	SeverityInfo     Severity = "INFO"
	SeverityWarning  Severity = "WARN"
	SeverityCritical Severity = "CRITICAL"
)

type Event struct {
	Fingerprint string            `json:"fingerprint"` // 同源告警收敛指纹，如 "NODE_OFFLINE:node_01"
	RuleName    string            `json:"rule_name"`
	Severity    Severity          `json:"severity"`
	Status      string            `json:"status"`      // "FIRING" | "RESOLVED"
	Target      string            `json:"target"`
	Summary     string            `json:"summary"`
	Labels      map[string]string `json:"labels"`
	Details     map[string]any    `json:"details"`
	FiredAt     time.Time         `json:"fired_at"`
	ResolvedAt  *time.Time        `json:"resolved_at,omitempty"`
}

// AlertChannel 抽象飞书、企业微信、钉钉、通用 Webhook 与邮件渠道
type AlertChannel interface {
	Type() string // "feishu" | "wecom" | "dingtalk" | "webhook" | "email"
	ValidateConfig() error
	Send(ctx context.Context, event Event) error
}
```
