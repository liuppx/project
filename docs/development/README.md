# 开发与验证

本目录记录 Project 的开发约束、质量门禁、生成参考与本轮验证状态。产品快速开始见[根 README](../../README_CN.md)，工程约束见[CLAUDE.md](../../CLAUDE.md)。

## 常用任务

- 查事件收发时阅读[生成参考](./generated/README.md)。
- 新增或移动文档时阅读[文档维护指南](./文档维护指南.md)。
- 评估本轮自动化能力时阅读[验证记录](./项目自动化验证记录.md)和[当前实现](../architecture/项目自动化交付.md)。

## 代码门禁

PHP、Composer 和 Artisan 通过项目根目录的 `./cmd` 执行。

```sh
./cmd composer stan
npm run lint
npm run check:lang
npm run check:docs
```

控制器 public 方法或路由改变后运行 `./cmd artisan doc:api-map`。前端事件或生成路径变化后运行 `npm run events:map`。两份输出均由生成器维护。

文档检查器的回归命令为 `node --test tests/scripts/check-docs.test.mjs`，覆盖中文与重复标题、图片、HTML 链接、目录入口、失效目标和孤立文档。

后端全量测试依赖单独初始化的隔离数据库，避免使用开发或生产业务库。确认测试环境配置后执行以下命令，其中库名为占位符。

```sh
DB_DATABASE=<isolated_test_database> APP_ENV=testing ./cmd php vendor/bin/phpunit --display-skipped
```

Laravel 的单元和功能回归保存在产品仓库 `tests/`。社区端到端用例集中在同级 [Tester 仓库](https://github.com/yeying-community/tester)，Project 用例目录为 `products/project/tests/`，案例目录为 `docs/test-cases/project.md`。Tester 位置可由使用它的 skill 配置，默认与 Project 位于同一父目录。

在 Tester 仓库确认测试环境已运行、地址与账号策略正确后，再执行对应用例。本次记录采用如下命令。

```sh
TEST_ENV=local npx playwright test products/project/tests/project-automation.spec.ts --project=project --workers=1
```

## 验证边界

静态检查、后端回归、浏览器端到端、真实模型生成、外部集成和生产验收分别记录结果。连接失败归类为环境阻塞，不能算作产品通过。AI 编辑前端代码时按仓库约束进行静态检查，开发服务与发版构建由明确的运行或发布流程触发。

用户可见功能变更同时维护 [ai-kb](../../resources/ai-kb/README.md) 和语言登记。文档纯迁移只调整其引用，保留已有知识库结构与索引机制。
