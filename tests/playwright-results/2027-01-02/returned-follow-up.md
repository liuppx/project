# 退回跟进与方案重提

2027-01-02 在隔离环境用两个账号、三版方案核对跟进与审核的关系。两张截图取自 PJ-AUTO-029 的同一次执行。

## 第一版的旧表单不能覆盖新进展

确认人首次退回时写入超过 500 字的意见。任务负责人在工作台点「跟进退回意见」，展开全文并填写摘要。保存前另一个请求提交了第二版，旧表单被拒绝并保留输入。回读确认没有新增跟进。

## 第二版退回后安排跟进

确认人要求分别补充错误率阈值和旧客户端验收范围。任务负责人打开表单，核对来源版本、默认跟进人、两条原意见和恢复条件，修改下一步后保存。跟进指向第二版的方案编号和关卡修订，审核结论仍为退回。

![第二版的跟进表单带入原意见、处理人和复查条件](./pj-auto-029-assign.png)

## 第三版提交后复核原事项

重提时一项按意见修改，一项保留原方案并说明理由。工作台提示「需复核」。在 390 × 844 的视口中，跟进仍展示第二版的来源和原意见，没有横向溢出。任务版本未变，摘要返回 `proposal_changed=true` 和 `stale=false`。人工记录结果、结束跟进后，第三版仍待人工审核。

![窄屏跟进摘要保留原版出处并提示复核](./pj-auto-029-recheck.png)

## 环境与版本

| 项目 | 验收依据 |
| --- | --- |
| Project | [功能提交](https://github.com/yeying-community/project/commit/947e2bd670b9c78189bbdff589e4cc2a49b6748a) 与合并测试提交 `631e37c8ae735b8344c712fd887adcf2a7ed551a` 文件树一致 |
| Web | [GitHub Actions](https://github.com/yeying-community/project/actions/runs/53300462442) 制品 `18466997206`，SHA-256 为 `d1bd0aa3557489ecc47cf044d02e1813fbafcda4554b7cc4eec4d0db9a7274bc`。核对 137 条清单和 275 个引用文件 |
| Tester | [独立提交](https://github.com/yeying-community/tester/commit/33fee0e5931a6ee6018c63e1840e59469dafb96d) 的 PJ-AUTO-014 至 029，单进程、关闭重试。连续两轮各 16 项通过，每轮约 1.3 分钟 |
| 本地 Skill | [Marketplace #49](https://github.com/yeying-community/marketplace/pull/49) 的 `6e46f65` 另用真实签名命令验证过期拒绝、关联、重提回读、人工结束跟进和独立批准 |
| 隔离服务 | LaravelS、MySQL、Redis、Warehouse S3。只使用临时项目与账号，未访问生产数据或运行模型 |

专项初次运行时从项目确认人的个人工作台查找已经退回的任务，未找到对应行。按当前待办归属改为任务负责人登录后通过。没有改变成员权限或工作台可见范围。
