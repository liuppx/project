---
id: common-faq.permission-admin-area.faq
title: 进不了管理员区
type: faq
feature: common-faq
scope: end-user
locale: zh
aliases:
  - 进不了管理员
  - 看不到系统设置
  - 没有管理后台
  - 我是管理员怎么进不去
  - 没有左上角设置入口
  - admin 入口不见
related_tools: []
related_pages: [user_dropdown]
prerequisites: []
negative:
  - 项目负责人和部门负责人不会自动获得系统管理权限
  - 修改页面地址不能改变服务器权限
last_verified: v0.0.2
---

# 进不了管理员区

## 没有系统设置或团队管理
每次登录默认是用户模式。打开头像菜单，选择「切换到管理员模式」，确认昵称下出现「管理员模式」。竖屏设备可从「设置」列表切换。若只有「切换到用户模式」，说明当前已在管理模式。

## 没有切换入口
1. 刷新页面并确认已使用支持切换的客户端。
2. 请现任管理员核对当前成员是否已获授权，是否为在职正式成员。
3. 如果所有管理人员都无法接管，请维护者在服务器核对成员 ID，按 [[role-permission.grant-admin.howto]] 指定已有成员。无需创建另一套账号。

另一台设备登录时需要单独切换。撤权后即使页面还开着，管理请求也会被拒绝。
