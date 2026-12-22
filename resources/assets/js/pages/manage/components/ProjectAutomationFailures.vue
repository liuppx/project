<template>
    <section class="ai-failures">
        <header>
            <div>
                <h3>{{$L('AI 生成失败记录')}}</h3>
                <p>{{$L('失败记录保留 90 天')}}</p>
            </div>
            <Button size="small" :loading="loading" @click="refresh">{{$L('刷新')}}</Button>
        </header>
        <Alert v-if="error" type="error" show-icon>{{error}}</Alert>
        <p v-else-if="!items.length && !loading" class="empty">{{$L('暂无失败记录')}}</p>
        <ul v-if="items.length">
            <li v-for="item in items" :key="item.id">
                <details>
                    <summary>
                        <strong>#{{item.id}} · {{operationName(item.operation)}} · {{stageName(item.failure_stage)}}</strong>
                        <span>{{item.created_at}}</span>
                    </summary>
                    <p>{{$L('失败类型')}} · {{failureName(item.failure_code)}} · {{$L('尝试次数')}} {{item.attempt}}</p>
                    <p v-if="item.http_status">{{$L('HTTP 状态码')}} · {{item.http_status}}</p>
                    <p v-if="item.model">{{$L('请求配置模型')}} · {{item.model_provider}} / {{item.model}}</p>
                    <p v-if="item.response_model">{{$L('响应报告模型')}} · {{item.response_model}}</p>
                    <p v-if="item.request_id">{{$L('请求编号')}} · <code>{{item.request_id}}</code></p>
                    <p v-if="item.response_trace_id">{{$L('响应追踪编号')}} · <code>{{item.response_trace_id}}</code></p>
                    <p v-if="item.response_id">{{$L('模型响应标识')}} · <code>{{item.response_id}}</code></p>
                    <p v-if="item.response_usage">{{$L('响应用量')}} · {{formatResponseUsage(item.response_usage)}}</p>
                    <p v-else>{{$L('响应未提供可识别的 Token 用量')}}</p>
                </details>
            </li>
        </ul>
        <Button v-if="nextBeforeId" size="small" :loading="loading" @click="loadEarlier">{{$L('加载更早记录')}}</Button>
    </section>
</template>

<script>
export default {
    props: {projectId: {type: Number, default: 0}, refreshKey: {type: Number, default: 0}},
    data() {
        return {items: [], nextBeforeId: null, loading: false, error: '', requestEpoch: 0};
    },
    watch: {
        projectId() { this.refresh(); },
        refreshKey() { this.refresh(); },
    },
    mounted() { this.refresh(); },
    methods: {
        operationName(operation) {
            return operation === 'propose' ? this.$L('配置提案') : this.$L('创建项目');
        },
        stageName(stage) {
            return {
                preflight: this.$L('调用准备'),
                transport: this.$L('请求传输'),
                http_response: this.$L('HTTP 响应'),
                response_validation: this.$L('响应校验'),
                configuration_validation: this.$L('配置校验'),
            }[stage] || stage;
        },
        failureName(code) {
            return {
                assistant_not_installed: this.$L('AI 助手未安装'),
                invalid_messages: this.$L('请求内容无效'),
                provider_not_configured: this.$L('AI 服务未配置'),
                request_failed: this.$L('请求失败'),
                http_error: this.$L('HTTP 请求失败'),
                invalid_response: this.$L('响应格式无效'),
                configuration_invalid: this.$L('生成配置校验失败'),
            }[code] || code;
        },
        formatResponseUsage(usage) {
            const input = usage.prompt_tokens ?? usage.input_tokens;
            const output = usage.completion_tokens ?? usage.output_tokens;
            if (input !== undefined && output !== undefined) return this.$L('输入 Token(*)，输出 Token(*)', input, output);
            if (input !== undefined) return this.$L('输入 Token(*)', input);
            if (output !== undefined) return this.$L('输出 Token(*)', output);
            if (usage.total_tokens !== undefined) return this.$L('总 Token(*)', usage.total_tokens);
            return this.$L('Token 用量已返回');
        },
        async refresh() {
            this.requestEpoch++;
            this.items = [];
            this.nextBeforeId = null;
            this.error = '';
            await this.load(true);
        },
        async load(force = false) {
            if (this.loading && !force) return;
            const requestEpoch = this.requestEpoch;
            const projectId = this.projectId;
            this.loading = true;
            this.error = '';
            try {
                const {data} = await this.$store.dispatch('call', {
                    url: 'project/automation/failures',
                    data: {project_id: projectId, before_id: this.nextBeforeId || 0},
                });
                if (requestEpoch !== this.requestEpoch || projectId !== this.projectId) return;
                this.items = this.items.concat(data.items || []);
                this.nextBeforeId = data.next_before_id || null;
            } catch ({msg}) {
                if (requestEpoch !== this.requestEpoch || projectId !== this.projectId) return;
                this.error = msg || this.$L('读取失败记录失败');
            } finally {
                if (requestEpoch === this.requestEpoch) this.loading = false;
            }
        },
        loadEarlier() { return this.load(); },
    },
};
</script>

<style scoped>
.ai-failures { margin-top: 24px; padding-top: 16px; border-top: 1px solid #e8eaec; }
header { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; }
h3 { margin: 0 0 3px; }
header p, .empty { margin: 4px 0; color: #888; font-size: 12px; }
ul { max-height: 320px; overflow: auto; margin: 8px 0; padding: 0; list-style: none; }
li { padding: 10px 0; border-top: 1px solid rgba(128, 128, 128, .15); }
summary { display: flex; justify-content: space-between; gap: 12px; cursor: pointer; }
summary span { color: #888; font-size: 12px; white-space: nowrap; }
li p { margin: 6px 0 0; overflow-wrap: anywhere; font-size: 12px; }
code { overflow-wrap: anywhere; }
</style>
