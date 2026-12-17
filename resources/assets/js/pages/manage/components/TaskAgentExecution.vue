<template>
    <div v-if="automation" class="task-agent-execution">
        <Collapse v-model="expanded">
            <Panel name="execution">
                {{$L('Agent 执行与交付证据')}} · v{{automation.revision}}
                <div slot="content">
                    <p>{{riskName(automation.risk_level)}} · {{automation.paused ? $L('已暂停') : $L('自动化已启用')}}</p>
                    <p v-if="automation.repository">{{automation.repository}} · PR #{{automation.pull_number || '—'}}</p>
                    <code v-if="automation.head_sha">{{automation.head_sha}}</code>
                    <h4>{{$L('验收条件')}}</h4>
                    <ul><li v-for="(item, index) in automation.policy.acceptance" :key="index">{{item}}</li></ul>
                    <Alert v-if="missing.length" type="warning">{{$L('缺少当前版本的通过证据')}} · {{missing.join(', ')}}</Alert>
                    <Alert v-if="automation.waiting_reason" type="info">{{automation.waiting_reason}} {{automation.next_review_at || ''}}</Alert>
                    <Alert v-if="sync && sync.last_error" type="error">{{sync.last_error}}</Alert>
                    <p>{{$L('执行请求由已授权客户端领取，Project 不执行本地命令。')}}</p>
                    <div class="actions">
                        <Button v-if="editable && !automation.paused" :loading="saving" @click="action('request')">{{$L('请求 Agent 执行')}}</Button>
                        <Button v-if="editable" :loading="saving" @click="pauseVisible = true">{{automation.paused ? $L('恢复自动化') : $L('暂停自动化')}}</Button>
                        <Button v-if="editable && automation.pull_number" :loading="saving" @click="action('sync')">{{$L('重新核验 GitHub')}}</Button>
                        <Button :loading="loading" @click="load">{{$L('刷新')}}</Button>
                    </div>
                    <div v-for="run in runs" :key="run.id" class="run">
                        <strong>#{{run.id}} · {{statusName(run.status)}}</strong>
                        <p v-if="run.identity">{{run.identity.client}} · {{run.identity.model || $L('未提供可核实的模型标识')}}</p>
                        <p v-if="run.identity && run.identity.session_id">{{$L('会话标识')}} · {{run.identity.session_id}}</p>
                        <p>{{run.expires_at}}</p><p>{{run.summary}}</p>
                    </div>
                    <h4>{{$L('可信交付证据')}}</h4>
                    <div v-for="item in evidence" :key="item.id" class="evidence">
                        <a :href="item.url" target="_blank" rel="noopener noreferrer">{{item.source}} · {{item.kind}} · {{statusName(item.status)}}</a>
                        <span v-if="item.task_revision !== automation.revision || item.head_sha !== automation.head_sha">{{$L('历史版本')}}</span>
                        <span>v{{item.task_revision}} · {{item.created_at}}</span>
                    </div>
                    <details>
                        <summary>{{$L('状态与决策审计')}}</summary>
                        <p v-for="event in events" :key="event.id">{{event.created_at}} · {{event.actor_type}} #{{event.actor_id}} · {{event.kind}} · v{{event.task_revision}}</p>
                    </details>
                </div>
            </Panel>
        </Collapse>
        <Modal v-model="pauseVisible" :title="automation.paused ? $L('恢复自动化') : $L('暂停自动化')" :mask-closable="false">
            <Input v-model="pauseReason" type="textarea" :placeholder="$L('操作理由')" :maxlength="2000"/>
            <div slot="footer">
                <Button @click="pauseVisible = false">{{$L('取消')}}</Button>
                <Button type="primary" :loading="saving" :disabled="!pauseReason.trim()" @click="action('pause', {paused: !automation.paused, reason: pauseReason})">{{$L('确认')}}</Button>
            </div>
        </Modal>
    </div>
</template>
<script>
import {mapState} from 'vuex';
export default {
    props: {task: {type: Object, required: true}, readonly: {type: Boolean, default: false}},
    data() { return {automation: null, runs: [], evidence: [], events: [], missing: [], sync: null, expanded: ['execution'], loading: false, saving: false, pauseVisible: false, pauseReason: ''}; },
    computed: {
        ...mapState(['userId', 'cacheProjects']),
        editable() {
            return !this.readonly && !this.task.complete_at && (this.cacheProjects.some(project => Number(project.id) === Number(this.task.project_id) && project.owner)
                || (this.task.task_user || []).some(user => Number(user.userid) === Number(this.userId) && Number(user.owner) === 1));
        },
    },
    watch: {
        'task.id': {immediate: true, handler() { this.automation = null; this.$emit('managed', false); this.pauseVisible = false; this.load(); }},
        'task.updated_at'() { this.load(); },
    },
    methods: {
        riskName(risk) { return {low: this.$L('低风险'), medium: this.$L('中风险'), high: this.$L('高风险')}[risk] || risk; },
        statusName(status) {
            return {queued: this.$L('排队中'), running: this.$L('执行中'), waiting: this.$L('等待处理'), succeeded: this.$L('执行成功'), failed: this.$L('失败'), expired: this.$L('已过期'), cancelled: this.$L('已取消'), passed: this.$L('已通过'), pending: this.$L('待确认')}[status] || status;
        },
        async load() {
            const taskId = this.task.id;
            if (!taskId) return;
            this.loading = true;
            try {
                const {data} = await this.$store.dispatch('call', {url: 'project/execution/one', data: {task_id: taskId}});
                if (this.task.id !== taskId) return;
                this.automation = data.automation;
                this.runs = data.runs;
                this.evidence = data.evidence;
                this.events = data.events;
                this.missing = data.missing;
                this.sync = data.sync;
                this.$emit('managed', !!data.automation);
            } catch ({msg}) { $A.messageError(msg); }
            finally { this.loading = false; }
        },
        async action(method, payload = {}) {
            const taskId = this.task.id;
            this.saving = true;
            try {
                const {msg} = await this.$store.dispatch('call', {url: `project/execution/${method}`, method: 'post', data: {...payload, task_id: taskId, revision: this.automation.revision}});
                $A.messageSuccess(msg);
                if (taskId !== this.task.id) return;
                this.pauseVisible = false;
                this.pauseReason = '';
                await this.load();
                this.$emit('on-update');
            } catch ({msg}) { $A.modalError(msg); }
            finally { this.saving = false; }
        },
    },
};
</script>
<style scoped>
.task-agent-execution { margin: 12px 0; }
.task-agent-execution p { white-space: pre-wrap; overflow-wrap: anywhere; margin: 6px 0; }
.task-agent-execution ul { padding-left: 20px; margin: 12px 0; }
.actions { display: flex; flex-wrap: wrap; gap: 8px; margin: 12px 0; }
.run, .evidence { border-top: 1px solid #e8eaec; padding: 10px 0; }
.evidence span { margin-left: 8px; }
code { overflow-wrap: anywhere; }
</style>
