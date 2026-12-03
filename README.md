# AI Project Specs

> 面向 AI 编程代理（AI Coding Agent）的 **规范驱动开发（Spec-Driven Development）** 工程蓝图、接口契约与全流程编码执行清单归档库。

仓库地址：<https://github.com/skyshun/ai-project-specs>

---

## 项目简介

本仓库用于集中存放和公开留存各类实战项目的 **AI 可执行规划文档（Executable Specs）**。

核心实践思路是将 **「架构规范、数据模型、接口契约、业务红线、分阶段任务清单、跨会话进度接力」** 与实际业务代码仓库物理隔离：
- **规划即指令**：每份规划均拆解至文件级改动清单、状态机边界与自动化验收门禁，AI 编程助手可直接依据文档自主推进从 0 到 1 的全栈编码交付。
- **契约先行**：在编写业务代码前先冻结数据库 DDL、OpenAPI / Protobuf 协议与核心接口定义，大幅降低多轮对话中的上下文漂移与返工率。
- **跨会话接力（Handoff）**：通过进度看板（`PROGRESS.md` / 执行清单中的 Handoff 区块）记录已完成项、锁定技术栈与验收结果，支持多轮长周期任务无损续跑。
- **留存与复盘**：记录不同类型项目（Web 业务系统、分布式运维基础设施等）下有效的 Spec 组织范式，作为个人工程资产与公开参考。

---

## 收录项目索引

| 项目目录 | 项目名称 | 核心技术栈 | Spec 组织范式 | 交付状态 | 入口文档 |
| :--- | :--- | :--- | :--- | :--- | :--- |
| [`expert-system`](./expert-system/) | **专家库管理系统**（C 端门户 + B 端后台） | PHP 8.2 / ThinkPHP 8.1 + Vue 3.5 / TypeScript / Vite + MySQL 5.7 | 全局铁律 + 契约集（DDL / OpenAPI / 状态机）+ 20 份逐任务 Plan + 进度看板 | Phase 0 ~ Phase 6（24 项任务）100% 验收完成 | [全局铁律](./expert-system/rules.md) · [进度看板](./expert-system/PROGRESS.md) · [OpenAPI](./expert-system/specs/02-openapi.yaml) |
| [`server-center`](./server-center/) | **统一运维管控平台**（Center + Agent + Web Console） | Go 1.24（Gin / GORM / gRPC / Protobuf / bbolt / `go:embed`）+ Vue 3.5 / Naive UI / `@xterm/xterm` | 需求底稿 → 分层架构蓝图（`00`~`07`）→ 文件级编码执行清单（`08`） | Stage 0 ~ Phase 3 全量模块 100% 验收完成 | [架构总览](./server-center/00-README.md) · [编码执行清单](./server-center/08-coding-execution-checklist.md) |

---

## 仓库目录结构

```text
ai-project-specs/
├── README.md                              # 本仓库总览与使用说明
├── LICENSE                                # MIT 开源许可协议
├── expert-system/                         # 项目一：专家库管理系统（任务驱动型 Spec 范式）
│   ├── README.md                          # 子项目导航入口
│   ├── rules.md                           # 研发全局铁律、工作区隔离与不可违背的业务红线
│   ├── PROGRESS.md                        # 分阶段 Backlog 与跨会话交接摘要（Session Handover）
│   ├── specs/                             # 冻结契约层：01-database.sql / 02-openapi.yaml / 03-state-machine.md
│   ├── plans/                             # T1.1 ~ T6.5 逐任务详细设计、改动清单与验收标准
│   └── scripts/                           # OpenAPI 自动同步至 ShowDoc 的辅助脚本
└── server-center/                         # 项目二：统一运维管控平台（架构蓝图型 Spec 范式）
    ├── server-center.md                   # 原始架构需求与设计底稿
    ├── 00-README.md                       # 规划导航索引、环境核验结论与技术栈定案
    ├── 01-architecture-and-dataflow.md    # 分层架构与核心数据流设计
    ├── 02-monorepo-structure.md           # Monorepo 目录树与模块依赖边界约束
    ├── 03-protobuf-protocol.md            # 控制流 / 数据流分离的 Protobuf v1 协议草案
    ├── 04-domain-model-and-schema.md      # 领域模型、ER 关系与存储结构（SQL + bbolt）
    ├── 05-core-interfaces.md              # 进程 / 队列 / 解码器 / 告警等核心 Go 接口抽象
    ├── 06-ha-exception-and-security.md    # 高可用退避重连、幂等状态机、背压限流与 RBAC 审计
    ├── 07-deployment-cicd-and-linux-ops.md# 静态交叉编译、单体打包与 Linux 运维部署指南
    └── 08-coding-execution-checklist.md   # Phase 1 ~ Phase 3 文件级编码清单与验收门禁
```

---

## AI 规范驱动研发工作流

本仓库沉淀了两种经实战验证的 Spec 驱动模式，均遵循相同的四步闭环：

1. **确立铁律与边界**：先明确技术栈版本、目录隔离规范与核心业务红线（如 `rules.md`、`00-README.md`），防止 AI 自由发挥破坏架构一致性。
2. **冻结核心契约**：优先生成并评审数据库 Schema、OpenAPI / Protobuf 协议、状态机与核心接口，作为前后端/多端编码的唯一真相源（Single Source of Truth）。
3. **拆解可执行清单**：将整体目标切分为可独立验收的 Phase / Task（含目标文件、边界条件与测试断言），要求 AI 按序实现并逐项跑通验证门禁。
4. **持续记录 Handoff**：每完成一个里程碑，由 AI 回写进度看板与变更摘要，确保开启新对话后只需读取入口文档即可无缝衔接。

### 驱动 AI 执行的参考提示词

```text
请先阅读以下规划文档作为本次编码任务的唯一基准：
1. 全局规则与架构总览：<项目入口文档，如 rules.md 或 00-README.md>
2. 契约与进度状态：<如 PROGRESS.md 或 08-coding-execution-checklist.md>

要求：
- 严格遵守文档中的技术栈锁定与核心设计红线；
- 按清单继续执行下一个未完成任务，并在目标代码仓库中落地实现；
- 完成代码后执行对应构建与自动化验收测试，确认全部通过后再回写进度文档。
```

---

## 说明与许可

- 本仓库仅归档**规划提示词、工程蓝图、契约文档与辅助工具脚本**，不包含对应项目的实际业务源代码。
- 文档中涉及的工作区路径与内部接口已替换为通用占位符（如 `<PROJECT_ROOT>`、`<SPECS_ROOT>`），若参考复用，请按自身本地环境替换并检查配置项。
- 本仓库基于 [MIT License](./LICENSE) 开源，欢迎借鉴与交流。
