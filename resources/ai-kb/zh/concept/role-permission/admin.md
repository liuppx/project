---
id: role-permission.admin.concept
title: 系统管理员角色与模式
type: concept
feature: role-permission
scope: end-user
locale: zh
aliases:
  - 系统管理员
  - admin
  - 管理员
  - 谁是管理员
  - 怎么算管理员
  - userIsAdmin
  - 切换到管理员模式
  - 切换到用户模式
related_tools: []
related_pages: []
prerequisites: []
negative:
  - 系统管理员不会自动成为项目或任务负责人
  - 普通用户模式不能操作团队管理
last_verified: v0.0.2
---

# 系统管理员角色与模式

## 角色与模式
同一个正式成员可以拥有系统管理员角色。登录后默认使用用户模式。打开头像菜单，选择「切换到管理员模式」，竖屏设备从「设置」列表切换。进入后才可使用团队管理、系统设置、访问令牌审计等入口。完成后选择「切换到用户模式」。

## 会话
切换保持本人 ID、登录凭据和业务归属不变。同一个登录会话的多个页面共享模式，另一台设备独立登录时从用户模式开始。撤销角色会关闭所有会话的管理权限。重新授权后仍需主动切换。

## 接口
个人资料中的 `can_switch_admin` 表示有切换资格，`admin_mode` 表示当前模式。团队成员列表展示的是角色。授权步骤见 [[role-permission.grant-admin.howto]]。
