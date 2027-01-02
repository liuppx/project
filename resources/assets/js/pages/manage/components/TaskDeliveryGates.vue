<template>
    <div class="task-delivery-gates">
        <details v-if="!alert" :open="!!review || !!currentProposal">
            <summary>{{$L('确认关卡')}}</summary>
            <p v-if="!rows.length">{{$L('按任务风险配置方案评审、部署确认或最终验收。')}}</p>
            <div v-for="row in rows" :key="row.kind" class="gate-row">
                <div class="gate-heading">
                    <strong>{{gateName(row.kind)}}</strong>
                    <span :class="row.gate.status">{{row.gate.blocker === 'proposal' ? $L('待发起') : row.gate.blocker ? $L('等待条件') : statusName(row.gate.status)}}</span>
                    <UserAvatar :userid="row.gate.reviewer_id" :size="20" showName/>
                    <span v-if="row.gate.needs_reassignment" class="rejected">{{$L('需更换确认人')}}</span>
                    <Button v-if="canDecide(row.gate)" size="small" type="primary"
                            :disabled="saving || loading || (row.kind === 'solution' && !proposalReady(currentProposal))" @click="openDecision(row.kind)">
                        {{$L('记录关卡结论')}}
                    </Button>
                    <Button v-if="canConfigure" size="small" :type="row.gate.blocker === 'proposal' ? 'primary' : 'text'" :disabled="saving || loading" @click="openConfiguration(row.kind)">
                        {{row.kind === 'solution' ? solutionAction : row.gate.status === 'pending' ? $L('更换确认人') : $L('重新发起')}}
                    </Button>
                </div>
                <p v-if="row.gate.proposal_mode === 'structured' && (row.gate.blocker === 'proposal' || row.gate.status === 'rejected')" class="gate-hint">
                    <template v-if="row.gate.revision_request">{{$L('负责人需逐项回应 (*) 条退回意见，提交后由当前确认人复审。', row.gate.revision_request.count)}}</template>
                    <template v-else>{{$L('请负责人用 yeying-project 提交修订方案，提交后由原确认人审核。')}}</template>
                </p>
                <p v-else-if="row.gate.blocker" class="gate-hint">{{blockerName(row.gate.blocker)}}</p>
                <template v-if="row.kind === 'solution' && currentProposal">
                    <TaskProposal class="proposal-overview" :snapshot="currentProposal" :previous="previousSolution" @open="openSnapshot"/>
                    <Alert v-if="proposalError(currentProposal)" type="error">
                        {{proposalError(currentProposal)}}
                        <Button size="small" type="text" @click="loadProposal(currentProposal)">{{$L('重新读取')}}</Button>
                    </Alert>
                    <p v-else-if="!proposalReady(currentProposal)" role="status">{{$L('正在读取完整方案')}}</p>
                </template>
                <template v-if="!row.hasDecision">
                    <p v-if="row.gate.evidence" class="gate-evidence">{{decisionEvidence(row.kind, row.gate)}}</p>
                    <div v-if="row.gate.decided_by" class="gate-heading gate-hint-note">
                        {{$L('确认记录')}}
                        <UserAvatar :userid="row.gate.decided_by" :size="20" showName/>
                        {{row.gate.decided_at}}
                    </div>
                </template>
                <div v-if="row.history.length" class="gate-timeline">
                    <strong>{{$L('评审时间线')}}</strong>
                    <div v-for="item in row.history" :key="item.id" class="timeline-item">
                        <span class="timeline-dot" :class="item.action"></span>
                        <div class="timeline-content">
                            <div class="timeline-heading">
                                <strong>{{historyTitle(item)}}</strong>
                                <time :datetime="item.created_at">{{localTime(item.created_at)}}</time>
                                <span v-if="item.wait" class="timeline-wait">{{waitLabel(item.wait)}}</span>
                            </div>
                            <div class="timeline-people">
                                <span v-if="item.action === 'submitted'">{{$L('提交人')}} <UserAvatar :userid="item.actor_id" :size="18" showName/></span>
                                <span v-if="item.reviewer_id && (item.action !== 'decision' || item.reviewer_id !== item.decided_by)">{{$L('确认人')}} <UserAvatar :userid="item.reviewer_id" :size="18" showName/></span>
                                <span v-if="item.action === 'decision' && item.decided_by">{{$L('决定人')}} <UserAvatar :userid="item.decided_by" :size="18" showName/></span>
                                <span v-if="item.proposal_version" class="timeline-version">{{$L('方案版本')}} {{proposalVersion(item.proposal_snapshot)}}</span>
                            </div>
                            <p v-if="item.evidence" class="timeline-evidence">{{decisionEvidence(row.kind, item)}}</p>
                            <p v-if="item.legacy" class="timeline-legacy">{{$L('该历史记录没有保存方案快照，无法还原当时的方案内容。')}}</p>
                            <Button v-if="item.proposal_snapshot" size="small" type="text" @click="openSnapshot(item.proposal_snapshot)">{{$L('查看该版本方案')}}</Button>
                        </div>
                    </div>
                </div>
            </div>
            <p v-if="historyLoading" class="gate-hint" role="status">{{$L('正在加载评审历史')}}</p>
            <Alert v-else-if="historyError" type="warning">
                {{historyError}}
                <Button type="text" size="small" @click="loadHistory">{{$L('重新读取')}}</Button>
            </Alert>
            <Button v-if="canConfigure && !review" size="small" icon="md-add" @click="openConfiguration()">{{$L('配置确认关卡')}}</Button>
            <Button v-if="!review" size="small" type="text" :loading="loading" @click="refresh">{{$L('刷新')}}</Button>
        </details>
        <Modal v-model="configureVisible" :title="configurationTitle" :mask-closable="false" :closable="!saving">
            <Form label-position="top" @submit.native.prevent>
                <FormItem :label="$L('关卡类型')">
                    <strong v-if="review">{{gateName(configuration.kind)}}</strong>
                    <select v-else v-model="configuration.kind" class="ivu-input" :aria-label="$L('关卡类型')" @change="selectKind(configuration.kind)">
                        <option value="solution">{{$L('方案评审')}}</option>
                        <option value="deployment">{{$L('部署确认')}}</option>
                        <option value="acceptance">{{$L('最终验收')}}</option>
                    </select>
                </FormItem>
                <template v-if="configuration.kind === 'solution'">
                    <p v-if="previewLoading" role="status">{{$L('正在读取待提交的方案')}}</p>
                    <template v-else-if="preview">
                        <TaskProposal v-if="preview.proposal" :snapshot="resolveProposal(preview.proposal)" :previous="previewPrevious" @open="openSnapshot"/>
                        <Alert v-if="preview.proposal && preview.proposal.source === 'task_description'" type="warning">
                            {{$L('未找到任务讨论方案。本次仅提交任务标题和摘要，请先核对是否足以评审。')}}
                        </Alert>
                    </template>
                    <Button size="small" type="text" :disabled="saving || previewLoading" @click="loadPreview">{{$L('重新预览')}}</Button>
                </template>
                <FormItem :label="$L('关卡确认人')">
                    <div class="gate-heading">
                        <UserSelect ref="reviewer" v-model="configuration.reviewers" :multiple-max="1" :project-id="task.project_id" avatar-name :add-icon="false"/>
                        <Button size="small" @click="$refs.reviewer.onSelection()">{{$L('选择成员')}}</Button>
                    </div>
                </FormItem>
                <p v-if="preview && preview.reassign_only">{{$L('这里只更换确认人，方案版本和已有意见保持不变。')}}</p>
                <p v-else-if="preview && preview.proposal && preview.proposal.source === 'structured'">{{$L('重新发起后，当前通过结论将失效。确认人需要重新审核。')}}</p>
                <p v-else-if="configuration.kind === 'solution'">{{$L('发起后，确认人将审核此版本。后续讨论不会改变已提交的方案。')}}</p>
                <p v-else>{{$L('重新发起会保留历史日志，并将当前关卡设为待确认。')}}</p>
            </Form>
            <Alert v-if="saveError" type="error">
                <span>{{saveError}}</span>
                <Button type="text" size="small" @click="refresh">{{$L('重新读取')}}</Button>
            </Alert>
            <div slot="footer">
                <Button :disabled="saving" @click="configureVisible = false">{{$L('取消')}}</Button>
                <Button type="primary" :disabled="!validConfiguration" :loading="saving" @click="saveConfiguration">{{configuration.kind === 'solution' && !preview?.reassign_only ? $L('确认发起') : $L('保存')}}</Button>
            </div>
        </Modal>
        <Modal v-model="decisionVisible" :title="gateName(decision.kind) || $L('记录关卡结论')" :width="decision.proposalSnapshot?.document ? 720 : 520" :mask-closable="false" :closable="!saving">
            <div class="decision-target">
                <strong>#{{task.id}} {{task.name}}</strong>
                <p v-if="decision.taskRevision">v{{decision.taskRevision}} <span v-if="decision.pull">· PR #{{decision.pull}}</span></p>
                <p v-if="decision.environment">{{$L('部署环境')}} · {{decision.environment}}</p>
                <code v-if="decision.sha">{{decision.sha}}</code>
            </div>
            <template v-if="decision.proposalSnapshot">
                <Alert v-if="alert && historyError" type="warning">
                    {{historyError}}
                    <Button type="text" size="small" @click="loadHistory">{{$L('重新读取')}}</Button>
                </Alert>
                <TaskProposal class="proposal-review-card" :snapshot="decision.proposalSnapshot"
                              :previous="decisionPrevious" @open="openSnapshot"/>
                <div class="proposal-flow" :aria-label="$L('评审结论的影响')" role="group">
                    <span :class="{selected: decision.status === 'approved'}">{{$L('通过')}} → {{$L('解除方案关卡')}}</span>
                    <span :class="{selected: decision.status === 'rejected'}">{{$L('退回')}} → {{$L('负责人修改后重审')}}</span>
                </div>
            </template>
            <Alert v-if="decision.blocker" type="warning">{{blockerName(decision.blocker)}}</Alert>
            <Form label-position="top" @submit.native.prevent>
                <FormItem :label="$L('结论')">
                    <RadioGroup v-model="decision.status">
                        <Radio label="approved" :disabled="!decision.allowApproval">{{$L('通过')}}</Radio>
                        <Radio label="rejected">{{$L('退回')}}</Radio>
                    </RadioGroup>
                </FormItem>
                <FormItem :label="$L('结论与证据')">
                    <div v-if="canRequestResponses" class="itemized-feedback">
                        <Checkbox v-model="decision.itemized" :disabled="saving">{{$L('要求逐项回应')}}</Checkbox>
                        <span v-if="feedback" role="status">{{$L('每行一条，已填 (*) / 12 条', feedback.count)}}</span>
                    </div>
                    <textarea v-model="decision.evidence" class="ivu-input" :aria-label="$L('结论与证据')" :rows="4" :maxlength="evidenceLimit"
                           :placeholder="feedback ? $L('每行写一条意见，重提时需逐项说明处理结果和依据') : decision.status === 'rejected' ? $L('说明需要补充什么，以及再次审核的条件') : $L('填写核验结果和依据')"></textarea>
                    <p v-if="feedbackError" class="feedback-error" role="alert">{{feedbackError}}</p>
                    <p v-if="solutionReference">{{$L('通过后，系统会自动关联本轮方案。')}}</p>
                    <p v-if="decision.evidence.length > evidenceLimit" role="alert">{{$L('请将依据缩短至 (*) 字以内', evidenceLimit)}}</p>
                    <p v-if="referenceConflict" role="alert">{{$L('请移除手填的方案标识，系统会自动关联本轮方案。')}}</p>
                </FormItem>
            </Form>
            <Alert v-if="saveError" type="error">
                <span>{{saveError}}</span>
                <Button type="text" size="small" @click="refresh">{{$L('重新读取')}}</Button>
            </Alert>
            <div slot="footer">
                <Button :disabled="saving" @click="decisionVisible = false">{{$L('取消')}}</Button>
                <Button type="primary" :disabled="!validDecision" :loading="saving" @click="saveDecision">
                    {{decision.status === 'approved' ? $L('确认通过') : decision.status === 'rejected' ? $L('确认退回') : $L('提交结论')}}
                </Button>
            </div>
        </Modal>
        <Modal v-model="snapshotVisible" :title="(snapshot && snapshot.title) || $L('方案详情')" width="760" :footer-hide="true">
            <div v-if="snapshot" class="snapshot-detail">
                <Alert v-if="alert && !decisionVisible" :type="alert.state === 'revise' ? 'warning' : 'info'">
                    {{alert.state === 'revise' ? $L('请按退回意见修订后重新提交方案。') : $L('这是提醒对应的历史版本，仅供查阅。')}}
                    <p v-if="alert.return_reason" class="gate-evidence">{{$L('退回意见')}} · {{alert.return_reason}}</p>
                </Alert>
                <div class="snapshot-meta">
                    <span>{{$L('方案版本')}} {{proposalVersion(snapshot)}}</span>
                    <span>{{$L('方案来源')}} {{snapshot.source === 'structured' ? $L('结构化方案') : snapshot.source === 'lifecycle_message' ? $L('任务讨论方案') : $L('任务标题与摘要')}}</span>
                    <span v-if="snapshot.submitted_by">{{$L('提交人')}} <UserAvatar :userid="snapshot.submitted_by" :size="18" showName/></span>
                    <span v-if="snapshot.source_message_id">{{$L('来源消息')}} #{{snapshot.source_message_id}}</span>
                    <span>{{snapshot.captured_at ? localTime(snapshot.captured_at) : $L('提交前预览')}}</span>
                </div>
                <TaskProposalDocument v-if="snapshot.document" :doc="snapshot.document" full/>
                <Alert v-else-if="proposalError(snapshot)" type="error">
                    {{proposalError(snapshot)}}
                    <Button size="small" type="text" @click="loadProposal(snapshot)">{{$L('重新读取')}}</Button>
                </Alert>
                <p v-else-if="!proposalReady(snapshot)" role="status">{{$L('正在读取完整方案')}}</p>
                <div v-else-if="snapshot.content" class="markdown-body dialog-markdown" v-html="snapshotHtml"></div>
                <p v-else>{{$L('方案内容为空')}}</p>
                <details v-if="snapshot.content || snapshot.document" :key="snapshot.sha256" class="snapshot-source">
                    <summary>{{$L('查看原文与版本标识')}}</summary>
                    <code>SHA-256 · {{snapshot.sha256}}</code>
                    <pre>{{snapshot.document ? JSON.stringify(snapshot.document, null, 2) : snapshot.content}}</pre>
                </details>
            </div>
        </Modal>
    </div>
</template>

<script>
import {mapState} from "vuex";
import UserSelect from "../../../components/UserSelect.vue";
import MarkdownIt from 'markdown-it';
import TaskProposal from './TaskProposal.vue';
import TaskProposalDocument from './TaskProposalDocument.vue';
import {canRequestResponses, decisionEvidence, feedbackLines, hasSolutionReference, matchesProposal, previousReview, proposalReady, proposalText, proposalWaitLabel, solutionReference} from './proposalReview.mjs';

// Review untrusted text without enabling chat actions, inline HTML or external images.
const markdown = new MarkdownIt({html: false, breaks: true}).disable('image');
markdown.validateLink = url => /^https?:\/\//i.test(url);
markdown.renderer.rules.link_open = (tokens, index, options, env, renderer) => {
    tokens[index].attrSet('target', '_blank');
    tokens[index].attrSet('rel', 'noopener noreferrer');
    return renderer.renderToken(tokens, index, options);
};

export default {
    name: 'TaskDeliveryGates',
    components: {UserSelect, TaskProposal, TaskProposalDocument},
    props: {
        task: {type: Object, required: true},
        readonly: {type: Boolean, default: false},
        inlineDecision: Boolean,
        review: {type: Object, default: null},
        alert: {type: Object, default: null},
    },
    data() {
        return {
            loadedGates: {}, gateHistory: [], loadSequence: 0, historySequence: 0, loading: false, historyLoading: false, saving: false, saveError: '',
            configureVisible: false, decisionVisible: false, snapshotVisible: false, selectedProposal: null, proposalCache: {},
            preview: null, previewLoading: false, previewSequence: 0, historyError: '',
            configuration: {kind: 'solution', reviewers: [], revision: 0},
            decision: {kind: '', revision: 0, status: '', evidence: '', itemized: false},
        };
    },
    computed: {
        ...mapState(['userId', 'cacheProjects']),
        gates() { return this.review ? this.review.gates : this.loadedGates; },
        alertVisible() { return this.decisionVisible || this.snapshotVisible; },
        snapshot() { return this.resolveProposal(this.selectedProposal); },
        currentProposal() { return this.resolveProposal(this.gates.solution?.proposal_snapshot); },
        snapshotHtml() { return this.snapshot ? markdown.render(proposalText(this.snapshot)) : ''; },
        priorRound() {
            if (this.alert) return previousReview(this.gateHistory, this.alert.snapshot.submitted_revision || this.alert.revision);
            const gate = this.gates.solution;
            if (!gate?.proposal_snapshot) return null;
            return previousReview(this.gateHistory, gate.proposal_snapshot.submitted_revision ||
                (gate.status === 'pending' ? gate.revision : gate.revision - 1));
        },
        previousSolution() { return this.resolveRound(this.priorRound); },
        previewPrevious() {
            return this.preview?.reassign_only ? this.previousSolution
                : this.resolveRound(previousReview(this.gateHistory, this.configuration.revision + 1));
        },
        decisionPrevious() {
            return this.resolveRound(previousReview(this.gateHistory, this.decision.proposalSnapshot?.submitted_revision || this.decision.revision));
        },
        visibleProposals() {
            return [this.gates.solution?.proposal_snapshot, this.priorRound?.proposal_snapshot,
                this.preview?.proposal, this.selectedProposal].filter(item => item?.source === 'structured');
        },
        solutionAction() {
            const gate = this.gates.solution;
            if (gate?.proposal_mode === 'structured' && gate.status !== 'approved') return this.$L('更换确认人');
            if (!gate || gate.status === 'pending' && !gate.proposal_snapshot && !previousReview(this.gateHistory, gate.revision + 1)) return this.$L('发起方案评审');
            return gate.status === 'pending' && gate.proposal_snapshot ? this.$L('更新方案或确认人') : this.$L('重新发起方案评审');
        },
        configurationTitle() {
            return this.configuration.kind === 'solution' ? this.solutionAction : this.$L('配置确认关卡');
        },
        validConfiguration() {
            if (this.preview?.reassign_only && this.configuration.reviewers[0] === this.gates.solution?.reviewer_id) return false;
            if (this.preview?.proposal && !proposalReady(this.resolveProposal(this.preview.proposal))) return false;
            return this.canConfigure && !!this.configuration.reviewers[0] &&
                (this.configuration.kind !== 'solution' || (!!this.preview?.preview_id && !this.previewLoading));
        },
        rows() {
            const rows = ['solution', 'deployment', 'acceptance'].filter(kind => this.gates[kind]).map(kind => {
                const gate = this.gates[kind];
                const history = this.gateHistory.filter(item => item.kind === kind);
                const hasDecision = history.some(item => item.revision === gate.revision && item.action === 'decision');
                return {kind, gate, history, hasDecision};
            });
            const priority = row => row.gate.can_approve ? 0 : row.gate.status === 'rejected' ? 1 : 2;
            return rows.sort((a, b) => priority(a) - priority(b));
        },
        projectManager() {
            return this.cacheProjects.some(project => Number(project.id) === Number(this.task.project_id) && project.owner);
        },
        taskOwner() {
            return (this.task.task_user || []).some(user => Number(user.userid) === Number(this.userId) && Number(user.owner) === 1);
        },
        canConfigure() {
            if (this.readonly || this.task.complete_at || this.task.archived_at) return false;
            return this.review ? this.review.permissions.configure_gates : this.projectManager || this.taskOwner;
        },
        solutionReference() {
            return this.decision.status === 'approved' ? solutionReference(this.decision.proposalSnapshot) : '';
        },
        evidenceLimit() { return this.solutionReference ? 10000 - this.solutionReference.length - 2 : 10000; },
        referenceConflict() {
            return !!this.solutionReference && hasSolutionReference(this.decision.evidence);
        },
        canRequestResponses() { return canRequestResponses(this.decision); },
        feedback() { return this.canRequestResponses && this.decision.itemized ? feedbackLines(this.decision.evidence) : null; },
        feedbackError() {
            if (this.feedback?.error === 'duplicate') return this.$L('第 (*) 条意见重复，请合并或改写。', this.feedback.item);
            if (this.feedback?.error === 'length') return this.$L('第 (*) 条意见超过 500 字，请缩短。', this.feedback.item);
            return this.feedback?.error ? this.$L('请填写 1 至 12 条不同的退回意见。') : '';
        },
        validDecision() {
            if (this.readonly || this.feedbackError || !proposalReady(this.decision.proposalSnapshot)) return false;
            return !this.referenceConflict && this.decision.evidence.length <= this.evidenceLimit && this.decision.evidence.trim() && (this.decision.status === 'rejected' || (this.decision.allowApproval && this.decision.status === 'approved'));
        },
    },
    watch: {
        'decision.status'() { this.decision.itemized = false; },
        'task.id': {
            immediate: true,
            handler() {
                this.loadedGates = {};
                this.gateHistory = [];
                this.previewSequence++;
                this.preview = this.selectedProposal = null;
                this.proposalCache = {};
                this.snapshotVisible = this.previewLoading = false;
                this.configureVisible = false;
                this.decisionVisible = false;
                if (this.alert) {
                    if (this.alert.state === 'review') this.loadHistory();
                    return;
                }
                this.loadGates();
                this.loadHistory();
            },
        },
        visibleProposals: {
            immediate: true,
            handler(items) { items.forEach(item => this.loadProposal(item)); },
        },
        'task.updated_at'() { this.loadGates(); this.loadHistory(); },
        review() { this.loadHistory(); },
        alertVisible(visible) { if (this.alert && !visible) this.$emit('on-update'); },
    },
    mounted() {
        if (!this.alert) return;
        if (this.alert.state === 'review') this.openDecision('solution');
        else this.openSnapshot(this.alert.snapshot);
    },
    methods: {
        proposalReady,
        proposalKey(ref) { return ref.proposal_id + ':' + ref.sha256; },
        proposalError(ref) { return this.proposalCache[this.proposalKey(ref)]?.error; },
        resolveProposal(ref) {
            if (ref?.source !== 'structured') return ref;
            return this.proposalCache[this.proposalKey(ref)]?.detail || ref;
        },
        resolveRound(item) {
            return item ? {...item, proposal_snapshot: this.resolveProposal(item.proposal_snapshot)} : null;
        },
        async loadProposal(ref) {
            if (proposalReady(ref)) return;
            const cache = this.proposalCache;
            const key = this.proposalKey(ref);
            if (cache[key]?.detail || cache[key]?.loading) return;
            const taskId = this.task.id;
            this.$set(cache, key, {loading: true});
            try {
                const {data} = await this.$store.dispatch('call', {
                    url: 'project/gates/proposal', data: {task_id: taskId, proposal_id: ref.proposal_id},
                });
                if (cache !== this.proposalCache || this.task.id !== taskId) return;
                if (!matchesProposal(ref, data, this.task)) {
                    this.$set(cache, key, {error: this.$L('方案版本不匹配，请重新读取。')});
                    return;
                }
                this.$set(cache, key, {detail: {...ref, document: data.document,
                    itemized_feedback_available: data.itemized_feedback_available === true}});
            } catch ({msg}) {
                if (cache === this.proposalCache) this.$set(cache, key, {error: msg || this.$L('加载失败')});
            }
        },
        localTime(value) { return value ? $A.newDateString(new Date(value), 'YYYY-MM-DD HH:mm') : ''; },
        gateName(kind) {
            return {solution: this.$L('方案评审'), deployment: this.$L('部署确认'), acceptance: this.$L('最终验收')}[kind];
        },
        statusName(status) {
            return {pending: this.$L('待确认'), approved: this.$L('已通过'), rejected: this.$L('已退回')}[status];
        },
        blockerName(code) {
            return {
                target: this.$L('关联目标提交后可确认部署'),
                evidence: this.$L('待当前版本的必需证据全部通过'),
                workflow: this.$L('进入待验收后可确认'),
                proposal: this.$L('负责人发起方案评审后，确认人即可查看方案并给出结论。'),
            }[code];
        },
        proposalVersion(snapshot) { return snapshot?.proposal_version?.slice(0, 12) || this.$L('版本未知'); },
        decisionEvidence,
        waitLabel(wait) { return proposalWaitLabel(wait, this.$L); },
        historyTitle(item) {
            if (item.action === 'submitted') return this.$L('已提交评审');
            if (item.action === 'reassigned') return this.$L('已更换确认人');
            if (item.action === 'invalidated') return this.$L('评审已失效，等待重新发起');
            return item.status === 'approved' ? this.$L('评审通过') : item.status === 'rejected' ? this.$L('评审退回') : this.$L('已记录评审结论');
        },
        canDecide(gate) {
            if (this.readonly || this.task.complete_at || this.task.archived_at || gate.status !== 'pending' || gate.blocker) return false;
            const allowed = this.review ? gate.can_approve || gate.can_reject
                : this.projectManager || Number(gate.reviewer_id) === Number(this.userId);
            return allowed;
        },
        async loadGates() {
            const taskId = this.task.id;
            const sequence = ++this.loadSequence;
            if (!taskId || this.review) return;
            this.loading = true;
            try {
                const {data} = await this.$store.dispatch('call', {url: 'project/gates/lists', data: {task_id: taskId}});
                if (sequence === this.loadSequence) this.loadedGates = data || {};
            } catch ({msg}) {
                if (sequence === this.loadSequence) $A.messageError(msg);
            } finally {
                if (sequence === this.loadSequence) this.loading = false;
            }
        },
        async loadHistory() {
            const taskId = this.task.id;
            const sequence = ++this.historySequence;
            if (!taskId) return;
            this.historyLoading = true;
            this.historyError = '';
            try {
                const {data} = await this.$store.dispatch('call', {url: 'project/gates/history', data: {task_id: taskId}});
                if (sequence === this.historySequence && this.task.id === taskId) this.gateHistory = data || [];
            } catch ({msg}) {
                if (sequence === this.historySequence) {
                    this.gateHistory = [];
                    this.historyError = msg || this.$L('加载失败');
                }
            } finally {
                if (sequence === this.historySequence) this.historyLoading = false;
            }
        },
        openSnapshot(snapshot) {
            if (!snapshot) return;
            this.selectedProposal = snapshot;
            this.snapshotVisible = true;
        },
        selectKind(kind) {
            this.previewSequence++;
            this.preview = null;
            this.previewLoading = false;
            this.saveError = '';
            const gate = this.gates[kind];
            this.configuration.reviewers = gate ? [gate.reviewer_id] : [];
            this.configuration.revision = gate?.revision || 0;
            if (kind === 'solution') this.loadPreview();
        },
        async loadPreview() {
            const sequence = ++this.previewSequence;
            this.preview = null;
            this.saveError = '';
            this.previewLoading = true;
            try {
                const {data} = await this.$store.dispatch('call', {url: 'project/gates/preview', data: {task_id: this.task.id}});
                if (sequence !== this.previewSequence) return;
                if (data.revision !== this.configuration.revision) {
                    this.saveError = this.$L('关卡已更新，请刷新后重试');
                    return;
                }
                this.preview = data;
            } catch ({msg}) {
                if (sequence === this.previewSequence) this.saveError = msg || this.$L('加载失败');
            } finally {
                if (sequence === this.previewSequence) this.previewLoading = false;
            }
        },
        openConfiguration(kind = 'solution') {
            this.saveError = '';
            this.configuration.kind = kind;
            this.selectKind(kind);
            this.configureVisible = true;
        },
        openDecision(kind) {
            const gate = this.alert || this.gates[kind];
            const snapshot = this.alert ? this.alert.snapshot : this.currentProposal;
            if (kind === 'solution' && !proposalReady(snapshot)) return;
            this.saveError = '';
            this.decision = {
                kind, revision: gate.revision, status: gate.can_approve === false ? 'rejected' : '', evidence: '', itemized: false,
                allowApproval: gate.can_approve !== false, blocker: gate.blocker,
                proposalSnapshot: kind === 'solution' ? snapshot : null,
                taskRevision: this.review?.revision, sha: this.review?.head_sha, pull: this.review?.pull_number,
                environment: kind === 'deployment' ? this.review?.environment : null,
            };
            this.decisionVisible = true;
        },
        saveConfiguration() {
            if (!this.validConfiguration) return;
            return this.save('save', {
                kind: this.configuration.kind,
                revision: this.configuration.revision,
                reviewer_id: this.configuration.reviewers[0],
                ...(this.configuration.kind === 'solution' ? {preview_id: this.preview.preview_id} : {}),
            });
        },
        saveDecision() {
            if (!this.validDecision) return;
            const {kind, revision, status, evidence, proposalSnapshot} = this.decision;
            const reference = this.solutionReference ? '\n\n' + this.solutionReference : '';
            const binding = proposalSnapshot?.source === 'structured'
                ? {proposal_id: proposalSnapshot.proposal_id, proposal_sha256: proposalSnapshot.sha256} : {};
            if (this.feedback) binding.feedback_mode = 'lines';
            return this.save('decide', {kind, revision, status, evidence: evidence.trim() + reference, ...binding});
        },
        refresh() {
            this.decisionVisible = this.configureVisible = false;
            if (this.alert) return;
            if (this.review) this.$emit('on-update');
            else this.loadGates();
            this.loadHistory();
        },
        async save(action, payload) {
            if (this.saving || this.readonly) return;
            const taskId = this.task.id;
            this.saving = true;
            this.saveError = '';
            try {
                const {data, msg} = await this.$store.dispatch('call', {
                    url: `project/gates/${action}`, method: 'post', data: {...payload, task_id: taskId},
                });
                if (this.task.id !== taskId) return;
                this.loadSequence++;
                this.loading = false;
                this.loadedGates = data;
                this.configureVisible = false;
                this.decisionVisible = false;
                if (payload.feedback_mode && !data.solution?.revision_request) {
                    $A.messageWarning('已退回，但服务未确认逐项回应要求，请核对关卡记录。');
                } else if (action !== 'decide' || !this.inlineDecision) {
                    $A.messageSuccess(msg);
                }
                if (this.alert) return;
                if (this.review) {
                    // Only a confirmed write can start the next-review flow. Keep evidence local to this form.
                    this.$emit('on-update', action === 'decide' ? {taskId, kind: payload.kind, status: payload.status} : null);
                } else {
                    await this.loadHistory();
                    this.$emit('on-update');
                }
            } catch ({msg}) {
                if (this.task.id === taskId) {
                    if (action === 'save') this.preview = null;
                    this.saveError = msg || this.$L('保存失败');
                }
            } finally {
                this.saving = false;
            }
        },
    },
};
</script>

<style scoped>
textarea.ivu-input { height: auto; resize: vertical; }
.itemized-feedback { display: flex; flex-wrap: wrap; gap: 0 8px; justify-content: space-between; align-items: baseline; }
.itemized-feedback span { font-size: 12px; font-variant-numeric: tabular-nums; }
.feedback-error { color: #ab3826; line-height: 1.6; margin-top: 4px; }
body.dark-mode-reverse .feedback-error { color: #ffae9a; }
.task-delivery-gates { margin: 12px 0; overflow-wrap: anywhere; }
summary { cursor: pointer; font-weight: 600; padding: 4px 0; }
.gate-row { padding: 8px 0; border-top: 1px solid rgba(128,128,128,.18); }
.gate-heading { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 10px; }
.gate-hint-note { font-size: 12px; opacity: .9; }
.gate-heading .approved { color: #178055; }
.gate-heading .rejected { color: #bb3929; }
.gate-heading .pending, .gate-hint { color: #82600f; }
.gate-hint { margin-top: 4px; font-size: 12px; }
.gate-evidence, .decision-target { white-space: pre-wrap; overflow-wrap: anywhere; }
.gate-evidence { margin: 6px 0; }
.decision-target { margin-bottom: 12px; }
.proposal-flow { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 14px; }
.proposal-flow span { flex: 1 1 170px; border: 1px solid rgba(128,128,128,.25); border-radius: 6px; padding: 6px 10px; text-align: center; }
.proposal-flow .selected { border-color: currentColor; font-weight: 600; }
.snapshot-detail { overflow-wrap: anywhere; }
.snapshot-detail pre { white-space: pre-wrap; max-height: 45vh; overflow: auto; }
.snapshot-detail details { margin-top: 16px; }
.gate-timeline { margin-top: 14px; padding-top: 10px; border-top: 1px solid rgba(128,128,128,.18); }
.timeline-item { position: relative; display: flex; gap: 10px; padding: 10px 0 4px; }
.timeline-item:not(:last-child)::before { content: ''; position: absolute; top: 24px; bottom: -15px; left: 7px; border-left: 1px solid rgba(128,128,128,.35); }
.timeline-dot { flex: 0 0 9px; height: 9px; margin: 5px 0 0 3px; border-radius: 50%; background: #8b8b8b; }
.timeline-dot.decision { background: #2879c7; }
.timeline-dot.invalidated { background: #bb3929; }
.timeline-content { min-width: 0; flex: 1; }
.timeline-heading, .timeline-people { display: flex; align-items: center; flex-wrap: wrap; gap: 5px 12px; }
.timeline-heading time, .timeline-version { font-size: 12px; opacity: .7; }
.timeline-wait { font-size: 12px; font-variant-numeric: tabular-nums; }
.timeline-people { margin-top: 4px; font-size: 12px; }
.timeline-people > span { display: inline-flex; align-items: center; gap: 4px; max-width: 100%; }
.timeline-evidence { margin: 4px 0; white-space: pre-wrap; overflow-wrap: anywhere; }
.timeline-legacy { margin: 4px 0; color: #82600f; font-size: 12px; }
.snapshot-meta { font-size: 12px; opacity: .8; display: flex; flex-wrap: wrap; gap: 6px 16px; margin-bottom: 12px; }
</style>
