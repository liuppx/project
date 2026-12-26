<template>
    <div class="task-delivery-gates">
        <details :open="!!review">
            <summary>{{$L('确认关卡')}}</summary>
            <p v-if="!rows.length">{{$L('按任务风险配置方案评审、部署确认或最终验收。')}}</p>
            <div v-for="row in rows" :key="row.kind" class="gate-row">
                <div class="gate-heading">
                    <strong>{{gateName(row.kind)}}</strong>
                    <span :class="row.gate.status">{{row.gate.blocker ? $L('等待条件') : statusName(row.gate.status)}}</span>
                    <UserAvatar :userid="row.gate.reviewer_id" :size="20" showName/>
                    <span v-if="row.gate.needs_reassignment" class="rejected">{{$L('需更换确认人')}}</span>
                    <Button v-if="canDecide(row.gate)" size="small" type="primary"
                            :disabled="saving || loading" @click="openDecision(row.kind)">
                        {{$L('记录关卡结论')}}
                    </Button>
                    <Button v-if="canConfigure" size="small" type="text" :disabled="saving || loading" @click="openConfiguration(row.kind)">
                        {{row.gate.status === 'pending' ? $L('更换确认人') : $L('重新发起')}}
                    </Button>
                </div>
                <p v-if="row.gate.blocker" class="gate-hint">{{blockerName(row.gate.blocker)}}</p>
                <p v-if="row.gate.evidence" class="gate-evidence">{{row.gate.evidence}}</p>
                <div v-if="row.gate.decided_by" class="gate-heading gate-hint-note">
                    {{$L('确认记录')}}
                    <UserAvatar :userid="row.gate.decided_by" :size="20" showName/>
                    {{row.gate.decided_at}}
                </div>
            </div>
            <Button v-if="canConfigure && !review" size="small" icon="md-add" @click="openConfiguration()">{{$L('配置确认关卡')}}</Button>
            <Button v-if="!review" size="small" type="text" :loading="loading" @click="loadGates">{{$L('刷新')}}</Button>
        </details>
        <Modal v-model="configureVisible" :title="$L('配置确认关卡')" :mask-closable="false" :closable="!saving">
            <Form label-position="top" @submit.native.prevent>
                <FormItem :label="$L('关卡类型')">
                    <strong v-if="review">{{gateName(configuration.kind)}}</strong>
                    <select v-else v-model="configuration.kind" class="ivu-input" :aria-label="$L('关卡类型')" @change="selectKind(configuration.kind)">
                        <option value="solution">{{$L('方案评审')}}</option>
                        <option value="deployment">{{$L('部署确认')}}</option>
                        <option value="acceptance">{{$L('最终验收')}}</option>
                    </select>
                </FormItem>
                <FormItem :label="$L('关卡确认人')">
                    <div class="gate-heading">
                        <UserSelect ref="reviewer" v-model="configuration.reviewers" :multiple-max="1" :project-id="task.project_id" avatar-name :add-icon="false"/>
                        <Button size="small" @click="$refs.reviewer.onSelection()">{{$L('选择成员')}}</Button>
                    </div>
                </FormItem>
                <p>{{$L('重新发起会保留历史日志，并将当前关卡设为待确认。')}}</p>
            </Form>
            <Alert v-if="saveError" type="error">
                <span>{{saveError}}</span>
                <Button type="text" size="small" @click="refresh">{{$L('重新读取')}}</Button>
            </Alert>
            <div slot="footer">
                <Button :disabled="saving" @click="configureVisible = false">{{$L('取消')}}</Button>
                <Button type="primary" :disabled="!configuration.reviewers[0]" :loading="saving" @click="saveConfiguration">{{$L('保存')}}</Button>
            </div>
        </Modal>
        <Modal v-model="decisionVisible" :title="gateName(decision.kind) || $L('记录关卡结论')" :mask-closable="false" :closable="!saving">
            <div class="decision-target">
                <strong>#{{task.id}} {{task.name}}</strong>
                <p v-if="decision.taskRevision">v{{decision.taskRevision}} <span v-if="decision.pull">· PR #{{decision.pull}}</span></p>
                <p v-if="decision.environment">{{$L('部署环境')}} · {{decision.environment}}</p>
                <code v-if="decision.sha">{{decision.sha}}</code>
            </div>
            <Alert v-if="decision.blocker" type="warning">{{blockerName(decision.blocker)}}</Alert>
            <Form label-position="top" @submit.native.prevent>
                <FormItem :label="$L('结论')">
                    <RadioGroup v-model="decision.status">
                        <Radio label="approved" :disabled="!decision.allowApproval">{{$L('通过')}}</Radio>
                        <Radio label="rejected">{{$L('退回')}}</Radio>
                    </RadioGroup>
                </FormItem>
                <FormItem :label="$L('结论与证据')">
                    <textarea v-model="decision.evidence" class="ivu-input" :aria-label="$L('结论与证据')" :rows="4" :maxlength="10000"
                           :placeholder="decision.status === 'rejected' ? $L('说明需要补充什么，以及再次审核的条件') : $L('填写核验结果和依据')"></textarea>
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
    </div>
</template>

<script>
import {mapState} from "vuex";
import UserSelect from "../../../components/UserSelect.vue";

export default {
    name: 'TaskDeliveryGates',
    components: {UserSelect},
    props: {
        task: {type: Object, required: true},
        readonly: {type: Boolean, default: false},
        review: {type: Object, default: null},
    },
    data() {
        return {
            loadedGates: {}, loadSequence: 0, loading: false, saving: false, saveError: '',
            configureVisible: false, decisionVisible: false,
            configuration: {kind: 'solution', reviewers: [], revision: 0},
            decision: {kind: '', revision: 0, status: '', evidence: ''},
        };
    },
    computed: {
        ...mapState(['userId', 'cacheProjects']),
        gates() { return this.review ? this.review.gates : this.loadedGates; },
        rows() {
            const rows = ['solution', 'deployment', 'acceptance'].filter(kind => this.gates[kind]).map(kind => ({kind, gate: this.gates[kind]}));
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
        validDecision() {
            return this.decision.evidence.trim() && (this.decision.status === 'rejected' || (this.decision.allowApproval && this.decision.status === 'approved'));
        },
    },
    watch: {
        'task.id': {
            immediate: true,
            handler() {
                this.loadedGates = {};
                this.configureVisible = false;
                this.decisionVisible = false;
                this.loadGates();
            },
        },
        'task.updated_at'() { this.loadGates(); },
    },
    methods: {
        gateName(kind) {
            return {solution: this.$L('方案评审'), deployment: this.$L('部署确认'), acceptance: this.$L('最终验收')}[kind];
        },
        statusName(status) {
            return {pending: this.$L('待确认'), approved: this.$L('已通过'), rejected: this.$L('已退回')}[status];
        },
        blockerName(code) {
            return {target: this.$L('关联目标提交后可确认部署'), evidence: this.$L('待当前版本的必需证据全部通过'), workflow: this.$L('进入待验收后可确认')}[code];
        },
        canDecide(gate) {
            if (this.readonly || this.task.complete_at || this.task.archived_at || gate.status !== 'pending') return false;
            return this.review ? !gate.blocker && (gate.can_approve || gate.can_reject) : this.projectManager || Number(gate.reviewer_id) === Number(this.userId);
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
        selectKind(kind) {
            const gate = this.gates[kind];
            this.configuration.reviewers = gate ? [gate.reviewer_id] : [];
            this.configuration.revision = gate?.revision || 0;
        },
        openConfiguration(kind = 'solution') {
            this.saveError = '';
            this.configuration.kind = kind;
            this.selectKind(kind);
            this.configureVisible = true;
        },
        openDecision(kind) {
            const gate = this.gates[kind];
            this.saveError = '';
            this.decision = {
                kind, revision: gate.revision, status: gate.can_approve === false ? 'rejected' : '', evidence: '',
                allowApproval: gate.can_approve !== false, blocker: gate.blocker,
                taskRevision: this.review?.revision, sha: this.review?.head_sha, pull: this.review?.pull_number,
                environment: kind === 'deployment' ? this.review?.environment : null,
            };
            this.decisionVisible = true;
        },
        saveConfiguration() {
            if (!this.canConfigure || !this.configuration.reviewers[0]) return;
            return this.save('save', {
                kind: this.configuration.kind,
                revision: this.configuration.revision,
                reviewer_id: this.configuration.reviewers[0],
            });
        },
        saveDecision() {
            if (!this.validDecision) return;
            const {kind, revision, status, evidence} = this.decision;
            return this.save('decide', {kind, revision, status, evidence: evidence.trim()});
        },
        refresh() {
            this.decisionVisible = this.configureVisible = false;
            if (this.review) this.$emit('on-update');
            else this.loadGates();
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
                $A.messageSuccess(msg);
                this.$emit('on-update');
            } catch ({msg}) {
                if (this.task.id === taskId) this.saveError = msg || this.$L('保存失败');
            } finally {
                this.saving = false;
            }
        },
    },
};
</script>

<style scoped>
textarea.ivu-input { height: auto; resize: vertical; }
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
</style>
