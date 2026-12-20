# PJ-302-007 工作台标明待审核关卡类型

## 结果

2026-12-20 使用共享 Tester 的 Project Playwright 用例完成验证。最终运行 1 项通过、0 项失败、0 项跳过，单 worker，关闭重试。用例确认待审核任务分别标出「方案评审」「部署确认」和「最终验收」。

## 测试环境

- Project 源码来自个人 `main`，commit 为 `3df018937082611b189ff06adc44daede6be88a4`，关联 [Project PR #73](https://github.com/yeying-community/project/pull/73)。
- Tester 测试代码基于 `80bb37fc31aa9db1524d2bb2d815f549faf31ba7`，测试时叠加 PJ-302-007 本地用例。变更已进入 [Tester PR #107](https://github.com/yeying-community/tester/pull/107)，GitHub API 生成的 PR 提交为 `2af49c685d90b87f2749afb858e39e5ad05a962e`。
- Node commit 为 `e6266a99e531ecb580f8f78550d3e1381658e9a1`，Warehouse commit 为 `d901b3b68baa67898e3c33801496f394953639f3`。
- Tester 使用本地源码模式，Project 仅监听 `127.0.0.1:12222`，注册账号和数据使用本批次独立 MySQL 数据库。
- 运行命令为 `./node_modules/.bin/playwright test --config=products/project/playwright.config.ts --workers=1 --grep='PJ-302-007'`。
- 未连接生产服务或数据，未运行真实模型，也未产生模型费用。

本机使用 PHP 8.4 和已安装的 Swoole 扩展。为适配 macOS，Tester 管理的临时 Project worktree 中对 `scripts/starter.sh` 的 Linux `/proc` 进程检测加了 macOS `ps` 回退，改动只存在于临时 worktree。服务停止后，运行状态文件已移除，Project、Node、Warehouse 隔离端口均已关闭，临时 MySQL 数据库没有保留。

最终用例通过，未保留最终态截图。
