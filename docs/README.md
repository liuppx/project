# Project 文档

Project 负责项目、任务、文件协作、成员权限和交付审核。本目录面向产品维护者、开发者、审核者和运维人员，说明当前仓库的实现、协议、操作与后续方案。产品概览和本地快速开始见[项目首页](../README_CN.md)。

## 按任务阅读

| 读者任务 | 推荐顺序 |
| --- | --- |
| 第一次了解 Project | [核心概念](./architecture/核心概念.md) → [系统架构](./architecture/系统架构.md) → [业务能力](./business/README.md) |
| 使用 AI 协作并审核交付 | [仪表盘](./business/仪表盘.md) → [AI 协作交付](./business/AI协作交付.md) → [任务审核与跟进](./openapi/任务审核与跟进.md) → [自动化执行协议](./protocols/项目自动化执行协议-v1.md) → [交付证据协议](./protocols/项目交付证据协议-v1.md) |
| 接入 Agent 或业务 API | [身份与授权](./identity/README.md) → [API 入口和契约](./openapi/README.md) → [外部系统集成](./integrations/README.md) |
| 修改和验证代码 | [开发与验证](./development/README.md) → [自动化交付架构](./architecture/项目自动化交付.md) → [文档维护指南](./development/文档维护指南.md) |
| 部署、升级或排查存储 | [运维入口](./operations/README.md) → [部署与升级](./operations/deployment/README.md) → [存储迁移](./operations/storage/README.md) |
| 接入在线文档 | [Project 接入与回写验证](./integrations/ONLYOFFICE接入.md) · [Deployer 文档服务部署与升级](https://github.com/yeying-community/deployer/tree/main/middleware/onlyoffice) |
| 评审后续演进 | [提案及实施状态](./proposals/README.md)，结合对应当前正文核对差异 |

## 目录职责

| 目录 | 职责与入口 |
| --- | --- |
| [architecture/](./architecture/README.md) | 核心概念、当前系统边界、数据结构与自动化实现 |
| [business/](./business/README.md) | 项目协作、任务交付与文件等业务行为 |
| [identity/](./identity/README.md) | 登录、身份认证及访问授权的阅读入口 |
| [integrations/](./integrations/README.md) | Agent Runtime、AI 助手、GitHub、Tester、Deployer、ONLYOFFICE 和 PlantUML 的连接关系 |
| [openapi/](./openapi/README.md) | HTTP API 的查找方式、公共约定和已有契约入口，目前没有覆盖全部接口的 OpenAPI 文件 |
| [operations/](./operations/README.md) | 运行配置、部署、升级、恢复、存储迁移与工程脚本 |
| [protocols/](./protocols/README.md) | 访问令牌、运行时、存储、执行与证据的版本化协议 |
| [development/](./development/README.md) | 本项目专属的开发门禁、验证记录、文档维护及生成资料 |
| [proposals/](./proposals/README.md) | 本项目专属的已确认待实施方案和待评审演进设计 |
| [archive/](./archive/README.md) | 本项目专属的历史资料及其替代文档 |

只为已有内容建立目录。客户端指南和独立决策记录尚无单独正文，因此本次不建立相应目录。

## 权威来源

| 信息 | 权威来源 |
| --- | --- |
| 术语与对象边界 | [核心概念](./architecture/核心概念.md) |
| 系统职责与数据关系 | [系统架构](./architecture/系统架构.md)、[数据结构](./architecture/数据结构.md)及实际模型和 migration |
| 业务规则与用户流程 | [业务能力](./business/README.md)，产品内 AI 使用说明另按 [ai-kb 规则](../resources/ai-kb/README.md)维护 |
| 登录与权限 | [身份与授权](./identity/README.md)、[访问令牌协议](./protocols/访问令牌协议-v1.md)及服务端权限校验 |
| HTTP 路由与字段 | [API 入口](./openapi/README.md)、[生成式路由对照](../routes/api-map.md)、控制器注释和对应版本协议 |
| 跨组件语义 | [协议目录](./protocols/README.md)，集成文档链接协议并说明配置 |
| 配置、部署与恢复 | [.env.template](../.env.template)、[config/dootask.php](../config/dootask.php)与[运维手册](./operations/README.md) |
| 实施与验证状态 | 对应实现正文和[验证记录](./development/项目自动化验证记录.md) |
| 社区共同行为 | 社区书籍中的[文档规范](https://github.com/yeying-community/book/blob/main/yeying/specification/PROJECT_DOCS.md)和[任务管理规范](https://github.com/yeying-community/book/blob/main/yeying/specification/TASK_MANAGEMENT.md) |

协议中的预期行为须结合实现与验证状态阅读。若发现源码、契约与文档冲突，应记录差异并在同一变更中修正。

## 文档状态

- **当前实现**描述当前仓库已有代码及其边界。该状态本身不证明已经部署或完成真实环境验收。
- **已确认待实施**用于已获确认、仍有实施或验收事项的方案。已实现部分链接当前正文。
- **待评审**用于尚无批准依据的建议。
- **实验性**用于明确标注适用条件和限制的试验内容。
- **已废弃**标注替代来源，**历史文档**保存在 `archive/`，供追溯背景。

2026-12-23 最新只读核验显示，生产服务和 Web 静态版本均为 v0.0.49，对应 Project PR #75 合并提交 `4d45fb0`。服务运行中，新失败审计 migration 已执行，manifest 引用的 269 个 Web 静态资源均存在。最新数据库转储文件通过 gzip 完整性检查，尚未做恢复演练。AI Assistant 插件未安装，实际 storage 路径仍需单独评估。完整范围与限制见[生产升级后核验](./development/项目自动化验证记录.md#2026-12-23-project-v0049-生产升级后只读核验)，升级步骤见[自动化升级手册](./operations/deployment/项目自动化升级手册.md)。

## 维护方式

新增、移动或删除文档时，同步所属索引、根 README、代码及生成器中的路径，并检查相关跨仓库引用。一个主题保留一个权威正文，其他位置链接引用。详细的本项目落位、状态和验证方法见[文档维护指南](./development/文档维护指南.md)。文档发布到 Project 文件柜需按社区发布流程单独执行，本次仅整理 Git 编辑源。
