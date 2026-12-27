# 可复核验收范围

以下本地演练使用独立数据库、Warehouse 临时账号、私有 Project S3 前缀和回环服务。[生产只读接入检查](#生产只读接入检查)另列实际执行范围。

## Project 与 ONLYOFFICE

| 批次 | 条件 | 结果 |
| --- | --- | --- |
| `10.0.0-169` 直连 | 最终 Warehouse 版本 `58c0d8a`，用例 `PJ-OFFICE-001` 至 `004` | 4/4 通过，4 个版本对象均与 Project 历史记录匹配 |
| `10.0.0-169` 同源代理 | Nginx /office/ 及 WebSocket | 4/4 通过，Office 端观察到 3,410 个 2xx/101 请求，未见 4xx/5xx |
| `9.4 → 10.0 → 9.4` | 固定隔离数据库、Warehouse 前缀、三种格式 | 9 个版本对象校验通过，三类历史均能在回退版本中预览 |
| `8.2 → 10.0 → 8.2` | 旧版隔离副本、三种格式 | 9 个版本对象校验通过，回退后可读历史并保存下一版 |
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

## 生产只读接入检查

2026-12-27，Project 服务版本 `0.0.52`，提交 [0da9b58](https://github.com/yeying-community/project/commit/0da9b58c901c96a84d9cf8c21f8ac7b7cb261a9d)。Project 首页及入口脚本可用。通过 Project 的签名模块和正式文档服务入口查询版本、转换 DOCX、XLSX 和 PPTX 空白模板并下载 PDF，均成功。

三个独立 Chromium 上下文按 `/api/system/setting` 返回的地址加载 `10.0.0-169` 编辑器。使用签名只读配置打开三类公开模板，均收到 `onDocumentReady` 和 WebSocket 数据帧，未观察到文档资源 HTTP 错误。

同日通过生产 Project 的存储适配器发起 Warehouse S3 签名列举，并读取一个已有对象。两项请求均成功，下载字节数与对象大小一致。检查范围限于读取，未写入生产对象。

本次未以成员身份在生产文件柜创建或修改文件。Tester 源码批次 `2026-12-27_19-50-23+0800` 跳过了 `PJ-OFFICE-001` 至 `004`。编辑、双人协作和历史版本的通过记录来自本地隔离环境。首笔真实生产保存仍需按[回写检查](../../../../docs/integrations/ONLYOFFICE接入.md#生产保存复核)复核。
