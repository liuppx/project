---
id: project.flow.howto.create
title: 在项目设置中启用 / 创建工作流
type: howto
feature: project
scope: end-user
locale: zh
aliases:
  - 项目工作流
  - 启用工作流
  - 自定义任务流程
  - 给项目加流程
  - 配置流程节点
related_tools: [update_project]
related_pages: [project_settings, project_flow]
prerequisites:
  - 是项目拥有者或管理员
  - 项目不是个人项目（[[project.personal.concept]] 不支持工作流）
negative:
  - 单个工作流最多 10 个节点
  - 新默认工作流不会自动回填到已存在项目
  - 个人项目（personal=1）不支持工作流
last_verified: v0.0.2
---

# 在项目设置中启用 / 创建工作流

## 是什么
YeYing 工作流（ProjectFlow + ProjectFlowItem）控制任务状态和允许流转的路径。项目列负责看板分组，状态负责任务所处的交付阶段。完整项目模板为新项目提供默认工作流。任务详情见 [[task.flow.concept]]。

## 入口
- 桌面端：项目设置 → 「工作流」标签 → 「创建工作流」
- 创建项目时选择完整模板并开启工作流，会初始化六个默认节点（见 [[project.flow.concept.default]]）

## 创建步骤
1. 点「启用工作流」（如未启用）或「+ 新增节点」
2. 填节点：
   - 名称（≤20 字符）
   - 状态类型：`start` 起点 / `end` 终点 / 普通节点
   - 颜色（看板色条用）
   - 可流转到的节点（turns，多选）
   - 节点负责人（userids），按流转模式添加或更换任务负责人
   - 流转模式（usertype：add 追加 / replace 替换 / merge 合并负责人）
   - 限制负责人（userlimit），限制从当前状态转出的人
   - 关卡语义（普通、待方案评审、阻塞、取消）
   - 绑定列（columnid，可选）
3. 排序（拖动调整 sort）
4. 保存

## 启用后的行为
- 项目自动切到「工作流」视图
- 流转到成功结束节点会写入 `complete_at`；取消节点也会结束任务，但以取消语义单独统计
- 状态路径、当前状态负责人限制和已配置的任务确认关卡由后端校验

## 不支持
- 单流程不能超过 10 个节点（最多 10 节点）
- 工作流不能跨项目共享
- 已有项目不会自动套用新默认工作流，需在设置中维护
