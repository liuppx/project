---
id: task.flow.concept
title: 任务工作流与自动化状态推进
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

# 任务工作流与自动化状态推进

## 定义

任务工作流通过 flow_item_id 记录阶段，column_id 负责看板分类。启用 Agent 协作的项目统一采用待分拣、可执行、执行中、待人工审核、阻塞、待验收、已完成和已取消，机器标识及主要约束见 [[project.flow.concept.default]]。旧项目继续遵循原有状态和 turns 路径。

## 自动化任务

新任务默认中风险，继承项目验收条件，自动建立最终验收关卡。关联 GitHub 仓库时要求 PR 合并和 CI 成功证据。高风险任务增加方案评审，需要部署时增加人工部署确认。执行约定可以要求共享 Tester 的固定套件、版本与用例集合。

Agent 只可按允许路径和当前任务修订推进状态，执行报告成功不会绕过证据或人工关卡。取消及重开任务需要人工。进入待验收前须具备当前修订和提交 SHA 的可信证据，成功结束还需通过所有关卡、有负责人且子任务全部完成。

## 变更与旧项目

自动化任务内容、约定、提交或项目配置变化会使旧证据失效并重置关卡，重开任务也会增加任务修订。旧项目仍支持负责人维护节点、限制状态转出和关联看板列，规则见 [[project.flow.howto.edit]]。
