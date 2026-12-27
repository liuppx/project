---
id: file.preview.concept
title: 文件预览类型
type: concept
feature: file
scope: end-user
locale: zh
aliases:
  - 文件能不能预览
  - 在线看文件
  - 文档预览
  - 支持哪些文件预览
  - excel 能直接看吗
related_tools: [get_file_detail, fetch_file_content]
related_pages: [file]
prerequisites: []
negative:
  - Office 文件预览需要可用的 ONLYOFFICE 服务，可通过外部配置或 office 插件启用
  - OnlyOffice 文档服务不可达、JWT 密钥不一致或回调地址不可达时，Office 文件无法在线打开或保存
  - 其他格式（PDF / CAD / OFD 等）预览需要 fileview 插件
  - 对应服务未启用时可能提示「未安装」，有权限的用户仍可下载文件
  - 视频 / 音频不在文件预览里直接播放，会触发下载
last_verified: v0.0.2
---

# 文件预览类型

## 定义
文件预览指在浏览器内不下载即可查看的能力。YeYing 不同文件类型走不同预览管线，依赖不同插件。

## 浏览器直接预览（无需插件）
- **document**：内置在线文档（Markdown 渲染器），支持 Mermaid 代码块预览；配置内网 PlantUML Server 后支持 PlantUML 代码块预览
- **txt / code**：纯文本与代码高亮
- **picture**：jpg / png / webp / gif / bmp 直接渲染
- **mind**：思维导图（需 minder 插件，但产品默认随包提供）
- **drawio**：流程图（需 drawio 插件）

## Markdown 图表
- Mermaid：使用前端内置 Mermaid 渲染。
- PlantUML：浏览器端不内置完整 PlantUML 引擎；管理员配置 `PLANTUML_SERVER_URL` 为同源内网反代路径（如 `/plantuml`）后，`plantuml` / `puml` 代码块渲染为 SVG。未配置时按普通代码块显示，系统不会自动请求公网 PlantUML 服务。

## 需外部服务或插件预览
- **word / excel / ppt**：通过 ONLYOFFICE Docs 渲染，支持外部服务或 office 插件
- **csv / tsv / xls / xlsx / ods**：按电子表格处理。系统会优先把真实扩展名传给 OnlyOffice，避免 CSV 被当成 xlsx 打开
- **pdf / cad / ofd / tif** 等：由 fileview 插件提供
- **wps**：fileview 插件

## OnlyOffice 配置要求
- 外部服务可通过 `OFFICE_ENABLED=true` 显式启用。安装 `office` 插件也会自动启用。
- 浏览器加载 `OFFICE_PUBLIC_API_URL`。生产可通过 Project 同源 `/office/` 反代。文档服务须能访问 `OFFICE_INTERNAL_API_BASE` 的文件与回调 API，Project 须能下载 `OFFICE_INTERNAL_DOCUMENT_BASE` 中的最终文件。
- 外部服务使用专用 `OFFICE_JWT_SECRET`，并与 ONLYOFFICE 的 `ONLYOFFICE_JWT_SECRET` 完全一致。配置错误可导致编辑器打不开或回调不保存。请联系维护者核对配置，不要发送密钥或签名链接。

## 不支持预览的类型
- **archive**（zip / rar / 7z 等）：只能下载，无在线解压
- **media**（mp3 / mp4 / mov 等）：从文件入口直接下载，预览能力依赖浏览器原生
- **axure（rp）**：仅记录类型，需用 Axure 客户端查看

## 在线编辑 vs 仅预览
- 在线编辑支持 document、word/excel/ppt（ONLYOFFICE）、mind、drawio
- 仅预览：pdf、其他 fileview 支持的类型
- 编辑权限受 FileUser 权限位（读写 / 只读）控制
