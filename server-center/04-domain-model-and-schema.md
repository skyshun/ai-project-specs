# 04. 核心领域模型与数据库表结构设计

控制中心（Center）作为唯一状态真相源（Source of Truth），通过 **GORM v2** 统一适配 **MySQL 8.0+ / PostgreSQL 15+ / 纯 Go SQLite（`glebarez/sqlite`）**；节点探针（Agent）使用纯 Go **bbolt（BoltDB）** 持久化最小自治状态。

---

## 1. 核心领域 ER 关系图

```mermaid
erDiagram
    USERS ||--o{ USER_ROLES : "拥有"
    ROLES ||--o{ USER_ROLES : "分配给"
    ROLES ||--o{ ROLE_PERMISSIONS : "包含"
    PERMISSIONS ||--o{ ROLE_PERMISSIONS : "归属"
    USERS ||--o{ AUDIT_LOGS : "产生操作"

    NODES ||--o{ NODE_PROCESSES : "实时托管"
    NODES ||--o{ PROCESS_CONFIGS : "关联配置"
    NODES ||--o{ ASYNC_TASK_ITEMS : "执行目标"
    ASYNC_TASKS ||--|{ ASYNC_TASK_ITEMS : "拆分子单"

    CRON_JOBS ||--o{ CRON_JOB_RUNS : "触发记录"
    NODES ||--o{ CRON_JOB_RUNS : "实际运行于"

    QUEUE_CONNECTIONS ||--o{ QUEUE_PIPELINES : "定制队列解码"

    ALERT_RULES ||--o{ ALERT_EVENTS : "命中产生"
    ALERT_CHANNELS ||--o{ ALERT_EVENTS : "通知投递"
```

---

## 2. Center 数据库核心表设计（全引擎兼容规范）

> **跨数据库兼容约定**：所有 JSON 字段统一使用 `TEXT`（GORM `serializer:json`）存储，时间戳统一存 `BIGINT`（毫秒级 Unix 时间戳）或标准 `DATETIME(3)`，避免 MySQL / PostgreSQL / SQLite 方言冲突。

### 2.1 节点与接入域（`nodes` / `bootstrap_tokens`）

#### 表 1：`nodes`（受管宿主机/容器节点表）
| 字段名 | 类型 | 约束 / 索引 | 说明 |
| :--- | :--- | :--- | :--- |
| `id` | `VARCHAR(64)` | `PK` | 节点唯一 UUID（如 `node_01j...`） |
| `name` | `VARCHAR(128)` | `NOT NULL, IDX` | 显示名称（默认取 hostname，支持运维重命名） |
| `hostname` | `VARCHAR(128)` | `NOT NULL` | 操作系统主机名 |
| `primary_ip` | `VARCHAR(64)` | `NOT NULL, IDX` | 主内网 IP |
| `ip_addrs_json` | `TEXT` | `NOT NULL` | 全部网卡 IP 数组 JSON |
| `labels_json` | `TEXT` | `NOT NULL` | 标签键值 JSON，如 `{"env":"prod","group":"payment"}` |
| `os_info_json` | `TEXT` | `NOT NULL` | OS、发行版（CentOS/Ubuntu）、内核、架构、CPU 核数、总内存 |
| `drivers_json` | `TEXT` | `NOT NULL` | 可用进程驱动列表 `["supervisor","systemd"]` |
| `agent_version` | `VARCHAR(32)` | `NOT NULL, IDX` | 当前运行 Agent 版本号 |
| `secret_hash` | `VARCHAR(128)` | `NOT NULL` | `node_secret` 的 SHA256/bcrypt 哈希 |
| `status` | `VARCHAR(24)` | `NOT NULL, IDX` | `ONLINE` / `OFFLINE` / `UPGRADING` / `DRAINING` |
| `metrics_json` | `TEXT` | `NULL` | 最新一次 CPU/内存/磁盘/负载/AgentRSS 快照（用于列表秒开） |
| `cron_version` | `BIGINT` | `DEFAULT 0` | 该节点已确认生效的 Cron 快照版本号 |
| `last_heartbeat_at` | `BIGINT` | `NOT NULL, IDX` | 最后心跳毫秒时间戳（超过 30s 巡检标为 `OFFLINE`） |
| `created_at` / `updated_at` | `DATETIME(3)` | `NOT NULL` | 创建与更新时间 |

#### 表 2：`bootstrap_tokens`（节点接入引导令牌表）
- 关键字段：`id(PK)`, `name`, `token_hash(UNIQUE)`, `default_labels_json`, `max_uses`, `used_count`, `expires_at`, `revoked(BOOL)`, `created_by`, `created_at`。

---

### 2.2 进程管控与异步任务域（`process_configs` / `node_processes` / `async_tasks`）

#### 表 3：`process_configs`（常驻进程托管配置表）
| 字段名 | 类型 | 约束 / 索引 | 说明 |
| :--- | :--- | :--- | :--- |
| `id` | `BIGINT` | `PK AUTO_INCREMENT` | 主键 |
| `name` | `VARCHAR(128)` | `NOT NULL, IDX` | 配置标识（如 `order-consumer`） |
| `driver` | `VARCHAR(32)` | `NOT NULL` | `supervisor` / `systemd` |
| `target_selector_json` | `TEXT` | `NOT NULL` | 绑定节点 ID 列表或标签选择器 `{"env":"prod"}` |
| `file_name` | `VARCHAR(128)` | `NOT NULL` | 目标配置文件名（如 `order-consumer.conf`） |
| `content` | `LONGTEXT` | `NOT NULL` | INI / Unit 配置正文 |
| `version` | `INT` | `NOT NULL DEFAULT 1` | 每次编辑自增，配合审计日志支持一键回滚 |
| `updated_by` / `updated_at` | `VARCHAR / DATETIME` | `NOT NULL` | 最后修改人与时间 |

#### 表 4：`node_processes`（节点实时进程状态镜像表）
- 联合唯一键：`UNIQUE(node_id, driver, name)`。
- 关键字段：`id(PK)`, `node_id(IDX)`, `driver`, `name`, `group_name`, `state`(`RUNNING`/`FATAL`/`STOPPED`...), `pid`, `uptime_sec`, `cpu_percent`, `rss_bytes`, `stdout_logfile`, `stderr_logfile`, `updated_at`。

#### 表 5：`async_tasks` & 表 6：`async_task_items`（异步控制指令主子表）
- `async_tasks`：`task_id(VARCHAR(64) PK)`, `action`(`PROC_RESTART`/`QUEUE_REPLAY`/`AGENT_UPGRADE`...), `title`, `operator_id`, `total_count`, `success_count`, `failed_count`, `status`(`PENDING`/`RUNNING`/`SUCCEEDED`/`PARTIAL_FAILED`/`FAILED`), `created_at`, `finished_at`。
- `async_task_items`：`command_id(VARCHAR(64) PK)`（下发给 Agent 的幂等键）, `task_id(IDX)`, `node_id(IDX)`, `target_name`, `status`, `exit_code`, `output_text`, `started_at`, `finished_at`。

---

### 2.3 分布式定时任务域（`cron_jobs` / `cron_job_runs`）

#### 表 7：`cron_jobs`（定时任务定义表）
| 字段名 | 类型 | 约束 / 索引 | 说明 |
| :--- | :--- | :--- | :--- |
| `id` | `BIGINT` | `PK AUTO_INCREMENT` | 任务 ID |
| `name` | `VARCHAR(128)` | `NOT NULL, IDX` | 任务名称 |
| `group_name` | `VARCHAR(64)` | `NOT NULL, IDX` | 业务分组 |
| `cron_expr` | `VARCHAR(64)` | `NOT NULL` | 6 位秒级表达式（如 `0 */5 * * * *`） |
| `command` | `TEXT` | `NOT NULL` | 执行命令（通过 `sh -c` 或显式参数数组启动进程组） |
| `work_dir` | `VARCHAR(255)` | `DEFAULT ''` | 工作目录 |
| `run_as_user` | `VARCHAR(64)` | `DEFAULT ''` | 执行系统用户 |
| `env_json` | `TEXT` | `NULL` | 注入环境变量键值 JSON |
| `route_strategy` | `VARCHAR(24)` | `NOT NULL` | `SPECIFIED`（指定节点）/ `RANDOM`（在线负载均衡）/ `BROADCAST`（全匹配节点广播） |
| `node_selector_json` | `TEXT` | `NOT NULL` | 节点 ID 集合或标签匹配条件 |
| `concurrency_policy` | `VARCHAR(24)` | `NOT NULL` | `SKIP` / `PARALLEL` / `REPLACE` |
| `timeout_sec` | `INT` | `DEFAULT 300` | 超时强杀秒数（触发 `-pgid` 进程树清理） |
| `max_retries` | `INT` | `DEFAULT 0` | 失败自动重试次数 |
| `retry_interval_sec` | `INT` | `DEFAULT 10` | 重试间隔秒数 |
| `enabled` | `BOOLEAN` | `DEFAULT TRUE, IDX` | 启停开关 |
| `version` | `BIGINT` | `NOT NULL` | 全局递增配置版本号（驱动 Agent 增量同步本地 `bbolt`） |
| `created_at` / `updated_at` | `DATETIME(3)` | `NOT NULL` | 时间戳 |

#### 表 8：`cron_job_runs`（定时任务执行历史归档表）
| 字段名 | 类型 | 约束 / 索引 | 说明 |
| :--- | :--- | :--- | :--- |
| `id` | `BIGINT` | `PK AUTO_INCREMENT` | 自增主键 |
| `run_uuid` | `VARCHAR(64)` | `UNIQUE NOT NULL` | **全局唯一幂等键**（离线恢复批量补传据此去重） |
| `job_id` | `BIGINT` | `NOT NULL, IDX` | 关联 `cron_jobs.id` |
| `node_id` | `VARCHAR(64)` | `NOT NULL, IDX` | 实际执行节点 ID |
| `trigger_type` | `VARCHAR(24)` | `NOT NULL` | `SCHEDULED` / `MANUAL` / `RETRY` / `OFFLINE_SYNC` |
| `status` | `VARCHAR(24)` | `NOT NULL, IDX` | `RUNNING` / `SUCCEEDED` / `FAILED` / `TIMEOUT` / `SKIPPED` / `KILLED` |
| `exit_code` | `INT` | `DEFAULT 0` | 进程退出码 |
| `started_at_ms` | `BIGINT` | `NOT NULL, IDX` | 开始时间（毫秒） |
| `ended_at_ms` | `BIGINT` | `DEFAULT 0` | 结束时间（毫秒） |
| `duration_ms` | `BIGINT` | `DEFAULT 0` | 执行耗时（毫秒） |
| `output_tail` | `MEDIUMTEXT` | `NULL` | 标准输出+错误合并尾部（最大 64KB） |
| `error_msg` | `VARCHAR(512)` | `DEFAULT ''` | 调度或系统级错误原因 |

---

### 2.4 队列管控与告警中心域

#### 表 9：`queue_connections` & 表 10：`queue_pipelines`
- `queue_connections`：`id(PK)`, `name`, `driver`(`redis`/`rabbitmq`/`kafka`), `encrypted_dsn`（AES-256-GCM 密文存储密码）, `db_index`, `tls_enabled`, `key_prefix`, `default_decoders_json`（如 `["json"]`）, `status`, `created_at`。
- `queue_pipelines`：`id(PK)`, `connection_id(IDX)`, `queue_pattern`（如 `laravel:queues:order*`）, `queue_layout`（如 `laravel_redis` / `bullmq` / `plain_list` / `redis_stream`）, `dlq_name`, `delayed_zset_name`, `decoder_chain_json`（如 `["gzip","php_serialize"]`）。

#### 表 11：`alert_channels`、表 12：`alert_rules`、表 13：`alert_events`
- `alert_channels`：`id(PK)`, `name`, `type`(`feishu`/`wecom`/`dingtalk`/`webhook`/`email`), `encrypted_config_json`（Webhook URL、加签 Secret、SMTP 凭据）, `template_body`, `enabled`。
- `alert_rules`：`id(PK)`, `name`, `target_type`(`NODE_OFFLINE`/`NODE_HIGH_LOAD`/`PROC_FATAL`/`CRON_FAILED`/`QUEUE_BACKLOG`), `condition_json`（阈值与持续周期）, `cooldown_sec`（告警收敛静默秒数，默认 600s）, `mute_windows_json`（维护静默时间窗）, `channel_ids_json`, `enabled`。
- `alert_events`：`id(PK)`, `rule_id(IDX)`, `fingerprint(IDX)`（同类事件收敛指纹）, `severity`(`WARN`/`CRITICAL`), `status`(`FIRING`/`RESOLVED`/`SILENCED`), `summary`, `detail_json`, `fired_at`, `resolved_at`。

---

### 2.5 企业安全：RBAC、全量审计与灰度发布域

#### 表 14~18：RBAC 权限模型（`users`, `roles`, `permissions`, `user_roles`, `role_permissions`）
- **`users`**：`id(PK)`, `username(UNIQUE)`, `display_name`, `email`, `password_hash`（本地登录使用 bcrypt）, `auth_provider`(`local`/`oidc`), `oidc_subject(IDX)`, `status`(`ACTIVE`/`DISABLED`), `last_login_at`。
- **内置预置角色**：
  1. `super_admin`：全局所有节点、队列、RBAC 与升级权限；
  2. `ops_engineer`：按角色绑定的 `node_selector_json`（如仅限 `env=staging` 或指定业务线标签）执行进程启停、Cron 编排与死信重推；
  3. `auditor` / `viewer`：只读查看监控大盘、实时日志与审计记录，严禁任何写操作。

#### 表 19：`audit_logs`（只追加不可篡改安全审计表）
| 字段名 | 类型 | 约束 / 索引 | 说明 |
| :--- | :--- | :--- | :--- |
| `id` | `BIGINT` | `PK AUTO_INCREMENT` | 审计流水号（禁止应用层提供 UPDATE / DELETE 接口） |
| `trace_id` | `VARCHAR(64)` | `NOT NULL, IDX` | 请求全链路追踪 ID |
| `operator_id` | `BIGINT` | `NOT NULL, IDX` | 操作用户 ID |
| `operator_name` | `VARCHAR(64)` | `NOT NULL` | 冗余保存操作时刻用户名 |
| `source_ip` | `VARCHAR(64)` | `NOT NULL` | 客户端真实来源 IP |
| `user_agent` | `VARCHAR(255)` | `DEFAULT ''` | 浏览器或 API 客户端标识 |
| `module` | `VARCHAR(32)` | `NOT NULL, IDX` | `NODE` / `PROCESS` / `CRON` / `QUEUE` / `RBAC` / `UPGRADE` |
| `action` | `VARCHAR(64)` | `NOT NULL, IDX` | 动作标识（如 `PROCESS_CONFIG_UPDATE`, `QUEUE_DLQ_REPLAY`） |
| `target_summary` | `VARCHAR(255)` | `NOT NULL` | 受影响节点或资源可读摘要 |
| `before_json` | `LONGTEXT` | `NULL` | 变更前快照 JSON（脱敏密钥字段） |
| `after_json` | `LONGTEXT` | `NULL` | 变更后快照 JSON（脱敏密钥字段） |
| `diff_text` | `LONGTEXT` | `NULL` | 标准 Unified Diff 文本，前端直接高亮渲染增删行 |
| `result_status` | `VARCHAR(24)` | `NOT NULL` | `INITIATED` / `SUCCEEDED` / `FAILED` / `DENIED` |
| `created_at` | `DATETIME(3)` | `NOT NULL, IDX` | 操作发生时间 |

#### 表 20：`agent_releases`（Agent 灰度升级包仓库表）
- 关键字段：`id(PK)`, `version(IDX)`, `os`(`linux`/`windows`), `arch`(`amd64`/`arm64`), `file_path`, `size_bytes`, `sha256_hex`, `release_notes`, `gray_selector_json`, `uploaded_by`, `created_at`。

---

## 3. Agent 本地 `bbolt` 存储结构（`agent.db`）

文件默认路径：Linux 为 `/var/lib/server-agent/agent.db`（权限 `0600`），Windows 本地调试为 `./data/agent.db`。

| Bucket 名称 | Key 格式 | Value 结构 | 淘汰与清理机制 |
| :--- | :--- | :--- | :--- |
| `meta` | `"node_identity"` / `"cron_version"` | JSON (`node_id`, `node_secret`) / `uint64` | 持久保留 |
| `cron_jobs` | `job_id` (8 字节大端序) | Protobuf 序列化的 `CronJobSpec` | 每次收到 `CronSyncSnapshot` 事务全量对齐 |
| `pending_runs` | `started_ms_be + "_" + run_uuid` | Protobuf 序列化的 `CronExecutionReport` | 网络恢复 `Ack` 后立即删除；超 `5,000` 条淘汰最旧项 |
| `executed_cmds` | `command_id` | JSON (`status`, `result`, `expire_at`) | 后台每小时清理超过 `24h` 的幂等防重记录 |
