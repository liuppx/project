---
状态: 当前有效
负责人: 项目维护组
最后验证: 2026-12-27
适用版本: main
---

# Project 接入 ONLYOFFICE

本页说明 Project 如何连接已经可用的文档服务，并把编辑结果保存到文件柜。Document Server 的部署、网关、升级和回退统一维护在 [Deployer 的 middleware/onlyoffice](https://github.com/yeying-community/deployer/tree/main/middleware/onlyoffice)。用户操作见 [Office 与图表预览编辑](../business/files/Office与图表预览编辑.md)。

## Project 配置

配置项以[环境模板](../../.env.template)和 [Project 配置](../../config/dootask.php)为准。以下地址仅用于说明请求方向。

| 配置项 | 使用方和检查方法 |
| --- | --- |
| `OFFICE_ENABLED` | 外部服务可设为 `true`。未安装插件且该项留空时，Project 根据公开脚本地址是否非空判断可用性。使用同源入口时应显式启用。 |
| `OFFICE_PUBLIC_API_URL` | 浏览器加载的完整脚本地址，例如 `https://docs.example.org/web-apps/apps/api/documents/api.js`。留空时浏览器从 Project 同源的 `/office/` 路径加载。 |
| `OFFICE_INTERNAL_API_BASE` | 文档服务读取源文件和回调 Project 的 API 根地址，例如 `https://project.example.org/api`。从文档服务一侧确认可达。 |
| `OFFICE_INTERNAL_DOCUMENT_BASE` | Project 下载编辑结果使用的根地址，例如 `https://docs.example.org`。核对结果路径只有一份必要的前缀。下载时校验证书，不跟随重定向。 |
| `OFFICE_JWT_SECRET` | Project 签发编辑器配置、校验最终回调的专用密钥。与文档服务的 `ONLYOFFICE_JWT_SECRET` 原文一致。通过受控方式提供，不向浏览器发送密钥。 |

应用配置变更后需要重新加载 Project 长驻进程。核对 `/api/system/setting` 下发的 `office_public_api_url` 与[浏览器组件](../../resources/assets/js/components/OnlyOffice.vue)加载的实际脚本。浏览器能打开脚本，只能证明第一段连接可用。

旧安装将专用密钥留空时，Project 沿用 `APP_KEY` 原文签发编辑器配置。此时仍检查回调用户和文件权限，但缺少专用密钥模式的最终保存签名校验。新接入使用专用密钥，保持应用密钥不变。排查时不要粘贴含凭据的地址、签名或完整配置。

## 验证文件回写

1. 在隔离环境中用有编辑权限的账号分别打开 DOCX、XLSX 和 PPTX，输入不同标记。双人协作时，第一位编辑者退出后不应提前增加历史记录。
2. 最后一位编辑者关闭后，核对 `/api/file/content/office` 收到 `status=2` 并返回 `{"error":0}`。中间通知或未修改关闭无需新增版本。专用密钥模式下，Project 核对签名中的状态、会话键和下载地址，并检查文件 ID。
3. 通过文件柜历史确认各新增一版，独立下载验证内容与大小，再重新打开并预览历史。同一会话重复提交相同内容不应重复新增记录。修改后的内容应使用新的持久化对象。
4. 使用 Warehouse S3 时，只有 Project 持有路径凭据。核对 `FILE_STORAGE_DISK=s3`、存储目录权限和实际对象。迁移和校验方法见 [S3 迁移手册](../operations/storage/S3迁移手册.md)。下载、格式校验或存储失败应返回 `{"error":1}` 并保留原有历史。数据库提交失败时先核对对象引用，避免误删其他回调已使用的对象。

## 生产保存复核

首笔保存可随正常业务只读复核。等最后一位编辑者退出后，按文件 ID 和时间核对新增历史、文件大小和对应的持久化对象。使用 Warehouse 时，检查对象大小是否与该版本一致，再由有权限的成员重开确认修改。仅凭回调的 HTTP 200 无法判断保存结果。发现异常时保留原有版本，记录脱敏的错误信息，避免手工重放带签名的请求。

Warehouse 返回 `403 AccessDenied` 时，核对 Project 连接的 S3 入口、区域、路径式访问设置、存储桶和前缀。确认凭据仍有效且对该目录有相应的读写权限。用原账号重新签发凭据时，先确认旧文件可读。不要重置共享主密钥或改用空目录。

请求和签名逻辑见[文件控制器](../../app/Http/Controllers/Api/FileController.php)和[保存模块](../../app/Module/OnlyOffice.php)。端到端验证使用 [Tester 在线文档专项](https://github.com/yeying-community/tester/blob/main/docs/integrations/project-dependency-map.md#project-在线文档)。[联调记录](../../tests/playwright-results/2026-12-27/onlyoffice/README.md)分别列出本地写入与生产只读验证结果。
