# PJ-AUTO-009 暂停后已领取的运行不能继续回报

## 结果

2026-12-19 通过共享 Tester 的 Project Playwright 用例运行。最终 1 项通过、0 项失败、0 项跳过，单 worker、关闭重试。测试从隔离项目创建 Agent 运行并实际领取，通过登录后的任务详情暂停自动化。随后使用暂停前的 `run_secret` 回报状态，Project 拒绝请求。恢复后创建新的排队运行，旧运行继续保持取消状态。

## 测试环境

- Project 源码来自个人 `main`，提交 `020bbbb683ecc1b8b09356434170d8797e00e12f`。
- Node 源码为 `e6266a99e531ecb580f8f78550d3e1381658e9a1`，Warehouse 源码为 `d901b3b68baa67898e3c33801496f394953639f3`。
- Tester 使用当前共享 `main`，运行时 HEAD 为 `5ac98bd9de8fa879d3fca7968193ea4abfff3b4f`。PJ-AUTO-009 用例保留为本地未提交改动，并由 Agent 执行令牌读取暂停状态和取消运行。
- Project、Node、Warehouse 服务来自 Tester 管理的隔离源码 worktree。Project 绑定 `127.0.0.1:32222`，Node 使用本批次独立端口以避开本机已有服务。PHP CLI 使用带 Swoole 的 PHP 8.4。为在 macOS 启动 LaravelS，仅在临时 Project worktree 的 `scripts/starter.sh` 中增加基于 `ps` 的进程检测。
- 使用临时 MySQL 数据库和运行配置。停止后确认测试数据库不存在，Project、Node 与 Warehouse 测试端口均已关闭。

## 覆盖说明

用例确认了 Project 的服务端停止边界。人工暂停使任务修订号增加 1，已领取运行转为 `cancelled` 并撤销服务端运行密钥。Agent 执行令牌仍可读取执行详情，并能发现 `paused=true`、当前修订号及已取消运行。旧客户端的状态回报被拒绝，恢复后任务修订号再增加 1，旧运行仍保持取消，负责人可以请求一个 ID 不同的新排队运行。

本次 Project 服务使用个人 `origin/main` 的 `020bbbb` 提交，不包含 Project 主工作区未提交的修改。macOS 进程检测仅存在于本轮临时 Project worktree，主仓库启动脚本未改。未连接生产环境或数据，没有启动真实模型，也没有产生模型费用。Project 暂停不能强制结束本机已经启动的模型或 shell 进程。

## 截图

![暂停后已领取运行保持取消状态](./project-pj-auto-009.png)
