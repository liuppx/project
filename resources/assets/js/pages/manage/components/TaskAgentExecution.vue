<template>
    <div v-if="automation || loadError" class="task-agent-execution">
        <Alert v-if="loadError" type="error">{{loadError}} <Button size="small" :loading="loading" @click="load">{{$L('重试')}}</Button></Alert>
        <div v-if="automation" key="execution-content">
            <Collapse v-model="expanded">
                <Panel name="execution">
                    {{$L('Agent 执行与交付证据')}} · v{{automation.revision}}
                    <div slot="content">
                        <TaskReviewSummary v-if="review" :review="review" :budget="budget" :readonly="readonly || loading || !!loadError" @on-update="refreshAfterChange"/>
                        <template v-else>
                            <Alert type="warning">{{$L('当前服务未提供审核摘要，请在服务升级后刷新再操作。')}}</Alert>
                            <p>{{riskName(automation.risk_level)}} · {{automation.paused ? $L('已暂停') : $L('自动化已启用')}}</p>
                            <p v-if="automation.repository">{{automation.repository}} · PR #{{automation.pull_number || '—'}}</p>
                            <code v-if="automation.head_sha">{{automation.head_sha}}</code>
                            <h4>{{$L('验收条件')}}</h4>
                            <ul><li v-for="(item, index) in automation.policy.acceptance" :key="index">{{item}}</li></ul>
                            <Alert v-if="missing.length" type="warning">{{$L('缺少当前版本的通过证据')}} · {{missing.join(', ')}}</Alert>
                            <Alert v-if="automation.waiting_reason" type="info">{{automation.waiting_reason}} {{automation.next_review_at || ''}}</Alert>
                        </template>
                        <Alert v-if="sync && sync.last_error && !(review && review.github_sync)" type="error">{{sync.last_error}}</Alert>
                        <details v-if="budget && (budget.enabled || budget.usage.runs)" :open="!!budget.request_blockers.length" class="execution-budget">
                            <summary>{{$L('任务执行预算')}}</summary>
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
                        </details>
                        <div class="actions">
                            <Button v-if="editable && review.permissions.request" :disabled="requestBlocked" :loading="saving" @click="action('request')">{{$L('请求 Agent 执行')}}</Button>
                            <Button v-if="editable" :loading="saving" @click="openPause">{{automation.paused ? $L('恢复自动化') : $L('暂停自动化')}}</Button>
                            <Button v-if="editable && budget" :loading="saving" @click="openBudget">{{$L('调整执行预算')}}</Button>
                            <Button v-if="editable && automation.pull_number && !review.github_sync && !automation.paused" :loading="saving" @click="action('sync')">{{$L('重新核验 GitHub')}}</Button>
                            <Button :loading="loading" @click="load">{{$L('刷新')}}</Button>
                        </div>
                        <details @toggle="historyOpen = $event.target.open">
                            <summary>{{$L('执行历史与审计')}}</summary>
                            <template v-if="historyOpen">
                                <p>{{$L('执行请求由已授权客户端领取，Project 不执行本地命令。')}}</p>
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
                                    <div v-for="event in events" :key="event.id">
                                        <p>{{event.created_at}} · {{event.actor_type}} #{{event.actor_id}} · {{event.kind}} · v{{event.task_revision}}</p>
                                        <p v-if="event.kind === 'followup.resolved'">{{event.payload.result}}</p>
                                        <p v-if="event.kind === 'followup.set'">{{event.payload.follow_up.next_action}}</p>
                                        <p v-if="event.kind === 'gate.decided'">{{event.payload.gate.evidence}}</p>
                                    </div>
                                </details>
                            </template>
                        </details>
                    </div>
                </Panel>
            </Collapse>
            <Modal v-model="pauseVisible" :title="pauseTarget ? $L('暂停自动化') : $L('恢复自动化')" :mask-closable="false">
                <Alert v-if="pauseRevision !== automation.revision" type="error">{{$L('任务版本已更新，请刷新后重试')}}</Alert>
                <textarea rows="3" v-model="pauseReason" class="ivu-input" :aria-label="$L('操作理由')" :placeholder="$L('操作理由')" :maxlength="2000"></textarea>
                <div slot="footer">
                    <Button @click="pauseVisible = false">{{$L('取消')}}</Button>
                    <Button type="primary" :loading="saving" :disabled="!pauseReason.trim() || pauseRevision !== automation.revision || !editable" @click="action('pause', {paused: pauseTarget, reason: pauseReason}, pauseRevision)">{{$L('确认')}}</Button>
                </div>
            </Modal>
            <Modal v-model="budgetVisible" :title="$L('调整执行预算')" :mask-closable="false">
                <Alert type="warning">{{$L('修改预算会更新任务修订并取消当前运行，请填写调整理由。')}}</Alert>
                <p>{{$L('留空表示未设置上限，扩大或移除已有额度需要实际用户确认。')}}</p>
                <Alert v-if="budgetRevision !== automation.revision" type="error">{{$L('任务版本已更新，请刷新后重试')}}</Alert>
                <Form label-position="top" class="budget-form" @submit.native.prevent>
                    <FormItem v-for="field in budgetFields" :key="field.key" :label="field.label" :error="budgetProposal[field.key] === undefined ? field.error : ''">
                        <input v-model.trim="budgetForm[field.key]" type="text" class="ivu-input" :name="field.key" :aria-label="field.label"
                               :inputmode="field.key === 'max_cost_microusd' ? 'decimal' : 'numeric'" :placeholder="$L('未设置')"/>
                    </FormItem>
                    <FormItem :label="$L('操作理由')"><textarea rows="2" v-model="budgetReason" class="ivu-input" :aria-label="$L('操作理由')" :maxlength="2000"></textarea></FormItem>
                </Form>
                <div slot="footer">
                    <Button @click="budgetVisible = false">{{$L('取消')}}</Button>
                    <Button type="primary" :loading="saving" :disabled="!validBudget" @click="saveBudget">{{$L('保存')}}</Button>
                </div>
            </Modal>
        </div>
    </div>
</template>
<script>
import TaskReviewSummary from './TaskReviewSummary.vue';

export default {
    components: {TaskReviewSummary},
    props: {task: {type: Object, required: true}, readonly: {type: Boolean, default: false}},
    data() {
        return {
            automation: null, review: null, budget: null, runs: [], evidence: [], events: [], missing: [], sync: null,
            expanded: ['execution'], historyOpen: false, loading: false, loadError: '', loadSequence: 0, saving: false,
            pauseVisible: false, pauseReason: '', pauseTarget: false, pauseRevision: null,
            budgetVisible: false, budgetForm: {}, budgetBaseline: null, budgetRevision: null, budgetReason: '',
        };
    },
    computed: {
        requestBlocked() {
            return !!this.budget?.request_blockers?.length || (!!this.review?.report && !this.review.report.expired
                && ['queued', 'running', 'waiting'].includes(this.review.report.status));
        },
        editable() {
            return !this.loading && !this.loadError && !this.readonly && !!this.review?.permissions.manage;
        },
        budgetMetrics() {
            return [
                {key: 'runtime_seconds', limit: 'max_runtime_seconds', label: this.$L('授权执行时间'), reported: 'reported_runtime_seconds'},
                {key: 'runs', limit: 'max_runs', label: this.$L('运行请求次数')},
                {key: 'total_tokens', limit: 'max_total_tokens', label: this.$L('Token 总量'), reported: 'reported_total_tokens'},
                {key: 'cost_microusd', limit: 'max_cost_microusd', label: this.$L('报告费用'), reported: 'reported_cost_microusd'},
            ];
        },
        budgetFields() {
            return [
                {key: 'max_runtime_seconds', label: this.$L('授权时长上限（秒）'), max: 2592000, error: this.$L('请输入 1 到 2592000 的整数')},
                {key: 'max_runs', label: this.$L('运行请求次数上限'), max: 1000, error: this.$L('请输入 1 到 1000 的整数')},
                {key: 'max_total_tokens', label: this.$L('Token 总量上限'), max: 1000000000000, error: this.$L('请输入 1 到 1000000000000 的整数')},
                {key: 'max_cost_microusd', label: this.$L('费用上限（美元）'), max: 1000000000000, error: this.$L('请输入大于零且不超过 1000000 的金额，最多六位小数')},
            ];
        },
        budgetProposal() {
            const result = {};
            for (const field of this.budgetFields) {
                const raw = this.budgetForm[field.key] || '';
                if (!raw) {
                    result[field.key] = null;
                    continue;
                }
                let value;
                if (field.key === 'max_cost_microusd' && /^\d+(?:\.\d{1,6})?$/.test(raw)) {
                    const [dollars, fraction = ''] = raw.split('.');
                    value = Number(dollars) * 1000000 + Number(fraction.padEnd(6, '0'));
                } else if (/^\d+$/.test(raw)) {
                    value = Number(raw);
                }
                result[field.key] = Number.isSafeInteger(value) && value > 0 && value <= field.max ? value : undefined;
            }
            return result;
        },
        validBudget() {
            return this.editable && this.budgetBaseline && this.budgetRevision === this.automation?.revision
                && this.budgetReason.trim() && !Object.values(this.budgetProposal).includes(undefined)
                && Object.keys(this.budgetBaseline).some(key => this.budgetProposal[key] !== this.budgetBaseline[key]);
        },
    },
    watch: {
        'task.id': {
            immediate: true,
            handler() {
                this.automation = this.review = this.budget = this.budgetBaseline = this.budgetRevision = null;
                this.pauseVisible = this.budgetVisible = this.historyOpen = false;
                this.loadError = '';
                this.$emit('managed', null);
                this.load();
            },
        },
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
        openPause() {
            this.pauseReason = '';
            this.pauseTarget = !this.automation.paused;
            this.pauseRevision = this.automation.revision;
            this.pauseVisible = true;
        },
        openBudget() {
            this.budgetBaseline = {...this.budget.limits};
            this.budgetRevision = this.automation.revision;
            this.budgetForm = Object.fromEntries(Object.entries(this.budget.limits).map(([key, value]) => [
                key, value == null ? '' : String(key === 'max_cost_microusd' ? value / 1000000 : value),
            ]));
            this.budgetReason = '';
            this.budgetVisible = true;
        },
        saveBudget() {
            if (!this.validBudget) return;
            const budget = Object.fromEntries(Object.keys(this.budgetBaseline).filter(key => this.budgetProposal[key] !== this.budgetBaseline[key]).map(key => [key, this.budgetProposal[key]]));
            return this.action('plan', {proposal: {budget, reason: this.budgetReason}}, this.budgetRevision);
        },
        async refreshAfterChange() {
            const taskId = this.task.id;
            await this.load();
            if (this.task.id === taskId) this.$emit('on-update', true);
        },
        async load() {
            const sequence = ++this.loadSequence;
            const taskId = this.task.id;
            if (!taskId) return;
            this.loading = true;
            try {
                const {data} = await this.$store.dispatch('call', {url: 'project/execution/one', data: {task_id: taskId}});
                if (sequence !== this.loadSequence) return;
                this.loadError = '';
                this.automation = data.automation;
                this.review = data.review || null;
                this.budget = data.budget || null;
                this.runs = data.runs;
                this.evidence = data.evidence;
                this.events = data.events;
                this.missing = data.missing;
                this.sync = data.sync;
                this.$emit('managed', !!this.automation);
            } catch ({msg}) {
                if (sequence === this.loadSequence) {
                    this.automation = this.review = null;
                    this.pauseVisible = this.budgetVisible = false;
                    this.$emit('managed', null);
                    this.loadError = msg || this.$L('加载失败');
                }
            } finally {
                if (sequence === this.loadSequence) this.loading = false;
            }
        },
        async action(method, payload = {}, revision = this.automation.revision) {
            if (!this.editable || this.saving || (method === 'request' && this.requestBlocked)) return;
            const taskId = this.task.id;
            this.saving = true;
            try {
                const {msg} = await this.$store.dispatch('call', {url: `project/execution/${method}`, method: 'post', data: {...payload, task_id: taskId, revision}});
                $A.messageSuccess(msg);
                if (taskId !== this.task.id) return;
                this.pauseVisible = false;
                this.budgetVisible = false;
                this.pauseReason = '';
                await this.refreshAfterChange();
            } catch ({msg}) {
                if (this.task.id === taskId) {
                    $A.modalError(msg);
                    await this.load();
                }
            }
            finally { this.saving = false; }
        },
    },
};
</script>
<style scoped>
textarea.ivu-input { height: auto; resize: vertical; }
.task-agent-execution { margin: 12px 0; min-width: 0; overflow-wrap: anywhere; }
summary { cursor: pointer; font-weight: 600; padding: 4px 0; }
.budget-form { margin-top: 12px; }
.task-agent-execution p { white-space: pre-line; overflow-wrap: anywhere; margin: 6px 0; }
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
