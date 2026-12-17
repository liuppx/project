---
id: role-permission.grant-admin.howto
title: 授予或取消系统管理员角色
type: howto
feature: role-permission
scope: admin
locale: zh
aliases:
  - 设为管理员
  - 给管理员权限
  - 添加管理员
  - 指定首位管理员
  - ensure-admin
  - repassword
  - 重置管理员密码
  - setadmin
  - clearadmin
  - 取消管理员
  - 怎么让别人当管理员
related_tools: []
related_pages: []
prerequisites:
  - 成员已注册，维护者已核对其身份
negative:
  - 不能自行撤权
  - 机器人、临时成员和已离职成员不能获授角色
last_verified: v0.0.2
---

# 授予或取消系统管理员角色

## 指定首位管理员
安装和升级不会自动创建管理员。维护者在服务目录运行 `./cmd ensure-admin` 查看管理员成员 ID。核对已有正式成员后，运行 `./cmd ensure-admin --userid=123`，将示例 ID 换成实际 ID。也可单独指定 `--email=member@example.org`。命令不会改密、解禁或新建用户。

## 团队管理
1. 已有管理员使用本人账号登录，选择头像菜单的「切换到管理员模式」。
2. 打开「团队管理」，核对其他成员的 ID，选择「设为管理员」或「取消管理员」。
3. 新获授权的成员刷新后可切换。撤销时所有登录会话立即失去管理权限。

## 交接
接替人确认能管理成员后，再取消旧角色。离职、设为临时成员或注销前须先撤销管理角色。详见 [[role-permission.transfer-owner.howto]]。
