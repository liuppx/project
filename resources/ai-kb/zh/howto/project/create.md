---
id: project.create.howto
title: 创建项目
type: howto
feature: project
scope: end-user
locale: zh
aliases:
  - 怎么建项目
  - 新建项目
  - 开个项目
  - 创建团队项目
  - 新建工作空间
related_tools: [create_project]
related_pages: [project_list, dashboard]
prerequisites:
  - 站点设置 project_add_permission 命中你的角色（详见 [[project.permission-to-create.faq]]）
negative:
  - 个人项目（personal=1）每个用户只能有 1 个
  - 目标生成结果必须通过项目配置校验
  - 已有项目不会自动迁移到 Agent 协作
last_verified: v0.0.2
---

# 创建项目

## 入口与步骤

项目创建弹窗使用「项目目标」和可选的「GitHub 仓库」。目标应说明交付对象、范围和可观察的验收结果，仓库填写 owner/repository。点击生成并创建后，内置 AI 生成项目名称、描述、分类、里程碑和验收条件，服务端校验后一次性保存。模型调用或格式校验失败时会返回错误，不能视为已创建。生成失败 API 附带有限诊断摘要，可按审计 ID 关联本人失败记录。前置检查尚未发起模型请求时，请求编号可以为空，不能据此判断没有失败记录。

## 创建结果

创建者成为项目负责人。新项目启用 Agent 协作，保存第一版项目配置及生成来源，并建立八个稳定状态和项目群聊。项目配置版本会记录请求配置中的模型服务和模型标识，不代表上游服务确认的实际执行模型。分类用于看板分组，状态用于交付进度，详见 [[project.flow.concept.default]]。后续变更在「项目目标与配置版本」中生成和审核。

## 兼容与限制

旧项目、个人项目及旧建项 API 继续兼容，普通建项入口已不提供手选模板。现有项目不会自动迁移。创建仍受站点建项权限约束，成功后再邀请成员。AK/SK 令牌限定既有项目范围，当前自动建项由登录用户发起，不能用既有项目令牌获得跨项目建项权限。
