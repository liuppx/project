---
状态: 当前有效
负责人: 项目维护组
最后验证: 2026-12-27
适用版本: main
---

# ONLYOFFICE 升级手册

本手册适用于 Project 文件柜和外部 ONLYOFFICE Docs 社区版。2026-12-27 生产入口已切换到 `10.0.0-169`，原 `9.4.0-129` 服务已停止。签名转换与三类文档的浏览器只读预览通过。生产环境的编辑回写尚待首笔真实保存复核。详见[生产切换记录](../../../tests/playwright-results/2026-12-27/onlyoffice/evidence.md#生产切换)和[本地编辑、协作与回退演练](../../../tests/playwright-results/2026-12-27/onlyoffice/README.md)。

## 版本与部署边界

本次选择官方 [DocumentServer 10.0.0](https://github.com/ONLYOFFICE/DocumentServer/releases/tag/v10.0.0) 的 Docker 标签 `onlyoffice/documentserver:10.0.0.1`，容器内软件包为 `10.0.0-169`。使用 [Deployer 的独立 Compose 目录](https://github.com/yeying-community/deployer/tree/main/middleware/onlyoffice) 固定多架构索引，制品摘要为 `sha256:ca17889f10b11141cc6441836aebdd2835cf3e1b49681b2fd6e155c94b7850b3`。镜像标签、包版本和项目版本各自独立。升级前复核目标平台、[官方升级说明](https://helpcenter.onlyoffice.com/docs/installation/docs-community-update-docker.aspx)以及应用实际使用的字体和插件。

| 链路 | Project 配置 | 验证重点 |
| --- | --- | --- |
| 启用外部服务 | `OFFICE_ENABLED=true` | 即使插件未安装也能启用。检查实际生效配置和浏览器网络请求。 |
| 浏览器进入编辑器 | `OFFICE_PUBLIC_API_URL` | 独立入口填写完整的 `https://docs.example.org/web-apps/apps/api/documents/api.js`。留空时通过 Project 同源 `/office/` 反代，保留 WebSocket、协议和外部路径前缀。 |
| 文档服务读取源文件并回调 | `OFFICE_INTERNAL_API_BASE` | 从文档服务容器可达，包含 `/api`。例如 `https://project.example.org/api`。保留读取、权限校验、回调参数和请求体。 |
| Project 获取编辑结果 | `OFFICE_INTERNAL_DOCUMENT_BASE` | 从 Project 服务进程可达，例如 `https://docs.example.org`。下载校验证书，不跟随重定向。直连服务根地址和带前缀的反代要分别核对，避免重复拼接 `/office`。 |
| 签名与校验 | `OFFICE_JWT_SECRET` | 与 Deployer 的 `ONLYOFFICE_JWT_SECRET` 按原文匹配。使用专用随机值，保留 `JWT_ENABLED=true`、`JWT_HEADER=Authorization` 和 `JWT_IN_BODY=true`。 |

本机 Project 直跑时，浏览器和后端可用 `http://127.0.0.1:18088` 作为文档服务根地址。Docker Desktop 内返回 Project 可用 `http://host.docker.internal:2222/api`，以实际端口为准。容器内的 `127.0.0.1` 只指向自身。跨主机采用受控 HTTPS 网关，限制来源并保留默认私网过滤。勿以开放所有网卡、关闭 TLS 或禁用 JWT 排障。

## Warehouse S3 与版本保存

浏览器和文档服务通过 Project 的文件接口读取文档。最后一位编辑者关闭后，ONLYOFFICE 回调 Project。Project 核对用户权限和最终保存签名，下载并校验 OOXML，随后通过既有的 `PersistentStorage` 将文件写入 Warehouse。文档服务、浏览器和网关均无需 Warehouse 密钥。

已使用 Warehouse 的部署保持原账号和目录。下例适用于授权根目录为 `/services/project` 的本机环境。使用原有的密钥管理方式向 Project 注入 `S3_ACCESS_KEY_ID` 和 `S3_SECRET_ACCESS_KEY`。跨主机使用 Project 可达且验证证书的 HTTPS S3 入口。若从本地文件迁移，先按 [S3 迁移手册](../storage/S3迁移手册.md)完成迁移和校验。

```dotenv
FILESYSTEM_DRIVER=local
FILE_STORAGE_DISK=s3
S3_ENDPOINT=http://127.0.0.1:6066
S3_REGION=us-east-1
S3_BUCKET=services
S3_PREFIX=project
S3_PATH_STYLE=true
S3_URL=
```

- 使用 [Warehouse S3](https://github.com/yeying-community/warehouse/blob/main/docs/protocols/S3协议.md) 的 Signature V4 和路径式访问。请求路径由 bucket 和 prefix 拼成，使用单独的读、新建、更新和删除授权。先用签名请求核对既有对象，再对测试对象执行写入、读取、列举、大小比对与清理。`/healthz` 返回成功只能确认服务在线。
- 遇到 `403 AccessDenied` 时，依次核对 S3 入口、用户、目录、权限、区域、凭据状态和服务器日志。若服务端记录旧凭据解密失败，由 Warehouse 维护者核对跨版本保留的主密钥。可由原账号为同一目录重新签发应用凭据，先核对旧文件可读，再更新 Project 配置、重载进程并验证新写入。不要随意重置共享主密钥或改用空目录。
- 新的版本记录只保存持久化路径。路径包含会话键和内容 SHA-256，重复回调不会增加相同版本。对象写入失败时应收到 `{"error":1}`。如果上传成功后数据库提交失败，先保全对象并核对历史引用，避免误删已经被其他回调使用的文件。

## 切换前的放行条件

1. 从 Project 的 `/api/system/setting` 取得 `office_public_api_url`，在浏览器确认实际加载的脚本、编辑器框架和 WebSocket 主机。比较脚本中的 `_dc` 构建号、网关命中的上游、容器端口和 `dpkg-query -W onlyoffice-documentserver`。脚本含启动时生成的缓存后缀，跨实例摘要可能不同。仅构建号相同也不能证明流量进入了指定容器。
2. 查清域名代理、隧道、缓存和所有接入系统，核对是否共用签名密钥。若实际入口提供 9.4 而目录中的容器提供 8.2，先找到 9.4 的维护者和可回退入口。可选择升级真实上游，或为 Project 单独提供 10.0 新入口。未经核对不得停掉共享服务。
3. 按[生产升级手册](./生产升级手册.md)确认 Project 已发布含回写修复和独立密钥支持的版本。本次 Office 改动没有新增数据库迁移，跨多个 Project 版本时仍要检查整个发布范围。部署后核对 `OnlyOffice` 处理模块、`office_jwt_secret` 配置和最终回调签名校验已存在，并在旧入口保持兼容时做一次真实编辑。若 `OFFICE_JWT_SECRET` 为空，旧接入仍用 `APP_KEY` 原文签发编辑器配置，回调沿用原有用户授权。该兼容模式不提供新增的最终保存签名校验。先在隔离 Project 配置专用 JWT 密钥，使用 AMD64 候选实例跑完真实编辑、回调及历史验收。生产切换期间要暂停新编辑会话，并等旧实例中的编辑者全部关闭且最终回写成功，再把生产 Project 的 `OFFICE_JWT_SECRET` 切换为已验收候选实例使用的 `ONLYOFFICE_JWT_SECRET`，同时切换文档服务上游。`APP_KEY` 保持不变。恢复时一并恢复原 Nginx 上游和 Project 的兼容配置，本次 9.4 回退配置使用原有的兼容模式。
4. 在另一目录按 Deployer 说明生成独立配置。新实例使用不同的 Compose 项目名、回环端口和新卷，例如 `onlyoffice-v10` 与 `127.0.0.1:18089`。单独生成 32 字节随机密钥并妥善保管，禁止使用公开模板示例或复制 Project 的应用密钥。不要因 Office 升级轮换 `APP_KEY`。更换疑似已公开的旧凭据应单独安排，旧值不能用于对外回退。
5. 使用隔离 Project、测试数据库和独立 Warehouse 前缀预演新入口。测量冷启动时间、内存峰值、磁盘余量，核对字体、中文排版、自定义证书和插件。9.4 和 10.0 的 PowerPoint 首次打开曾因 `ColorPaletteExt.js` 先于 `BaseView` 初始化而间歇失败。Deployer 已为核验过的两个版本明确声明依赖。用 `./status.sh` 检查安装包、编辑器构建号、原版备份、JS 和 gzip，再用全新浏览器上下文重复编辑和历史预览。详见[兼容修复与还原步骤](https://github.com/yeying-community/deployer/tree/main/middleware/onlyoffice#powerpoint-依赖兼容)。
6. 记录旧部署配置、证书和密钥的受控引用、镜像摘要、容器及挂载清单。准备可恢复的 Project 数据库和 Local 文件或 S3 对象版本，保持文件元数据和对象在同一恢复点。验证备份可读、目标磁盘足够，演练实际恢复。日志仅保留去掉查询参数的路径、状态、耗时和文件编号。

官方镜像可能在 `/healthcheck` 首次返回 `true` 后生成字体并重启文档进程。网关应在 `./start.sh` 与 `./status.sh` 全部成功后才引入流量。Docker 的健康状态不会自动拦截已发布的端口。使用 Nginx 同源入口时，确保 `location ^~ /office/` 优先于静态资源正则，Project 的脚本和样式返回正确的 MIME 类型。

### 独立域名的网关检查

- 在文档服务域名的反向代理中使用 HTTP/1.1，显式传递 `Upgrade` 和 `Connection`。连接头映射参考 [Deployer 的 Nginx 示例](https://github.com/yeying-community/deployer/tree/main/middleware/onlyoffice#project-接入)。独立域名传递实际主机名，同源部署才附加外部路径前缀。
- 先执行 `nginx -t`，再重载并打开一份空白模板。检查脚本构建号、浏览器的 `onDocumentReady`、文档连接的 HTTP 101 和接收帧。轮询也能打开页面，单看页面无法判断 WebSocket 是否工作。
- 文档缓存链接可能含签名。访问日志使用去除查询参数的 `$uri`，避免记录完整请求行、Referer、签名和请求体。转发给服务的请求仍须保留原始参数。

## 排空、备份和切换

1. 在维护窗口暂停所有接入方开启新编辑会话。可在网关临时限制新建编辑器所需的 `/api/file/office/token`，提前说明这也会影响新预览。保留现有 WebSocket、源文件读取、`/api/file/content/office` 回调和结果下载，暂不更改密钥和旧路由。
2. 等待最后一位编辑者退出。核对活动连接、文档服务的未完成保存和恢复文件、Project 历史版本及实际持久化内容。已修改文档应收到 `status=2`，成功后响应 `{"error":0}`。未修改的关闭无需新增历史。`status=6` 等中间通知不单独创建版本。发现未保存内容、错误通知或存储失败时暂停切换并保全现场。
3. 若负责旧实例，按实际镜像核对停机工具。8.2 和本次 9.4 使用 `documentserver-prepare4shutdown.sh`，10.0 使用 `documentserver-prepare4shutdown`。使用镜像支持的优雅停机流程，确认已经完成回写才停容器。共享上游由维护方协调。禁止强杀或执行删除卷的命令。
4. 旧容器停止后冷备所有挂载并核验校验和。实测 8.2 有 Data、日志、缓存和 PostgreSQL 14 四个命名卷，另有 RabbitMQ、Redis 和自定义字体三个匿名卷，其他部署按实际清单补齐。保留旧容器、原卷和镜像，隔离恢复时使用另一组卷、容器名和端口。10.0 社区版运行模式使用内存，新实例使用 Data、日志、缓存和自定义字体四个新卷。只迁移已核验的自定义资源，禁止直接挂载旧数据库、队列及活动缓存。
5. 配套切换浏览器入口、下载根地址、回调地址与专用签名密钥，重新加载所有 Project 长驻进程。新旧服务禁止同时写同一文档。独立入口可只切 Project 的指向，避免影响其他租户。同源反代按 Deployer 中的配置保留外部前缀、升级头及长连接。清理旧版脚本缓存，要求关闭旧标签页后重新进入。
6. 仅向验收账号开放新会话。检查下表后再逐步开放，保留原入口和恢复点。观察首批真实保存、失败回调、接口耗时、WebSocket 断连、容器重启和资源占用，出现下述中止条件立即暂停新会话。

日常部署入口若使用符号链接，切换后从该入口运行 `./status.sh`，核对 `docker compose ps -q onlyoffice` 与网关上游对应的容器 ID。旧 Compose 目录保留原项目名或显式指定旧项目名，检查 `docker compose ps -a` 仍能定位已停止的原容器。回退时重新核对目录、网关和签名配置三者，单独变更目录链接不会切换流量。

在实际目录和符号链接目录分别执行 `docker compose --dry-run up -d`。同一实例没有配置变更时，两处都应显示 `Running`。若仅链接目录提示 `Recreate`，先检查绑定挂载解析出的绝对路径，避免重建打断编辑。可在该实例私有的 `.env` 中将 `COMPOSE_FILE` 指向实际目录的 Compose 文件，再复核两处的模拟启动结果。复制配置用于其他实例时，必须重新核对该路径和项目名。

## 验收与回退

| 操作 | 放行依据 |
| --- | --- |
| 打开编辑器 | 目标构建号和实例一致，脚本及静态资源加载成功，WebSocket 返回 101，无凭据或下载错误。 |
| 编辑并关闭 | 用专用 DOCX、XLSX、PPTX 逐个输入不同标记。等最后一位编辑者关闭，历史各增加一版。独立下载核对实际文字和文件大小，再重开和预览历史。 |
| 复核已有文档 | 选取副本验证多版本、中文字体、多成员协作和只读权限。旧二进制格式、CSV、TSV、宏和大文件按项目实际使用情况单独验收。 |
| 失败处理 | 回调拒绝、错误保存、旧版本内容变化、构建号混用、持续超时、频繁断连或资源不足时停止放行，先保全数据。 |

**尚无新写入时**，恢复原网关、原入口地址与兼容的签名配置，重载 Project 并复查旧版编辑链路。优先保留已修复回写的 Project。曾使用公开密钥的实例需先在隔离环境换成安全配置并完成验证。

**已经有新写入时**，先排空新服务，保护新生成的历史、对象和可能滞留的恢复文件，校验新旧版本内容并另建恢复点。旧服务应读取已经提交的最新文档，验证能打开并继续保存后才恢复流量。禁止直接用升级前的数据库、对象或卷覆盖新写入。无法确认最新内容完整时保持暂停，按文档逐项恢复，必要时通知文件所有者确认。

回退也要经过同一套编辑、保存、下载和历史验证。确认全部系统稳定并满足既定备份保留政策后，再单独评审清理旧实例。业务行为见[Office 与图表预览编辑](../../business/files/Office与图表预览编辑.md)，本地自动化验证入口见 [Tester 服务依赖](https://github.com/yeying-community/tester/blob/main/docs/integrations/project-dependency-map.md#project-在线文档)。
