# 外部系统集成

本目录说明 Project 与相邻系统的连接、配置及责任。交换字段和版本语义以[协议目录](../protocols/README.md)为准，生产发布与恢复步骤见[运维](../operations/README.md)。

- [Agent Runtime 兼容入口](./agent-runtime/README.md)说明现有应用安装代理、内部服务地址与凭据。
- [AI 助手接入](./AI助手接入.md)说明插件镜像来源、两条模型调用路径、兼容性与分阶段启用。
- [交付系统接入](./交付系统接入.md)说明 GitHub、Tester、Deployer 和任务 Runtime 的接入顺序与联调边界。
- [ONLYOFFICE 接入](./ONLYOFFICE接入.md)说明 Project 侧的地址、签名和文件回写验证。服务部署见 [Deployer](https://github.com/yeying-community/deployer/tree/main/middleware/onlyoffice)。
- [PlantUML](./plantuml/README.md)说明图表服务、同源反代与配置。

当前应用安装代理和本轮任务执行协议分别维护，实际任务 Runtime 消费器仍待提供。相关概念见[核心概念](../architecture/核心概念.md)。
