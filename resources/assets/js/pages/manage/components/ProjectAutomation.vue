<template>
    <div class="project-automation">
        <h2>{{$L('项目目标与配置版本')}}</h2>
        <Alert show-icon>{{$L('Agent 生成项目结构，目标、仓库和验收条件的变更由负责人审核。')}}</Alert>
        <Button :loading="loading" @click="load">{{$L('刷新')}}</Button>
        <template v-if="active">
            <h3>{{active.configuration.name}} · #{{active.id}}</h3>
            <p class="multiline">{{active.configuration.goal}}</p>
            <p>{{active.configuration.repository}}</p>
            <ul><li v-for="(item, index) in active.configuration.acceptance" :key="index">{{item}}</li></ul>
        </template>
        <Alert v-else type="warning">{{$L('当前项目保留原工作流。生成配置后请审核状态映射再迁移。')}}</Alert>
        <Form v-if="editable" label-position="top" @submit.native.prevent>
            <FormItem :label="$L('项目目标')">
                <Input v-model="goal" type="textarea" :rows="5" :maxlength="8000"/>
            </FormItem>
            <FormItem :label="$L('GitHub 仓库')">
                <Input v-model="repository" placeholder="owner/repository" :maxlength="200"/>
            </FormItem>
            <Button type="primary" :loading="saving" :disabled="goal.trim().length < 5" @click="propose">{{$L('生成配置变更')}}</Button>
        </Form>
        <h3>{{$L('配置历史与待审核变更')}}</h3>
        <div v-for="version in versions" :key="version.id" class="version">
            <strong>#{{version.id}} · {{statusName(version.status)}}</strong>
            <p>{{version.created_at}} · {{version.provenance.source}}</p>
            <p v-if="version.provenance.model && version.provenance.model_source === 'request_configuration'">{{$L('请求配置模型')}} · {{version.provenance.model_provider}} / {{version.provenance.model}}</p>
            <p v-else-if="version.provenance.model && version.provenance.model_source === 'client_reported'">{{$L('外部客户端报告模型')}} · {{version.provenance.model_provider}} / {{version.provenance.model}}</p>
            <p v-else-if="version.provenance.model">{{version.provenance.model}}</p>
            <p v-else>{{$L('未提供可核实的模型标识')}}</p>
            <details v-for="(call, index) in (version.provenance.model_calls || [])" :key="call.request_id || index" class="model-call">
                <summary>{{$L('AI 调用记录')}} · {{call.request_id}}</summary>
                <p v-if="call.response_model">{{$L('响应报告模型')}} · {{call.response_model}}</p>
                <p v-if="call.response_id">{{$L('模型响应标识')}} · {{call.response_id}}</p>
                <p v-if="call.response_trace_id">{{$L('响应追踪编号')}} · {{call.response_trace_id}}</p>
                <p v-if="call.response_usage">{{$L('响应用量')}} · {{formatResponseUsage(call.response_usage)}}</p>
                <p v-else>{{$L('响应未提供可识别的 Token 用量')}}</p>
            </details>
            <details>
                <summary>{{$L('查看配置与差异')}}</summary>
                <div v-for="field in changedFields(version)" :key="field" class="difference">
                    <strong>{{field}}</strong>
                    <pre v-if="active && active.id !== version.id">{{format(active.configuration[field])}}</pre>
                    <pre>{{format(version.configuration[field])}}</pre>
                </div>
            </details>
            <p v-if="version.reason">{{version.reason}}</p>
            <template v-if="editable && version.status === 'pending' && Number(version.base_version) === activeVersion">
                <div v-if="!activeVersion && legacyStates.length">
                    <h4>{{$L('旧状态映射审核')}}</h4>
                    <div v-for="state in legacyStates" :key="state.id" class="mapping">
                        <span>{{state.name}}</span>
                        <Select v-model="mapping[state.id]" style="width:180px">
                            <Option v-for="item in stateOptions(state)" :key="item.key" :value="item.key">{{item.name}}</Option>
                        </Select>
                    </div>
                </div>
                <div v-if="removedColumns(version).length">
                    <h4>{{$L('分类任务迁移审核')}}</h4>
                    <p>{{$L('移除分类前请选择已有任务的目标分类，归档和已删除任务也会保留。')}}</p>
                    <div v-for="column in removedColumns(version)" :key="column.id" class="mapping">
                        <span>{{column.name}}</span>
                        <Select v-model="columnMappings[version.id][column.id]" style="width:180px">
                            <Option v-for="name in version.configuration.columns" :key="name" :value="name">{{name}}</Option>
                        </Select>
                    </div>
                </div>
                <Input v-model="reasons[version.id]" type="textarea" :placeholder="$L('审核理由')" :maxlength="2000"/>
                <Button type="primary" :loading="saving" @click="decide(version, 'approved')">{{$L('通过并应用')}}</Button>
                <Button :loading="saving" @click="decide(version, 'rejected')">{{$L('退回')}}</Button>
            </template>
            <Button v-if="editable && activeVersion && version.status === 'applied' && version.id !== activeVersion" :loading="saving" @click="restore(version)">{{$L('以此版本生成恢复提案')}}</Button>
        </div>
        <ProjectAutomationFailures v-if="editable" :project-id="projectId"/>
    </div>
</template>

<script>
import ProjectAutomationFailures from './ProjectAutomationFailures.vue';

export default {
    components: {ProjectAutomationFailures},
    props: {projectId: {type: Number, required: true}, editable: {type: Boolean, default: false}},
    data() {
        return {activeVersion: 0, activeConfiguration: null, versions: [], states: [], columns: [], goal: '', repository: '', mapping: {}, columnMappings: {}, reasons: {}, loading: false, saving: false};
    },
    computed: {
        active() { return this.activeConfiguration; },
        legacyStates() { return this.states.filter(state => !state.workflow_key); },
    },
    watch: {'projectId': {immediate: true, handler() { this.load(); }}},
    methods: {
        statusName(status) {
            return {pending: this.$L('待确认'), applied: this.$L('已应用'), rejected: this.$L('已退回')}[status] || status;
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
        format(value) { return typeof value === 'string' ? value : JSON.stringify(value, null, 2); },
        changedFields(version) {
            return Object.keys(version.configuration).filter(key => !this.active || version.id === this.activeVersion || JSON.stringify(version.configuration[key]) !== JSON.stringify(this.active.configuration[key]));
        },
        removedColumns(version) {
            const retained = new Set();
            return this.columns.filter(column => {
                if (version.configuration.columns.includes(column.name) && !retained.has(column.name)) {
                    retained.add(column.name);
                    return false;
                }
                return column.task_count > 0;
            });
        },
        stateOptions(state) {
            return [
                {key: 'triage', name: this.$L('待分拣'), status: 'start'},
                {key: 'ready', name: this.$L('可执行'), status: 'progress'},
                {key: 'running', name: this.$L('执行中'), status: 'progress'},
                {key: 'review', name: this.$L('待人工审核'), status: 'progress'},
                {key: 'blocked', name: this.$L('阻塞'), status: 'progress'},
                {key: 'acceptance', name: this.$L('待验收'), status: 'test'},
                {key: 'completed', name: this.$L('已完成'), status: 'end'},
                {key: 'cancelled', name: this.$L('已取消'), status: 'end'},
            ].filter(item => item.status === state.status);
        },
        async load() {
            const projectId = this.projectId;
            this.loading = true;
            try {
                const {data} = await this.$store.dispatch('call', {url: 'project/automation/one', data: {project_id: projectId}});
                if (projectId !== this.projectId) return;
                this.activeVersion = Number(data.active_version);
                this.activeConfiguration = data.active_configuration;
                this.versions = data.versions;
                this.states = data.states;
                this.columns = data.columns || [];
                this.mapping = data.suggested_mapping || {};
                this.columnMappings = Object.fromEntries(this.versions.map(version => [version.id, {}]));
                this.reasons = Object.fromEntries(this.versions.map(version => [version.id, '']));
                if (this.active) {
                    this.goal = this.active.configuration.goal;
                    this.repository = this.active.configuration.repository;
                }
            } catch ({msg}) { $A.messageError(msg); }
            finally { this.loading = false; }
        },
        async mutate(method, payload) {
            this.saving = true;
            try {
                const {msg} = await this.$store.dispatch('call', {
                    url: `project/automation/${method}`, method: 'post',
                    data: {...payload, project_id: this.projectId}, timeout: 160000,
                });
                $A.messageSuccess(msg);
                await this.load();
                const {data} = await this.$store.dispatch('call', {url: 'project/one', data: {project_id: this.projectId}});
                await this.$store.dispatch('saveProject', data);
                await Promise.all([this.$store.dispatch('getColumns', this.projectId), this.$store.dispatch('getTaskForProject', this.projectId)]);
                this.$emit('on-update');
            } catch ({msg}) { $A.modalError(msg); }
            finally { this.saving = false; }
        },
        propose() { return this.mutate('propose', {goal: this.goal, repository: this.repository, base_version: this.activeVersion}); },
        decide(version, decision) {
            if (!(this.reasons[version.id] || '').trim()) { $A.messageError('请填写审核理由'); return; }
            if (decision === 'approved' && this.removedColumns(version).some(column => !this.columnMappings[version.id][column.id])) {
                $A.messageError('请审核被移除分类中任务的目标分类'); return;
            }
            return this.mutate('decide', {version_id: version.id, decision, reason: this.reasons[version.id], mapping: this.mapping, column_mapping: this.columnMappings[version.id]});
        },
        restore(version) {
            return this.mutate('propose', {configuration: version.configuration, provenance: {source: 'restore-version'}, base_version: this.activeVersion});
        },
    },
};
</script>
<style scoped>
.project-automation { padding: 24px; overflow: auto; height: 100%; }
.project-automation h3 { margin: 20px 0 10px; }
.multiline, pre { white-space: pre-wrap; overflow-wrap: anywhere; }
.version { border-top: 1px solid #e8eaec; padding: 16px 0; }
.version p { margin: 8px 0; }
.model-call { margin: 8px 0; overflow-wrap: anywhere; }
.version button { margin: 8px 8px 0 0; }
.mapping { display: flex; gap: 12px; align-items: center; margin: 10px 0; }
.difference pre { background: rgba(128,128,128,.08); padding: 8px; }
</style>
