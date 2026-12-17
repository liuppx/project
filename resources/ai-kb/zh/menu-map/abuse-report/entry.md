---
id: abuse-report.entry.menu-map
title: 举报管理入口在哪
type: menu-map
feature: abuse-report
scope: admin
locale: zh
aliases:
  - 举报管理在哪
  - 投诉管理入口
  - 怎么找到举报后台
  - 用户举报哪里看
  - complaint 入口
related_tools: []
related_pages: [application]
prerequisites:
  - 需要系统管理员权限（普通成员看不到）
negative:
  - 普通成员只看得到「举报」提交入口，看不到管理后台
  - 移动端同样在「应用 → 管理员」分组下
last_verified: v0.0.2
---

# 举报管理入口在哪

## 路径
- 桌面端：左侧栏「应用」→ 顶部分组「管理员」→「举报管理」卡片
- 移动端：底部 Tabbar「应用」→ 同样在「管理员」分组
- 快捷键：无

## 权限要求
卡片在 `pages/manage/application.vue` 中声明为 `{type: 'admin', value: 'complaint', show: this.userIsAdmin}`。
- 必须在当前会话切换到管理员模式
- 后端 `api/complaint/lists` 和 `api/complaint/action` 也会用 `User::auth('admin')` 二次校验
- 切换到用户模式后管理入口收起

## 找不到怎么办
- 查看头像菜单是否有「切换到管理员模式」
- 请系统管理员在「团队管理」授权，再从头像菜单切换到管理员模式
- 刷新页面后「举报管理」会出现在「管理员」分组

## 用户侧举报入口
普通成员举报路径不在「应用」菜单里，而是在群聊 / 个人对话内：
- 桌面端：对话窗口右上角「···」→「举报对话」
- 移动端：对话窗口右上角「···」→「举报对话」
- 走 `POST api/complaint/submit`，需要选举报类型、填原因、可传图

## 相关
- 处理流程：[[abuse-report.handle.howto]]
- 概念：[[abuse-report.concept]]
