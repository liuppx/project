---
id: project.flow.howto.edit
title: 编辑工作流节点 / 流转规则 / 负责人
type: howto
feature: project
scope: end-user
locale: zh
aliases:
  - 改工作流节点
  - 改流转规则
  - 工作流负责人
  - 工作流绑定列
  - 编辑流程节点
related_tools: [update_project]
related_pages: [project_settings, project_flow]
prerequisites:
  - 是项目拥有者或管理员
  - 项目已启用工作流（[[project.flow.howto.create]]）
negative:
  - '`userlimit` 用于限制从当前节点转出的操作人'
  - 删除节点会清除任务的旧状态 ID
  - 关卡语义必须匹配节点状态类型
last_verified: v0.0.2
---

# 编辑工作流节点 / 流转规则 / 负责人


## 适用范围

手工编辑工作流仅适用于尚未启用 Agent 协作的旧项目。自动化项目使用八个稳定状态，旧流程写入接口会拒绝修改。请在「项目目标与配置版本」中描述目标并生成变更，重大变更由项目负责人审核。旧项目启用自动化时还需逐项确认旧状态映射，详见 [[project.automation.howto]]。

## 入口
- 桌面端：项目设置 → 「工作流」 → 节点列表
- 拥有者 / 管理员才可改

## 节点字段
| 字段 | 含义 |
|---|---|
| `name` | 节点名（≤20 字符） |
| `status` | start / progress / test / end |
| `color` | 节点色块（看板色条用） |
| `turns` | 可流转到的节点 id 数组 |
| `userids` | 节点负责人；是否限制转出取决于 `userlimit` |
| `usertype` | add 追加 / replace 替换 / merge 合并任务负责人 |
| `userlimit` | 限制从当前节点转出的人，仅该节点负责人、项目负责人或项目管理员可操作 |
| `columnid` | 可选绑定到具体列 |
| `sort` | 在列表中的展示顺序 |
| `gate_role` | 普通、待方案评审、阻塞或取消语义；评审和阻塞用 progress，取消用 end |

## 改节点
1. 在节点行点编辑
2. 改字段后「保存」
3. 服务端 update + WebSocket 推送

## 改 turns（流转规则）
- 多选「这个节点可以流转到哪些节点」
- 不在当前节点 `turns` 列表的目标状态禁止流转
- 想让任意流转 → 把所有节点都加入 turns

## userids + usertype 联动
- usertype=add：拖任务到此节点，userids 中的人自动加入任务协作者
- usertype=replace：拖任务到此节点，任务负责人改为 userids 中的人
- usertype=merge：合并任务负责人 + userids 去重
- userlimit=1：从此节点转出时要求当前操作人是节点负责人或项目负责人/管理员

## 绑定 columnid 的副作用
- 工作流视图流转到关联状态时，`column_id` 自动同步
- 不绑定时两个视图各自独立

## 不支持
- 不能批量编辑多个节点
- 不能给节点单独配「跳过完成时间字段」之类的副作用
- 删除节点时，服务端会清除任务引用的旧状态 ID
- 修改节点名会更新任务保存的状态名称快照
