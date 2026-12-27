# 可复核验收范围

以下本地演练使用独立数据库、Warehouse 临时账号、私有 Project S3 前缀和回环服务。[生产切换](#生产切换)另列实际执行范围。

## Project 与 ONLYOFFICE

| 批次 | 条件 | 结果 |
| --- | --- | --- |
| `10.0.0-169` 直连 | 最终 Warehouse 版本 `58c0d8a`，用例 `PJ-OFFICE-001` 至 `004` | 4/4 通过，4 个版本对象均与 Project 历史记录匹配 |
| `10.0.0-169` 同源代理 | Nginx /office/ 及 WebSocket | 4/4 通过，Office 端观察到 3,410 个 2xx/101 请求，未见 4xx/5xx |
| `9.4 → 10.0 → 9.4` | 固定隔离数据库、Warehouse 前缀、三种格式 | 9 个版本对象校验通过，三类历史均能在回退版本中预览 |
| `8.2 → 10.0 → 8.2` | 旧镜像副本和新建的隔离卷，未使用原始 8.2 数据卷 | 9 个版本对象校验通过，回退后可读历史并保存下一版 |
| `10.0` 冷缓存 | 新上下文分别打开 DOCX、XLSX、PPTX 和历史预览 | 8/8 就绪，无 PowerPoint 模块顺序错误 |
| S3 写入拒绝 | 仓库拒绝该临时凭据的 PUT | 回调以 `error=1` 返回，未新增历史，临时文件清零 |
| 重复回调 | 同一文档会话再次投递相同最终内容 | 相同内容不重复新增 Project 版本 |

两轮最终回退演练都在最新本地 Warehouse 二进制 `58c0d8ace55d` 上完整运行。早期的 `c41ae8d` 只用于初始连通性诊断。

## 独立执行的检查

- `./cmd composer stan`：无新增静态分析错误。
- `npm run lint`：0 error，109 个已有 warning。
- `npm run check:lang`：通过。
- `./cmd artisan doc:api-map`：已重新生成 API 对照。
- Project PHPUnit：362 passed，1,630 assertions。
- Tester 源码模式 Python 3.12.13（pyenv）：74 passed。
- Tester TypeScript：通过。
- Office spec Prettier 和 ESLint：通过。

本地早期的启动和 PowerPoint 首次加载异常发生在修复前或测试网关缺少 MIME 类型时。表中记录的是修复后复测的结果。

## 生产切换

2026-12-27，北京时间。Project 服务版本 `0.0.52`，提交 [0da9b58](https://github.com/yeying-community/project/commit/0da9b58c901c96a84d9cf8c21f8ac7b7cb261a9d)。文档服务为 Linux AMD64，10.0 与 9.4 使用独立的 Compose 项目、回环端口和卷。

| 阶段 | 实际观测 |
| --- | --- |
| 切换前 | Project 已包含专用签名配置和最终回调校验，227 项迁移均已执行。9.4 无活动连接，最后一次 Excel 输出与 Warehouse 对象的 SHA-256 一致。 |
| 候选验证 | 10.0 健康检查、字体初始化、PowerPoint 兼容修复和原件备份检查通过。Project 进程以候选专用密钥签发验证请求，版本查询成功，三种公开空白模板均能转换并下载 PDF。 |
| 切换 | 临时暂停新签发编辑器令牌，保持下载与回调通路。网关启用 WebSocket 转发并切换上游，Project 加载 Office 专用密钥，原应用密钥保持不变。正式域名的版本查询及三种 PDF 转换通过后恢复入口。整个切换脚本用时约 20 秒。 |
| 旧版停机 | 21:49 原 9.4 容器优雅停止，退出码 0，旧端口关闭。保留原容器与全部五个卷。冷备归档与原卷比对、校验和验证及隔离目录解包比对通过，最后一次输出文件摘要一致。 |
| 停机后 | 常用部署目录指向 10.0。Project 首页及入口脚本可用，正式文档入口返回 `10.0.0-169`。独立 Chromium 上下文分别加载 DOCX、XLSX、PPTX 的只读配置，三次均触发 `onDocumentReady` 并收到 WebSocket 帧，未观察到文档资源 HTTP 错误。 |

### 验证范围

浏览器验证使用生产 Project 配置指向的文档服务、后端签名模块和公开空白模板。未以成员身份在生产文件柜创建或修改文档。19:50 的 Tester 源码批次（`2026-12-27_19-50-23+0800`）跳过了 `PJ-OFFICE-001` 至 `004`。这四项的编辑、历史和双人协作通过记录来自本地 ARM64 环境。

首笔生产编辑关闭后，按[验收与回退](../../../../docs/operations/deployment/ONLYOFFICE升级手册.md#验收与回退)复核最终回调、版本增量、Warehouse 对象和重开内容。若发现未保存的修改，暂停新会话并保全新版本，禁止直接覆盖数据。冷备验证覆盖文件恢复，未在生产重启旧服务进行回退演练。
