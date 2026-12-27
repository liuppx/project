---
状态: 验证记录
负责人: 项目维护组
最后验证: 2026-12-27
适用版本: Project ONLYOFFICE 变更集 09a6f03
---

# ONLYOFFICE 与 Warehouse 本地联调记录

记录 Project ONLYOFFICE 变更集 `09a6f03`、ONLYOFFICE Document Server、Warehouse S3 和 Tester 的隔离本地结果。生产环境及其数据没有参与本轮验收。

## 验证边界

| 项目 | 验证值 |
| --- | --- |
| Project | PHP 8.4.15、MySQL 8.4.10、Redis 7.2.6，隔离测试数据库 |
| Warehouse | PostgreSQL 16 临时目录、短期账号和临时凭据。最终完整通过时使用的 S3 二进制为 `58c0d8ace55d` |
| Document Server | 官方 10.0.0.1 镜像摘要 `sha256:ca17889f10b11141cc6441836aebdd2835cf3e1b49681b2fd6e155c94b7850b3`，内含 `10.0.0-169`，ARM64 |
| 旧版演练 | 单独的 8.2.3-6 及 9.4.0-129 镜像副本，测试使用独立网络、卷、端口、数据库和 Warehouse 前缀 |
| 前端 | 复用已有 manifest 和静态构建，没有启动 Project 开发服务器或执行生产构建 |

测试通过 Warehouse 的现有管理 API 为每轮随机的 `services/project/e2e-*` 路径签发 S3 凭据。它只注入隔离 Project 服务进程。浏览器没有 Warehouse 密钥，Document Server 只请求 Project 的文件接口和回调。套件开始前通过 Project 自己的 S3 客户端执行 PUT、HEAD、GET、LIST 和 DELETE。关闭编辑器后，从 Project 独立下载并解析 Office OOXML，再逐项核对 Warehouse 对象、Project 历史版本、大小和 SHA-256。

## 验收结果

| 验收项 | 结果 |
| --- | --- |
| 10.0 直连编辑 | `PJ-OFFICE-001` 至 `004` 为 4/4 通过，Project Laravel 错误 0，Warehouse 对象和 FileContent 版本 4/4 匹配 |
| 10.0 同源 `/office/` | 4/4 通过。Office 端有 3,397 个 200 响应及 13 个 WebSocket 101，未发现 4xx 或 5xx。页面导航期间共观察到 35 次 Nginx 客户端取消请求 |
| 冷缓存 PowerPoint | 独立浏览器上下文进行 4 次编辑加载和 4 次历史预览，8/8 通过，没有 `ColorPaletteExt` 初始化错误 |
| 最新 Warehouse 版本 | 二进制 58c0d8a 通过直连、同源代理、Tester 源码运行器重放及两种旧版回退演练 |
| `8.2 → 10.0 → 8.2` | 三种文件在三个阶段均生成一版。9 个 Warehouse 对象与 Project 元数据一致，回到 8.2 副本后能够读取历史并保存 |
| `9.4 → 10.0 → 9.4` | Word、Excel、PowerPoint 各保存三版。9.4 副本能够下载最新版本和打开三类历史预览 |
| 双人编辑 | 第一位编辑者关闭后没有提前写历史。第二位完成并退出后仅追加一版，下载内容包含两位成员各自的编辑 |
| 存储拒绝 | Warehouse 只读凭据造成 PUT 返回 403。最终回调向 Office 返回 `error=1`，历史版本未变，临时下载文件已清理 |
| 重复回调 | 重投同一会话和内容没有重复创建 Project 历史记录 |
| PDF 转换 | 10.0 转换 DOCX 成功，约 71 KB 单页 PDF 含测试标记和中文 |
| Tester 源码模式 | 启动 8 个隔离服务，实际 S3 探针通过，浏览器用例 4/4 通过，随后回收临时账号、数据库、容器和状态 |
| Deployer 生命周期 | 在临时 10.0 实例中验证容器重启、健康、默认修复、关闭、重新开启和只读状态核验。Data 卷原版备份未变 |
| Project 质量门禁 | PHPStan 无错误，PHPUnit 362 项通过及 1,630 assertions，语言检查通过，ESLint 0 error 和 109 个警告 |
| Tester 质量门禁 | pyenv Python 3.12.13 源码管理测试 74 项通过，TypeScript、Office spec Prettier 和 ESLint 检查通过 |

修复脚本只接受审阅过的 9.4.0-129 和 10.0.0-169 文件摘要，并把原版 JS 与 gzip 备份保存在各自 Document Server Data 卷的私有目录。遇到未识别构建或文件时会停止启动。重启本机 10.0 前后私下保存的两份恢复文档 SHA-256 一致。本地原始 8.2 容器、原 Data 卷和原始备份均未改动。

- [Word 编辑后重开](./PJ-OFFICE-001.png)
- [Excel 编辑后重开](./PJ-OFFICE-002.png)
- [PowerPoint 编辑后重开](./PJ-OFFICE-003.png)
- [双人编辑后的 Word](./PJ-OFFICE-004.png)
- [完整门禁和演练矩阵](./evidence.md)

## 尚未解决的外部问题

本机常驻 Warehouse S3 健康，但本机开发环境里 Project 原配置的 S3 凭据签名列举返回 `403 AccessDenied`。这项现象只涉及本机旧凭据，当前原因尚未通过主密钥、权限和凭据状态的逐项核对确定。隔离测试新签发凭据的完整 S3 流程通过，**这不表示本机原凭据已恢复**。未重置主密钥、删除对象或更改前缀。

2026-12-27 另通过生产 Project 自己的存储适配器执行只读签名列举，并读取一个已有对象核对字节数与对象大小，均成功。该结果确认本次检查时生产 Project 的 S3 读访问可用，不代表生产写入或整个文档编辑链路已验收。本轮没有写入生产对象。

2026-12-27 17:19（+08:00）的生产只读核查闭合了现役链路。Project 启用外部 ONLYOFFICE，浏览器 API 和 Project 的最终文件下载入口使用同一文档服务主机，文档服务回调进入 Project API。该主机的 Nginx HTTPS 虚拟主机转发到 `127.0.0.1:18088`，容器本地 HTTPS 探针返回 200。该端口对应健康的 `onlyoffice-documentserver` 容器，Compose 工作目录为 `/opt/deploy/onlyoffice`，镜像为 `onlyoffice/documentserver:9.4.0`，包版本为 `9.4.0-129`，运行平台为 `linux/amd64`。镜像仓库摘要为 `sha256:e3da62a847b9a5d51a11f73cfea1d9c13c3be3809614490d4edddcf01dcf919b`。这确认了当前 Project 入口实际落到该主机上的 9.4 服务。

该容器挂载 `onlyoffice-data`、`onlyoffice-log`、`onlyoffice-cache` 和 `onlyoffice-db` 四个命名卷，以及一个自定义字体卷。另一个此前检查过的主机包含一个停机的 8.2 Compose 副本。应将这份副本与当前 Nginx 转发到本机 18088 端口的 9.4 部署分别核验，再按实际用途制定升级安排。

生产密钥配置只核验了匹配状态，没有读取或输出密钥和摘要。当前 Project 未配置专用 `OFFICE_JWT_SECRET`，旧代码直接使用 `APP_KEY`；9.4 Document Server 的 JWT 密钥与 Project 当前有效签名密钥匹配。新 10.0 候选应使用新生成的专用密钥，并在隔离 Project 中验证。进入生产切换时，需在停止新会话并排空现有会话后，将 Project 的专用密钥更新为候选服务已验证的密钥，并切换服务入口，保持 `APP_KEY` 不变。当前 9.4 和 Project 的兼容配置应留作回退路径。

另对 `/opt/deploy/project` 做了只读代码能力检查。生产当前发布包不含 `app/Module/OnlyOffice.php`，也没有 `office_jwt_secret` 配置或最终保存签名校验。这表示本地 PR #77 的 Project 代码尚未进入当前生产包。升级前必须先等待 [Project PR #77](https://github.com/yeying-community/project/pull/77) 合并，并按项目发布流程部署其 Project 变更。部署完成后复核上述三个能力，再进入 Office 候选验证和密钥切换。

只读资源快照显示宿主机总内存约 62 GiB、可用约 54 GiB，根文件系统可用约 346 GiB。9.4 容器当时使用约 786 MiB 内存，CPU 约 0.02%。这些是单次观测值，无法代表 10.0 冷启动峰值或长期容量。生产 AMD64 主机已确认，10.0 在本地完成的 ARM64 验收之后，还需在目标平台运行独立候选实例。可使用独立 Compose 项目、`127.0.0.1:18089` 和全新数据卷，再通过隔离 Project 与独立 Warehouse 前缀完成验收。此轮没有创建候选容器，也没有更改生产配置、服务或数据。

本机开发环境中旧 S3 凭据的既有问题与本轮生产 Office 升级分开记录，本轮未重置主密钥或修改存储数据。生产 S3 只读访问已通过检查。生产 Office 的下一步是为 AMD64 主机上的 10.0 并行候选实例制定执行与回退安排，按[生产升级手册](../../../../docs/operations/deployment/ONLYOFFICE升级手册.md)使用隔离 Project 和独立 Warehouse 前缀验证。任何生产候选部署和入口切换都应另行授权。

相关变更已在各自个人仓库的 `main` 分支提交，并创建了社区 PR。下表是 2026-12-27 17:11（+08:00）的只读状态快照，后续状态以 GitHub 页面为准。

| 仓库 | 社区 PR | 当时状态 | 相关实现提交 |
| --- | --- | --- | --- |
| Project | [#77](https://github.com/yeying-community/project/pull/77) | 开放，检查通过，无待处理反馈 | `09a6f0303cbed2f7f599a757b3b19ae2ed5af9c6` |
| Deployer | [#216](https://github.com/yeying-community/deployer/pull/216) | 开放，检查状态未知，无待处理反馈 | `1155e1c3767ad0e8dc7631a5740657d3ed2eda8e` |
| Tester | [#114](https://github.com/yeying-community/tester/pull/114) | 开放，检查状态未知，无待处理反馈 | `69c8732b463dc30b7d1fff1d3d04ade48f2e8f12` |

2026-12-27 17:46（+08:00）复核时，Deployer #216（17:19 合并）、Tester #114（17:31 合并）和 Project #77（17:41 合并）均已合并。生产 Project 代码检查仍未发现 #77 的 Office 能力，表示其发布部署尚未完成。本次后续记录更新已作为 [Project PR #78](https://github.com/yeying-community/project/pull/78) 提交，当时检查仍在运行。
