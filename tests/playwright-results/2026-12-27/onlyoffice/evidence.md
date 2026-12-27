# 可复核验收范围

以下运行均使用独立数据库、Warehouse 临时账号、私有 Project S3 前缀和回环服务。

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

## 保留边界

- 几轮启动失败及唯一一次冷 PowerPoint 失败发生在修复前或测试网关缺少 MIME 类型时，正式结果由修复后的可复核批次取代。完整线上脚本的构建号仍要现场核对。
- 生产入口只读核对已确认实际服务为 AMD64 上运行的 `9.4.0-129`。生产端仍未执行 10.0 编辑验收、写入测试或切换。本地 Office 验收运行于 ARM64，目标平台的并行候选测试仍待完成。
- 生产 Project 的只读 Warehouse S3 签名列举和已有对象读取通过，未做生产写入。当前 9.4 服务的 Compose 目录、回环端口、镜像版本与卷已记录。生产当前旧代码使用 APP_KEY 签发编辑器配置，9.4 JWT 匹配该有效密钥。当前生产包不含本地 PR #77 的 Office 模块、专用密钥配置或最终回调签名校验，须先等待该 PR 合并并发布 Project。新候选实例尚未创建，必须使用独立项目名、专用 JWT 密钥和全新卷。本机开发环境的旧 S3 凭据问题与生产访问结果分别记录。参见[本地联调结论](./README.md)和[ONLYOFFICE 生产升级手册](../../../../docs/operations/deployment/ONLYOFFICE升级手册.md)。
