# 专家库管理系统（Expert System）规划与契约文档

本目录存放 **专家库管理系统（C 端门户 + B 端后台）** 的 AI 规范驱动研发（Spec-Driven Development）全套规划文档。Phase 0 ~ Phase 6 共 24 项研发任务已全部完成验收。

## 目录导航

| 路径 | 说明 |
| :--- | :--- |
| [rules.md](./rules.md) | 研发全局铁律、工作区隔离规范与核心业务红线（双版本存储、AES/HMAC 加密、随机抽取防篡改、全量审计） |
| [PROGRESS.md](./PROGRESS.md) | Phase 0 ~ Phase 6 分阶段任务清单（Backlog）与跨会话交接摘要（Session Handover） |
| [specs/01-database.sql](./specs/01-database.sql) | 完整 MySQL DDL 建表脚本（13 张核心表）与基础字典 Seed SQL |
| [specs/02-openapi.yaml](./specs/02-openapi.yaml) | 前后端统一 OpenAPI 接口契约规范 |
| [specs/03-state-machine.md](./specs/03-state-machine.md) | 专家状态、双版本审核与抽取任务核心状态机定义 |
| [plans/](./plans/) | `T1.1` ~ `T6.5` 共 20 份任务级设计方案、改动清单与验收标准 |
| [scripts/](./scripts/) | 将 `specs/02-openapi.yaml` 自动同步至 ShowDoc 的 PHP 工具脚本（配置模板见 [.env.showdoc.example](./scripts/.env.showdoc.example)） |

## 使用说明

- 文档中的 `<PROJECT_ROOT>`、`<SPECS_ROOT>` 为工作区路径占位符，实际驱动 AI 编码时请替换为你的本地代码仓库与规划目录路径。
- 如需运行 ShowDoc 文档同步脚本，请先复制 `scripts/.env.showdoc.example` 为 `scripts/.env.showdoc` 并填入真实 API Key / Token。
