---
id: task.complete.howto
title: 标记任务完成 / 取消完成
type: howto
feature: task
scope: end-user
locale: zh
aliases:
  - 完成任务
  - 打勾任务
  - 任务标记完成
  - 取消完成
  - 重新打开任务
related_tools: [complete_task, update_task]
related_pages: [task_detail, project_detail]
prerequisites:
  - 任务可见
  - 是负责人或有 TASK_UPDATE 权限
negative:
  - 父任务完成不会自动完成所有子任务，需要手动或 [[task.subtask.howto.create]] 后逐个处理
  - 完成不等于归档，归档要走 [[task.archive.howto]]
  - 重复任务在完成的瞬间生成下一份，详见 [[task.recurring.howto]]
  - 配置了任务确认关卡时，成功结束需先通过对应关卡
  - 完成和重新打开均受工作流路径与当前状态负责人限制
last_verified: v0.0.2
---

# 标记任务完成 / 取消完成

## 完成入口

任务卡片、列表和详情页提供完成操作。完成时间 complete_at 非空表示任务已结束，归档和删除分别记录。父任务存在未完成子任务或没有任务负责人时会拒绝成功结束。已取消也有结束时间，但保留取消语义。

## Agent 协作项目

自动化任务只允许从待验收进入已完成。PR、CI、Tester 和部署证据按执行约定核验，必须匹配当前任务修订、仓库及提交 SHA。最终验收通常由指定审核人确认。低风险也保留已经存在的人工关卡，Agent 报告执行成功不能直接完成任务。

证据不完整、已过期或 GitHub 核验失败时，应检查任务详情「Agent 执行与交付证据」，处理后重新同步。人工验收也需要等待可信证据齐全。

## 重新打开

只有人可以重开自动化任务，状态回到待分拣，任务修订递增，旧交付证据和关卡失效。旧项目重开仍按原路径回到开始状态，仅重置部署与验收关卡并保留方案结论。

## 其他限制

完成仍受工作流路径与权限限制。有多个结束状态的旧项目须明确选择节点。循环任务会生成下一份任务。完成与归档分别操作，完成后修改内容须先重新打开。
