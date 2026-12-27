---
状态: 当前有效
负责人: 项目维护组
最后验证: 2026-12-27（仅 Office 链路）
适用版本: main
---

# Office 与图表预览编辑

## 目的和范围

Project 文件中心支持常见文件预览。Word、Excel 和 PowerPoint 文件通过 ONLYOFFICE Docs 预览或编辑。Markdown 中的 Mermaid 由前端渲染，PlantUML 代码块通过配置的 PlantUML Server 转换为 SVG。使用 Warehouse 时，Project 通过 S3 保存文件，用户继续通过 Project 的文件权限和历史版本访问文档。

## Office 文件

打开 `docx`、`xlsx` 或 `pptx` 文件时，Project 生成文档会话并加载 ONLYOFFICE API。收到最终保存回调后，Project 校验下载的文件并提交到持久化存储。同一会话重复提交相同内容只生成一版，内容变化会写到新对象。下载或存储失败时，Project 向文档服务报告失败并保留原有版本。

多人协作时，请等待最后一位编辑者关闭文档。Project 在收到最终保存回调（`status=2`）并成功写入存储后新增历史版本。编辑器同步完成或点击保存时发出的中间通知不会单独生成 Project 版本。需要确认文件已经保存时，核对最新历史记录、重新打开或下载文件检查实际内容。历史预览为只读。

浏览器支持独立的文档服务域名和同源 `/office/` 两种入口。文档服务还要能读取 Project 的文件和发送回调，Project 要能下载编辑结果。配置、专用签名密钥、就绪判断与故障恢复见 [ONLYOFFICE 升级手册](../../operations/deployment/ONLYOFFICE升级手册.md)。

## PlantUML 图表

Markdown 使用 `plantuml` 或 `puml` fenced 代码块，浏览器请求同源路径：

```text
/plantuml/svg/~h...
```

生产推荐配置 `PLANTUML_SERVER_URL=/plantuml`，Nginx 再将 `/plantuml/` 去前缀代理到 PlantUML Server 的 `/` 根路径。不能把 `http://127.0.0.1:18080` 配给浏览器使用，因为那会指向用户自己的电脑。

## 失败排查

- Office 报 `Cannot GET /office/cache/...` 时检查 OnlyOffice 回调下载地址、Project 的 `OFFICE_INTERNAL_DOCUMENT_BASE` 和 Nginx `/office/` 反代。
- PlantUML 图返回 404 时检查 `PLANTUML_SERVER_URL` 是否为 `/plantuml`，以及 `proxy_pass` 是否以 `/` 结尾。
- 文件上传成功但重新打开失败时确认 `FILE_STORAGE_DISK`、S3 bucket/prefix 和持久化对象是否存在。`storage/app/tmp` 只用于临时处理，不能作为最终文件源。

