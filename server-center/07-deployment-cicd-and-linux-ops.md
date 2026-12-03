# 07. 部署、CI/CD 规范与 Linux（CentOS / Ubuntu）线上安装运维手册

## 1. 全静态交叉编译与 `go:embed` 单体打包规范

### 1.1 构建流水线顺序
前端控制台构建产物在编译期直接嵌入 `server-center` 二进制中，生产环境只需分发 **1 个 `server-center` 二进制**（部署在管理机）与 **1 个 `server-agent` 二进制**（分发至各业务节点，无任何运行时依赖）。

```mermaid
flowchart LR
    A["1. 前端编译\ncd web && pnpm build"] --> B["2. 静态产物同步\n输出至 center/ui/dist"]
    B --> C["3. Center 静态编译\nCGO_ENABLED=0 GOOS=linux go build"]
    B --> D["4. Agent 极简静态编译\nCGO_ENABLED=0 GOOS=linux go build"]
    C --> E["产物: dist/server-center-linux-amd64\n(含完整 Web 控制台)"]
    D --> F["产物: dist/server-agent-linux-amd64 + .sha256\n(兼容 CentOS 7 / Ubuntu / 容器)"]
```

### 1.2 Windows 11 本地交叉编译命令（`build.ps1` 核心逻辑）
在本地 Windows 11（PowerShell）可直接一键打出线上 CentOS / Ubuntu 生产包：
```powershell
# 1. 构建前端并输出至 center/ui/dist
Push-Location web
pnpm install --frozen-lockfile
pnpm run build
Pop-Location

# 2. 静态交叉编译 Linux amd64 控制中心与节点探针（零 glibc 依赖，兼容 CentOS 7+ 与 Ubuntu 20.04+）
$env:CGO_ENABLED = "0"
$env:GOOS = "linux"
$env:GOARCH = "amd64"

go build -trimpath -ldflags="-s -w -X server-center/pkg/version.Version=v1.0.0" -o dist/server-center-linux-amd64 ./center/cmd/center
go build -trimpath -ldflags="-s -w -X server-center/pkg/version.Version=v1.0.0" -o dist/server-agent-linux-amd64  ./agent/cmd/agent

# 生成自升级校验所需的 SHA256
Get-FileHash dist/server-agent-linux-amd64 -Algorithm SHA256 | Select-Object Hash, Path
```

---

## 2. `systemd` 生产托管服务模板

### 2.1 控制中心：`deploy/systemd/server-center.service`
```ini
[Unit]
Description=Server Center - Unified Operations Control Plane
After=network-online.target mysql.service postgresql.service
Wants=network-online.target

[Service]
Type=simple
User=servercenter
Group=servercenter
WorkingDirectory=/opt/server-center
Environment="SC_MASTER_KEY=请替换为32字节随机十六进制主密钥"
ExecStart=/opt/server-center/bin/server-center -config /etc/server-center/center.yaml
Restart=always
RestartSec=3s
LimitNOFILE=65535
StandardOutput=journal
StandardError=journal

[Install]
WantedBy=multi-user.target
```

### 2.2 节点探针：`deploy/systemd/server-agent.service`
> **关键配置说明**：
> - `KillMode=process`：重启或自升级 `server-agent` 时，**仅停止 Agent 自身进程**，绝不误杀其之前拉起或受管的业务进程；
> - `Restart=always`：当 Agent 完成灰度自升级原子替换二进制并主动退出时，`systemd` 在 `2s` 内自动用新二进制拉起，实现无感自升级。

```ini
[Unit]
Description=Server Center Node Agent
After=network-online.target supervisord.service supervisor.service
Wants=network-online.target

[Service]
Type=simple
User=root
WorkingDirectory=/var/lib/server-agent
ExecStart=/usr/local/bin/server-agent -config /etc/server-agent/agent.yaml
Restart=always
RestartSec=2s
KillMode=process
LimitNOFILE=65535
MemoryHigh=40M
MemoryMax=80M
StandardOutput=journal
StandardError=journal

[Install]
WantedBy=multi-user.target
```

---

## 3. Nginx 网关推荐配置（`deploy/nginx/server-center.conf`）

```nginx
map $http_upgrade $connection_upgrade {
    default upgrade;
    ''      close;
}

server {
    listen 443 ssl http2;
    server_name ops.example.com;

    ssl_certificate     /etc/nginx/ssl/ops.example.com.crt;
    ssl_certificate_key /etc/nginx/ssl/ops.example.com.key;
    ssl_protocols       TLSv1.2 TLSv1.3;

    # Agent 升级包上传允许较大体积
    client_max_body_size 100m;

    # 1. SSE 实时事件与日志流路由（强制关闭代理缓冲，防 60s 断流与日志卡顿）
    location /api/v1/stream/ {
        proxy_pass         http://127.0.0.1:8080;
        proxy_http_version 1.1;
        proxy_set_header   Connection "";
        proxy_set_header   Host $host;
        proxy_set_header   X-Real-IP $remote_addr;
        proxy_set_header   X-Forwarded-For $proxy_add_x_forwarded_for;

        proxy_buffering    off;
        proxy_cache        off;
        chunked_transfer_encoding on;
        add_header         X-Accel-Buffering "no";

        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
    }

    # 2. Agent WebSocket 降级接入端点（用于无法直通 gRPC 的严苛网络）
    location /grpc-ws {
        proxy_pass         http://127.0.0.1:8080;
        proxy_http_version 1.1;
        proxy_set_header   Upgrade $http_upgrade;
        proxy_set_header   Connection $connection_upgrade;
        proxy_set_header   Host $host;
        proxy_set_header   X-Real-IP $remote_addr;
        proxy_read_timeout 3600s;
    }

    # 3. Agent 原生 gRPC 双向流转发（HTTP/2 h2c -> Center 9090）
    location /servercenter.v1. {
        grpc_pass          grpc://127.0.0.1:9090;
        grpc_read_timeout  3600s;
        grpc_send_timeout  3600s;
        grpc_socket_keepalive on;
    }

    # 4. 常规 REST API 与内嵌前端静态控制台
    location / {
        proxy_pass         http://127.0.0.1:8080;
        proxy_http_version 1.1;
        proxy_set_header   Host $host;
        proxy_set_header   X-Real-IP $remote_addr;
        proxy_set_header   X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header   X-Forwarded-Proto $scheme;
    }
}
```

---

## 4. 线上 Linux（CentOS & Ubuntu）安装部署与运行实操指南

### 4.1 环境差异对照表（CentOS vs Ubuntu）

| 项目 | CentOS 7 / 8 / Rocky / AlmaLinux | Ubuntu 20.04 / 22.04 / 24.04 |
| :--- | :--- | :--- |
| **Supervisor 服务名** | `supervisord.service` | `supervisor.service` |
| **Supervisor 主配置** | `/etc/supervisord.conf` | `/etc/supervisor/supervisord.conf` |
| **子配置托管目录** | `/etc/supervisord.d/*.ini` | `/etc/supervisor/conf.d/*.conf` |
| **默认 Unix Socket 路径** | `/var/run/supervisor/supervisor.sock` 或 `/var/run/supervisor.sock` | `/var/run/supervisor.sock` |
| **防火墙工具** | `firewalld`（且需注意 SELinux） | `ufw` |

---

### 4.2 第一步：部署控制中心（Center 所在管理服务器）

1. **创建专用系统用户与目录**（CentOS 与 Ubuntu 通用）：
   ```bash
   sudo useradd -r -s /sbin/nologin servercenter || true
   sudo mkdir -p /opt/server-center/bin /opt/server-center/data /opt/server-center/releases /etc/server-center
   ```
2. **上传静态编译产物与配置文件**：
   ```bash
   sudo cp server-center-linux-amd64 /opt/server-center/bin/server-center
   sudo chmod +x /opt/server-center/bin/server-center
   sudo cp center.example.yaml /etc/server-center/center.yaml
   sudo chown -R servercenter:servercenter /opt/server-center /etc/server-center
   ```
   - 轻量快速启动默认使用内置 SQLite（`/opt/server-center/data/center.db`）；大规模生产修改 `/etc/server-center/center.yaml` 中的 `database.driver: mysql` 及 `dsn`。
3. **防火墙放行端口**（仅管理机需要放行 443，若 Agent 直连 gRPC 端口则放行 9090；**业务节点无需放行任何端口**）：
   - **CentOS (`firewalld`)**：
     ```bash
     sudo firewall-cmd --permanent --add-service=https
     sudo firewall-cmd --permanent --add-port=9090/tcp
     sudo firewall-cmd --reload
     # 若启用了 SELinux，允许 Nginx 转发至本地 8080/9090 端口：
     sudo setsebool -P httpd_can_network_connect 1
     ```
   - **Ubuntu (`ufw`)**：
     ```bash
     sudo ufw allow 443/tcp
     sudo ufw allow 9090/tcp
     ```
4. **启动并设置开机自启**：
   ```bash
   sudo cp server-center.service /etc/systemd/system/
   sudo systemctl daemon-reload
   sudo systemctl enable --now server-center
   sudo systemctl status server-center
   ```
5. **获取初始管理员密码与接入引导令牌**：
   - 查看首次启动日志：`sudo journalctl -u server-center -n 50 --no-pager`（或使用默认初始化账号登录后在【节点管理 -> 接入节点】一键生成安装命令）。

---

### 4.3 第二步：在业务节点（CentOS / Ubuntu）配置 Supervisor 与安装 Agent

1. **确认业务机 Supervisor 开启仅本机 Unix Socket（严禁开启 `inet_http_server` 9001 端口）**：
   - **CentOS**（编辑 `/etc/supervisord.conf`）：
     ```ini
     [unix_http_server]
     file=/var/run/supervisor.sock
     chmod=0700

     [rpcinterface:supervisor]
     supervisor.rpcinterface_factory = supervisor.rpcinterface:make_main_rpcinterface
     ```
     重启生效：`sudo systemctl enable --now supervisord`
   - **Ubuntu**（安装 `sudo apt-get update && sudo apt-get install -y supervisor`，编辑 `/etc/supervisor/supervisord.conf` 确保 `[unix_http_server]` 为 `file=/var/run/supervisor.sock`）：
     重启生效：`sudo systemctl enable --now supervisor`

2. **部署并启动 `server-agent`**（目标节点零入站端口）：
   ```bash
   sudo mkdir -p /etc/server-agent /var/lib/server-agent
   sudo cp server-agent-linux-amd64 /usr/local/bin/server-agent
   sudo chmod +x /usr/local/bin/server-agent
   ```
   写入 `/etc/server-agent/agent.yaml`（注意根据 CentOS / Ubuntu 设置对应的 `conf_dir`）：
   ```yaml
   center:
     grpc_addr: "ops.example.com:9090"
     tls_enabled: true
     ws_fallback_url: "wss://ops.example.com/grpc-ws"
     bootstrap_token: "bt_xxxxxxxxxxxxxxxx"
   node:
     labels:
       env: "prod"
       os_family: "linux"
   storage:
     bolt_path: "/var/lib/server-agent/agent.db"
   supervisor:
     enabled: true
     socket_path: "/var/run/supervisor.sock"
     # Ubuntu 填 /etc/supervisor/conf.d ；CentOS 填 /etc/supervisord.d
     conf_dir: "/etc/supervisor/conf.d"
     conf_ext: ".conf" # CentOS 若默认 include *.ini 则填 .ini
   ```
   启动守护服务：
   ```bash
   sudo cp server-agent.service /etc/systemd/system/
   sudo systemctl daemon-reload
   sudo systemctl enable --now server-agent
   ```

3. **线上运行巡检与日常排障命令**：
   ```bash
   # 查看 Agent 连接状态与心跳日志
   sudo journalctl -u server-agent -f

   # 验证 Agent 内存占用（预期 RSS 稳定在 15MB ~ 25MB）
   ps -o pid,rss,vsz,comm -C server-agent
   ```
