# PJ-302-006 工作台筛选请求进行中切换分类

## 结果

2026-12-20 使用共享 Tester 的 Project Playwright 用例完成验证。最终运行 1 项通过、0 项失败、0 项跳过，单 worker，关闭重试。用例让「需要我审核」请求延迟，再切换至「等待与异常」，确认列表按最新分类更新。

首次运行暴露出测试夹具状态不一致。初始事项使用 `waiting` 状态，但页面初始分类是「Agent 执行中」，因此产品按规则隐藏了该事项。将初始夹具调整为 `running` 后用例通过。这是测试夹具问题，不是产品失败。

## 测试环境

- Project 源码来自个人 `main`，commit 为 `876ec09672b986fb063723ceed61d89862326c1c`，关联 [Project PR #73](https://github.com/yeying-community/project/pull/73)。
- Tester 用例提交为 `80bb37fc31aa9db1524d2bb2d815f549faf31ba7`，关联 [Tester PR #106](https://github.com/yeying-community/tester/pull/106)。
- Node commit 为 `e6266a99e531ecb580f8f78550d3e1381658e9a1`，Warehouse commit 为 `d901b3b68baa67898e3c33801496f394953639f3`。
- Tester 使用本地源码模式，Project 仅监听 `127.0.0.1:12222`，注册账号和数据使用本批次独立 MySQL 数据库。
- 运行命令为 `npm run test:project -- --grep='PJ-302-006' --workers=1 --retries=0`。
- Tester runner 输出 Warehouse warmup 请求失败提示。PJ-302-006 没有访问 Warehouse，Project 登录与工作台流程通过。
- 未连接生产服务或数据，未运行真实模型，也未产生模型费用。

为适配 macOS，Tester 管理的临时 Project worktree 中短暂使用了 `ps` 进程检测代替 Linux `/proc` 检查。测试结束后临时启动脚本改动已还原，Project 主仓库没有启动脚本改动。Tester 停止服务后，临时 MySQL 数据库已确认删除，所有隔离端口已恢复可用。

最终用例通过，未保留最终态截图。
