---
id: file.version.concept
title: 文件版本历史
type: concept
feature: file
scope: end-user
locale: zh
aliases:
  - 文件历史版本
  - 恢复旧版本
  - 文件回滚
  - 谁改过这个文件
  - 文档历史
related_tools: [get_file_detail]
related_pages: [file]
prerequisites: []
negative:
  - 版本历史仅对在线编辑类（document / word / excel / ppt / mind / drawio）有效
  - 普通上传文件覆盖后只会替换最新版，无完整历史
  - 没有版本数量上限，但定期清理由系统设置决定
  - 不支持「版本备注」字段（只看保存人 + 时间 + 大小）
last_verified: v0.0.2
---

# 文件版本历史

## 定义
对支持在线编辑的文件，每次保存都会在 `file_contents` 表插入新记录（FileContent），形成版本历史。文件本身（File 表）只指向最新版，但通过 `whereFid + orderByDesc('id')` 可查到所有历史版本。

## 关键属性
- **fid**：所属文件 ID
- **content**：JSON 元数据，包含真实存储路径 url、类型 type、扩展 ext
- **text**：提取出的纯文本（用于全文检索）
- **size**：本版本大小（字节）
- **userid**：本次保存人
- **created_at**：保存时间

## 哪些文件类型有版本
- document（在线文档）
- word / excel / ppt（通过 OnlyOffice 在线编辑）
- mind（思维导图）
- drawio（流程图）

## 哪些文件类型没有版本
- 上传二进制（pdf / archive / picture / media 等）覆盖上传只保留最新一版
- folder 本身无内容，无版本

## 查看与恢复
- 入口：文件预览页 / 编辑页 → 顶部菜单「历史记录」
- 列表显示每一版的保存人头像 + 时间 + 大小
- 选某一版可「预览」或「恢复」（恢复 = 把该历史版复制为新的最新版，保留中间版本）

## 与"文件协作锁"
多人同时编辑 Word、Excel 或 PowerPoint 时，由 ONLYOFFICE 同步会话。最后一位编辑者关闭后，Project 收到最终保存回调，校验文件格式并成功写入持久存储才新增一版。按钮保存或编辑器提示同步完成不会立即新增历史记录。

若关闭后仍看不到新版本，先确认其他编辑者也已关闭，再检查版本历史并下载核对。仍有问题时保留已有文件副本，请维护者排查文档服务回调、签名和存储。不要把临时下载链接或令牌发到公开讨论。
