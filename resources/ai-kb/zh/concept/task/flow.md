---
id: task.flow.concept
title: 任务工作流（自定义流程状态）
type: concept
feature: task
scope: end-user
locale: zh
aliases:
  - 任务工作流
  - 自定义状态
  - 流程
  - 待办进行中完成
  - 工作流视图
related_tools: [update_task, get_project]
related_pages: [task_detail, project_settings]
prerequisites:
  - 项目已启用工作流
negative:
  - 单个工作流最多 10 个状态，不能跨项目共享
  - 状态完成时间由结束类型自动同步，取消语义与成功完成不同
last_verified: v0.0.2
---

# 任务工作流（自定义流程状态）

## 定义

YeYing 工作流由 `ProjectFlow` 和 `ProjectFlowItem` 实现，按每个状态的 `turns` 限制任务可流转路径。看板列 `column_id` 用于分组，状态 `flow_item_id` 表示任务所处阶段，两者可通过状态的关联列配置同步。

## 状态与权限

- `start`、`progress`、`test`、`end` 描述状态类型。流转到结束状态会写入完成时间，重新打开会回到开始状态。
- `userids` 设置状态负责人及负责人流转模式。开启 `userlimit` 后，当前状态仅允许其负责人或项目负责人、项目管理员发起流转。
- `gate_role` 保存待方案评审、阻塞或取消语义。评审和阻塞使用 `progress` 类型，取消使用 `end` 类型。
- 直接完成、重新打开、状态移动及恢复日志共用后端流转校验。多个开始或结束状态时，调用方需要选定具体节点。

## 任务确认关卡

任务可按风险配置方案评审、部署确认和最终验收。待处理或取消状态不要求通过关卡，已配置方案关卡会阻止开始执行，所有已配置关卡都需在成功结束前通过。关卡证据、确认人和修订号记录在任务日志中。修改任务标题或正文、重新打开任务，会使受影响的已通过关卡重新待确认。

工作流节点重命名会同步更新任务的状态名称快照。已有项目保留原工作流，不会被新项目模板覆盖。更多节点配置见 [[project.flow.howto.edit]]。
