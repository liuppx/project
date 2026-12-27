# Agent 成功回报后的交付核对

2026-12-27 在隔离 LaravelS、MySQL 8.4、Redis 7.2.6 上执行共享 Tester 的 Playwright API 用例。Project 基线为 `674e38b`，Tester 基线为 `8540607`，均叠加本次变更。定时核验关闭，使用临时项目、成员、受限执行令牌和测试提交编号。用例未访问真实 GitHub、模型服务或生产系统。没有启动浏览器或生成截图。

| 批次 | 预期与结果 |
| --- | --- |
| PJ-AUTO-006 对照 | 旧版报告成功后，默认工作台实际选择 `all`，未进入预期的 `waiting`。相同断言在修复后通过 |
| PJ-AUTO-001、002、003、005、006、007 | 6 项通过。覆盖创建、角色、运行、证据、配置待审、交付提示和分页 |
| PJ-AUTO-011、012、013 | 3 项通过。覆盖预算、停止反馈和到期处理 |
| PJ-AUTO-014、015 | 2 项通过。覆盖权限收回和并发跟进 |

最终批次共 11 项通过，0 跳过、0 重试，耗时 12.2 秒。PJ-AUTO-006 核对受限身份无法关联、显式空值与上一轮编号被拒绝。当前报告关联后重新读取任务，修订递增，旧报告退出当前摘要，验收关卡未批准。工作台表单的桌面及窄屏行为仍待同版 Web 验证。

在 [Tester](https://github.com/yeying-community/tester/tree/main/products/project) 仓库根目录，使用指向一次性实例的私有环境文件复现。先确认没有同名环境变量覆盖 `PROJECT_BASE_URL`。

```sh
TESTER_ENV_FILE="${TESTER_ENV_FILE:?}" npx playwright test \
  --config=products/project/playwright.config.ts --workers=1 --retries=0 \
  --grep 'PJ-AUTO-(001|002|003|005|006|007|011|012|013|014|015) '
```
