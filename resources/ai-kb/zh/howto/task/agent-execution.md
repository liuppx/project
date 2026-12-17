---
id: task.agent-execution.howto
title: 查看 Agent 执行与交付证据
type: howto
feature: task
scope: end-user
locale: zh
aliases:
  - Agent 执行成功为什么任务没完成
  - 怎么暂停 Agent
  - 证据为什么过期
related_tools: []
related_pages: [task_detail]
prerequisites: []
negative:
  - 执行成功不能替代交付证据与人工验收
  - 尚未内置外部 Runtime 消费器
last_verified: v0.0.2
---

# 查看 Agent 执行与交付证据

## 查看执行

自动化任务详情提供执行请求、暂停恢复、目标提交、交付证据和审计事件。请求建立后由外部 Runtime 使用项目范围令牌领取，客户端、会话和模型标识来自执行身份，缺失时明确显示未采集。运行密钥只在领取时返回。过期、暂停、正文或执行约定变化会撤销运行；目标 SHA 调整可延续当前运行并更新其修订号，历史交付证据仍失效。

## 可信证据

GitHub 回调触发后台重新读取 PR 和 CI，Tester 与 Deployer 通过签名回调提供结果。证据绑定任务、仓库、当前修订和提交 SHA。Tester 通过结果必须覆盖约定套件版本及用例且没有失败或跳过，部署证据需要当前人工授权和健康观察。GitHub 核验失败期间旧结果不能满足交付要求，重新同步成功后才能继续验收。

## 接管与限制

人工暂停会撤销当前运行，恢复后需重新请求。连续失败或过期达到阈值后需人处理。运行报告 succeeded 仅表示一次执行结束，不能直接将任务标记完成。Project 目前提供执行协议和领取接口，尚未内置外部 Runtime 消费器，也不直接执行 shell 或生产部署。

重新打开历史任务需要实际人类确认，并采用当前项目仓库与默认验收要求。迁移前已结束的任务会补建自动化记录，任务独立验收标准和额外测试要求继续保留。
