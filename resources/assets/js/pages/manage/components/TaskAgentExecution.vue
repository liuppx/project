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
                    <section v-if="budget" class="execution-budget">
                        <h4>{{$L('任务执行预算')}}</h4>
                        <div class="budget-grid">
                            <div v-for="metric in budgetMetrics" :key="metric.key" class="budget-metric">
                                <strong>{{metric.label}}</strong>
                                <p>{{budgetValue(budget.usage[metric.key], metric.key)}} / {{budgetValue(budget.limits[metric.limit], metric.key, true)}}</p>
                                <small v-if="budget.limits[metric.limit] !== null">{{$L('剩余 (*)', budgetValue(budget.remaining[metric.key], metric.key))}}</small>
                                <small v-if="budget.usage[metric.key] === null && metric.reported">{{$L('已报告 (*)', budgetValue(budget.usage[metric.reported], metric.key))}}</small>
                            </div>
                        </div>
                        <p class="execution-note">{{$L('预算累计全部历史运行，暂停、修订和重新执行均不清零。')}}</p>
                        <p class="execution-note">{{$L('授权时间由服务端统计，Token 与费用由客户端报告，尚未经账单核验。')}}</p>
                        <Alert v-if="budget.request_blockers.length" type="warning">
                            {{$L('新运行受预算限制')}}
                            <ul><li v-for="blocker in budget.request_blockers" :key="blocker">{{budgetBlocker(blocker)}}</li></ul>
                        </Alert>
                    </section>
                    <p>{{$L('执行请求由已授权客户端领取，Project 不执行本地命令。')}}</p>
                    <div class="actions">
                        <Button v-if="editable && !automation.paused" :loading="saving" @click="action('request')">{{$L('请求 Agent 执行')}}</Button>
                        <Button v-if="editable" :loading="saving" @click="pauseVisible = true">{{automation.paused ? $L('恢复自动化') : $L('暂停自动化')}}</Button>
                        <Button v-if="editable && budget" :loading="saving" @click="openBudget">{{$L('调整执行预算')}}</Button>
                        <Button v-if="editable && automation.pull_number" :loading="saving" @click="action('sync')">{{$L('重新核验 GitHub')}}</Button>
                        <Button :loading="loading" @click="load">{{$L('刷新')}}</Button>
                    </div>
                    <div v-for="run in runs" :key="run.id" class="run">
                        <strong>#{{run.id}} · {{statusName(run.status)}}</strong>
                        <p v-if="run.identity">{{run.identity.client}} · {{run.identity.model || $L('未提供可核实的模型标识')}}</p>
                        <p v-if="run.identity && run.identity.session_id">{{$L('会话标识')}} · {{run.identity.session_id}}</p>
                        <p>{{run.expires_at}}</p><p>{{run.summary}}</p>
                        <div v-if="run.observation && run.observation.stop" class="stop-observation">
                            <strong>{{$L('本机停止反馈')}}</strong>
                            <p>{{stopReason(run.observation.stop.reason)}}</p>
                            <p>{{$L('宿主中断')}} · {{hostInterrupt(run.observation.stop.host_interrupt)}}</p>
                            <p>{{$L('进程组退出')}} · {{processExit(run.observation.stop.process_group_exited)}}</p>
                            <p>{{run.usage_finalized_at ? $L('已收到客户端最终用量') : $L('最终用量尚未确认')}}</p>
                            <small>{{$L('停止结果由客户端报告，Project 无法独立核验设备进程状态。')}}</small>
                        </div>
                        <p v-else-if="run.started_at && ['cancelled', 'expired', 'failed', 'succeeded'].includes(run.status)" class="execution-note">{{$L('等待本机停止回执')}}</p>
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
        <Modal v-model="budgetVisible" :title="$L('调整执行预算')" :mask-closable="false">
            <Alert type="warning">{{$L('修改预算会更新任务修订并取消当前运行，请填写调整理由。')}}</Alert>
            <p>{{$L('留空表示未设置上限，扩大或移除已有额度需要实际用户确认。')}}</p>
            <Form label-position="top">
                <FormItem :label="$L('授权时长上限（秒）')"><InputNumber v-model="budgetForm.max_runtime_seconds" :min="1" :max="2592000" :precision="0"/></FormItem>
                <FormItem :label="$L('运行请求次数上限')"><InputNumber v-model="budgetForm.max_runs" :min="1" :max="1000" :precision="0"/></FormItem>
                <FormItem :label="$L('Token 总量上限')"><InputNumber v-model="budgetForm.max_total_tokens" :min="1" :max="1000000000000" :precision="0"/></FormItem>
                <FormItem :label="$L('费用上限（美元）')"><InputNumber v-model="budgetForm.max_cost_usd" :min="0.000001" :max="1000000" :precision="6" :step="0.1"/></FormItem>
                <FormItem :label="$L('操作理由')"><Input v-model="budgetReason" type="textarea" :maxlength="2000"/></FormItem>
            </Form>
            <div slot="footer">
                <Button @click="budgetVisible = false">{{$L('取消')}}</Button>
                <Button type="primary" :loading="saving" :disabled="!budgetChanged || !budgetReason.trim()" @click="saveBudget">{{$L('保存')}}</Button>
            </div>
        </Modal>
    </div>
</template>
<script>
import {mapState} from 'vuex';
export default {
    props: {task: {type: Object, required: true}, readonly: {type: Boolean, default: false}},
    data() { return {automation: null, budget: null, runs: [], evidence: [], events: [], missing: [], sync: null, expanded: ['execution'], loading: false, saving: false, pauseVisible: false, pauseReason: '', budgetVisible: false, budgetForm: {}, budgetBaseline: null, budgetRevision: null, budgetReason: ''}; },
    computed: {
        ...mapState(['userId', 'cacheProjects']),
        editable() {
            return !this.readonly && !this.task.complete_at && !this.task.archived_at && (this.cacheProjects.some(project => Number(project.id) === Number(this.task.project_id) && project.owner)
                || (this.task.task_user || []).some(user => Number(user.userid) === Number(this.userId) && Number(user.owner) === 1));
        },
        budgetMetrics() {
            return [
                {key: 'runtime_seconds', limit: 'max_runtime_seconds', label: this.$L('授权执行时间'), reported: 'reported_runtime_seconds'},
                {key: 'runs', limit: 'max_runs', label: this.$L('运行请求次数')},
                {key: 'total_tokens', limit: 'max_total_tokens', label: this.$L('Token 总量'), reported: 'reported_total_tokens'},
                {key: 'cost_microusd', limit: 'max_cost_microusd', label: this.$L('报告费用'), reported: 'reported_cost_microusd'},
            ];
        },
        budgetProposal() {
            return {...this.budgetForm, max_cost_microusd: this.budgetForm.max_cost_usd == null ? null : Math.round(this.budgetForm.max_cost_usd * 1000000)};
        },
        budgetChanged() {
            return this.budgetBaseline && Object.keys(this.budgetBaseline).some(key => this.budgetProposal[key] !== this.budgetBaseline[key]);
        },
    },
    watch: {
        'task.id': {immediate: true, handler() { this.automation = null; this.budget = null; this.budgetBaseline = null; this.budgetRevision = null; this.$emit('managed', false); this.pauseVisible = false; this.budgetVisible = false; this.load(); }},
        'task.updated_at'() { this.load(); },
    },
    methods: {
        riskName(risk) { return {low: this.$L('低风险'), medium: this.$L('中风险'), high: this.$L('高风险')}[risk] || risk; },
        statusName(status) {
            return {queued: this.$L('排队中'), running: this.$L('执行中'), waiting: this.$L('等待处理'), succeeded: this.$L('执行成功'), failed: this.$L('失败'), expired: this.$L('已过期'), cancelled: this.$L('已取消'), passed: this.$L('已通过'), pending: this.$L('待确认')}[status] || status;
        },
        budgetValue(value, metric, limit = false) {
            if (value == null) return limit ? this.$L('未设置') : this.$L('未知');
            if (metric === 'cost_microusd') return `USD ${(value / 1000000).toLocaleString(undefined, {maximumFractionDigits: 6})}`;
            return metric === 'runtime_seconds' ? this.$L('(*) 秒', value.toLocaleString()) : value.toLocaleString();
        },
        budgetBlocker(reason) {
            return {runtime_seconds_unknown: this.$L('历史授权时间未知'), runtime_seconds_exhausted: this.$L('授权执行时间已用尽'),
                runs_exhausted: this.$L('运行请求次数已用尽'), total_tokens_unknown: this.$L('等待最终 Token 用量'),
                total_tokens_exhausted: this.$L('Token 额度已用尽'), cost_microusd_unknown: this.$L('等待最终费用用量'),
                cost_microusd_exhausted: this.$L('费用额度已用尽'), process_exit_unconfirmed: this.$L('等待旧运行退出回执')}[reason] || this.$L('执行预算需要负责人处理');
        },
        stopReason(reason) {
            return {process_completed: this.$L('本机命令已结束'), project_paused: this.$L('任务已暂停'), task_revision_changed: this.$L('任务修订已变化'),
                run_cancelled: this.$L('运行已取消'), run_expired: this.$L('运行授权已到期'), run_state_changed: this.$L('运行状态已变化'),
                budget_runtime: this.$L('授权执行时间已用尽'), budget_tokens: this.$L('Token 额度已用尽'), budget_cost: this.$L('费用额度已用尽'),
                local_signal: this.$L('本机收到中断信号'), project_control_unavailable: this.$L('Project 控制连接超时'),
                supervisor_restarted: this.$L('监督器重启后已停止旧运行'), supervisor_exception: this.$L('监督器异常退出'),
                usage_unavailable: this.$L('无法继续确认累计用量')}[reason] || this.$L('停止原因未知');
        },
        hostInterrupt(status) {
            return {not_requested: this.$L('未请求'), requested: this.$L('已请求中断'), confirmed: this.$L('客户端已确认中断'), unavailable: this.$L('宿主中断能力不可用')}[status] || this.$L('未知');
        },
        processExit(value) { return value === true ? this.$L('客户端已报告退出') : value === false ? this.$L('客户端报告仍有进程') : this.$L('未知'); },
        openBudget() {
            this.budgetBaseline = {...this.budget.limits};
            this.budgetRevision = this.automation.revision;
            this.budgetForm = {...this.budget.limits, max_cost_usd: this.budget.limits.max_cost_microusd == null ? null : this.budget.limits.max_cost_microusd / 1000000};
            this.budgetReason = '';
            this.budgetVisible = true;
        },
        saveBudget() {
            if (!this.budgetBaseline || !this.budgetChanged) return;
            const budget = Object.fromEntries(Object.keys(this.budgetBaseline).filter(key => this.budgetProposal[key] !== this.budgetBaseline[key]).map(key => [key, this.budgetProposal[key]]));
            return this.action('plan', {proposal: {budget, reason: this.budgetReason}}, this.budgetRevision);
        },
        async load() {
            const taskId = this.task.id;
            if (!taskId) return;
            this.loading = true;
            try {
                const {data} = await this.$store.dispatch('call', {url: 'project/execution/one', data: {task_id: taskId}});
                if (this.task.id !== taskId) return;
                this.automation = data.automation;
                this.budget = data.budget || null;
                this.runs = data.runs;
                this.evidence = data.evidence;
                this.events = data.events;
                this.missing = data.missing;
                this.sync = data.sync;
                this.$emit('managed', !!data.automation);
            } catch ({msg}) { $A.messageError(msg); }
            finally { this.loading = false; }
        },
        async action(method, payload = {}, revision = this.automation.revision) {
            const taskId = this.task.id;
            this.saving = true;
            try {
                const {msg} = await this.$store.dispatch('call', {url: `project/execution/${method}`, method: 'post', data: {...payload, task_id: taskId, revision}});
                $A.messageSuccess(msg);
                if (taskId !== this.task.id) return;
                this.pauseVisible = false;
                this.budgetVisible = false;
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
.budget-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 12px; margin: 12px 0; }
.budget-metric { padding: 8px 12px; border: 1px solid #dcdee2; border-radius: 4px; }
.budget-metric small { display: block; }
.execution-note, .stop-observation small { color: #808695; font-size: 12px; }
.stop-observation { border-left: 3px solid #dcdee2; padding-left: 12px; margin-top: 12px; }
code { overflow-wrap: anywhere; }
</style>
