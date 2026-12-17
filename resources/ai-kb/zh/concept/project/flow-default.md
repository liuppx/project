---
id: project.flow.concept.default
title: Agent 协作项目的稳定工作流
type: concept
feature: project
scope: end-user
locale: zh
aliases:
  - 默认工作流
  - 默认交付流程
  - 待处理 进行中
  - 已完成 已取消
  - YeYing 默认流程
related_tools: [get_project]
related_pages: [project_settings, project_flow]
prerequisites: []
negative:
  - 已取消也是结束状态，但带取消语义，与成功交付分别统计
  - 自动化项目的稳定状态不允许通过旧流程接口修改
last_verified: v0.0.2
---

# Agent 协作项目的稳定工作流

## 定义

自动化项目使用八个稳定状态，机器标识固定，供 Agent、审核工作台和证据核验共用。看板分类与工作流状态分别维护，分类变化不会重定义交付阶段。

| 状态 | 机器标识 | 主要用途 |
| --- | --- | --- |
| 待分拣 | triage | 澄清目标与验收条件 |
| 可执行 | ready | 已具备执行条件 |
| 执行中 | running | Agent 或成员开展工作 |
| 待人工审核 | review | 等待判断与例外处理 |
| 阻塞 | blocked | 等待依赖或外部条件 |
| 待验收 | acceptance | 可信证据齐全后等待确认 |
| 已完成 | completed | 满足交付条件 |
| 已取消 | cancelled | 人工终止，不计成功交付 |

## 状态约束

已完成只从待验收进入，结束后只允许人重新打开到待分拣。进入执行前检查方案关卡，进入验收和成功结束前检查当前版本的交付证据。Agent 报告执行成功不会直接完成任务。

## 存量兼容

旧项目保留原有六节点或自定义流程，迁移需要负责人审核旧状态映射。自动化项目不支持直接手工修改流程节点，项目结构通过配置版本演进。
