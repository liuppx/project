---
状态: 验证记录
负责人: 项目维护组
最后验证: 2026-12-27
适用版本: Project ONLYOFFICE 变更集 09a6f03
---

# ONLYOFFICE 与 Warehouse 本地联调记录

生产环境验证范围见[只读接入检查](./evidence.md#生产只读接入检查)。下方的编辑和写入结果来自本地隔离环境。

记录 Project ONLYOFFICE 变更集 `09a6f03`、ONLYOFFICE Document Server、Warehouse S3 和 Tester 的隔离本地结果。生产环境及其数据没有参与本轮验收。

## 验证边界

| 项目 | 验证值 |
| --- | --- |
| Project | PHP 8.4.15、MySQL 8.4.10、Redis 7.2.6，隔离测试数据库 |
| Warehouse | PostgreSQL 16 临时目录、短期账号和临时凭据。最终完整通过时使用的 S3 二进制为 `58c0d8ace55d` |
| Document Server | `10.0.0-169`，ARM64 |
| 版本兼容 | 使用 8.2.3-6 和 9.4.0-129 独立副本验证已保存文档的跨版本读取 |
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
| Project 质量门禁 | PHPStan 无错误，PHPUnit 362 项通过及 1,630 assertions，语言检查通过，ESLint 0 error 和 109 个警告 |
| Tester 质量门禁 | pyenv Python 3.12.13 源码管理测试 74 项通过，TypeScript、Office spec Prettier 和 ESLint 检查通过 |

- [Word 编辑后重开](./PJ-OFFICE-001.png)
- [Excel 编辑后重开](./PJ-OFFICE-002.png)
- [PowerPoint 编辑后重开](./PJ-OFFICE-003.png)
- [双人编辑后的 Word](./PJ-OFFICE-004.png)
- [完整门禁和演练矩阵](./evidence.md)

## 本机旧凭据

本机常驻 Warehouse S3 健康，但本机开发环境里 Project 原配置的 S3 凭据签名列举返回 `403 AccessDenied`。这项现象只涉及本机旧凭据，当前原因尚未通过主密钥、权限和凭据状态的逐项核对确定。隔离测试新签发凭据的完整 S3 流程通过，**这不表示本机原凭据已恢复**。未重置主密钥、删除对象或更改前缀。

## 相关交付

- [Project #77](https://github.com/yeying-community/project/pull/77) 和 [Project #78](https://github.com/yeying-community/project/pull/78) 已合并。生产 Project 服务已发布至 `0.0.52`（`0da9b58`）。
- [Deployer #216](https://github.com/yeying-community/deployer/pull/216) 和 [Tester #114](https://github.com/yeying-community/tester/pull/114) 已合并，分别提供独立 Compose 部署和隔离环境的四项在线文档用例。
- [Project 接入说明](../../../../docs/integrations/ONLYOFFICE接入.md)列出文件回写检查项。文档服务的运维记录见 [Deployer](https://github.com/yeying-community/deployer/tree/main/middleware/onlyoffice)。
