---
id: role-permission.super-admin.concept
title: 首位管理员与首个注册成员
type: concept
feature: role-permission
scope: end-user
locale: zh
aliases:
  - 超管
  - 超级管理员
  - 谁是超管
  - 第一个用户
  - id 为 1 的用户
  - 主账号
  - owner 账号
related_tools: []
related_pages: []
prerequisites: []
negative:
  - 首个注册成员不会自动获得管理权限
  - 成员 ID 为 1 不授予管理员角色
last_verified: v0.0.2
---

# 首位管理员与首个注册成员

## 首次指定
部署人员核对已有正式成员后，使用服务端命令指定首位管理员。成员使用本人账号登录，从头像菜单进入管理员模式。多个成员可同时持有角色，原有项目和任务归属保持不变。

## 兼容性
旧部署可能对成员 ID 为 1 的账号配置了额外的修改限制。限制部分敏感操作不会为该成员赋予管理权限。已有管理员也需切换后才能管理其他成员。若需交接，先让接管人验证管理入口，再由另一位管理员撤销旧角色。详见 [[role-permission.transfer-owner.howto]]。
