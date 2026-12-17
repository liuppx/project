---
id: menu-navigation.license.menu-map
title: License Key 入口在哪
type: menu-map
feature: menu-navigation
scope: admin
locale: zh
aliases:
  - License 在哪
  - 授权码在哪填
  - License Key 入口
  - 怎么激活
  - 企业版授权
related_tools: []
related_pages: []
prerequisites:
  - 已切换到管理员模式
negative:
  - 普通成员看不到「License Key」选项
  - License 失效会触发部分企业功能降级，但不会立即停机
last_verified: v0.0.2
---

# License Key 入口在哪

## 路径
- 桌面端：头像菜单 →「切换到管理员模式」→「License Key」
- 桌面端：「系统设置」→ 左侧子菜单「License」
- 桌面端 URL：`/manage/setting/license`（视版本）
- 移动端：建议在桌面端 / 浏览器操作

## 能做什么
- 查看当前授权状态（终端数 / 到期时间 / 类型）
- 录入新的 License Key
- 联系官方续期

## 权限要求
- `admin` 可见
- 切换到用户模式后，服务端也会拒绝读写授权配置

## 相关
- License 概念与续期：[[license.howto]]
- 系统设置入口：[[menu-navigation.system-setting.menu-map]]
