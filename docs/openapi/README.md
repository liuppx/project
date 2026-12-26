# HTTP API 入口与契约

本文帮助接口调用方定位路由、认证方式和字段定义。当前仓库尚无覆盖全部接口的 OpenAPI 契约文件，本目录先集中维护已有来源及其适用边界。

## 查找接口

1. 在[生成式 API 路由对照](../../routes/api-map.md)查找 URL、HTTP 方法与控制器方法。
2. 阅读对应控制器的参数处理、注释和授权校验，确认当前代码行为。
3. 涉及跨组件语义时，以[版本化协议](../protocols/README.md)为契约阅读入口。

普通业务 API 使用 `api/{controller}/{method}` 与 `api/{controller}/{method}/{action}` 映射。自动化项目同时存在[显式路由](../../routes/web.php)，分别进入 `ProjectAutomationController`、`TaskAutomationController` 和 `ProjectIntegrationController`。生成器已包含这些入口，调用方应按对照表使用对应方法。

## 认证和响应

- 网页调用使用 Project 登录 Token，机器访问使用[访问令牌协议](../protocols/访问令牌协议-v1.md)中的 AK/SK 签名。服务端继续校验用户、项目成员、scope、任务可见性和操作约束。`agent_execution` 是受限令牌范围，只允许任务上下文和执行记录读取、运行领取、状态回报与有限观察。
- Agent 领取和回报遵循[执行协议](../protocols/项目自动化执行协议-v1.md)，运行密钥还需要与当前任务、令牌、修订号和期限匹配。
- Tester、Deployer 与 GitHub Webhook 由[集成控制器](../../app/Http/Controllers/Api/ProjectIntegrationController.php)校验来源签名，业务规则见[证据协议](../protocols/项目交付证据协议-v1.md)。

业务 API 通过 `Base::retSuccess()` 和 `Base::retError()` 返回 `ret`、`msg`、`data`。正常成功的 `ret` 为 `1`，调用方还应处理接口给出的错误和认证状态，不能仅凭 HTTP 成功状态判定业务成功。不同入口的精确错误信息和响应字段以控制器及协议为准。

## 契约索引

| 主题 | 字段与语义来源 |
| --- | --- |
| 访问令牌管理、签名与审计 | [访问令牌协议 v1](../protocols/访问令牌协议-v1.md) |
| 项目配置审批和 Agent 执行 | [自动化执行协议 v1](../protocols/项目自动化执行协议-v1.md)、[项目控制器](../../app/Http/Controllers/Api/ProjectAutomationController.php)、[执行控制器](../../app/Http/Controllers/Api/TaskAutomationController.php) |
| 项目配置生成和安全失败关联 | [项目配置生成与失败诊断](./项目配置生成.md) |
| 工作台、审核摘要、跟进与关卡 | [任务审核与跟进](./任务审核与跟进.md) |
| 任务累计预算、领取能力、用量与停止回执 | [任务执行预算与观察](./任务执行预算与观察.md) |
| GitHub、Tester 与 Deployer 结果 | [交付证据协议 v1](../protocols/项目交付证据协议-v1.md) |
| 应用安装代理 | [运行时协议 v1](../protocols/智能体运行时协议-v1.md) |
| 持久文件与内容 | [持久化存储](../protocols/持久化存储协议-v1.md)、[文件内容存储](../protocols/文件内容存储协议-v1.md) |

## 维护

控制器 public 方法或路由变更后运行 `./cmd artisan doc:api-map`，生成文件由脚本维护。新增 OpenAPI 文件时应明确覆盖接口与兼容策略，并在此处登记。当前协议仍需结合源码查阅的字段未被标为完整 OpenAPI 覆盖。
