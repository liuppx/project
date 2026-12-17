<template>
    <div class="task-delivery-gates">
        <Collapse v-model="expanded">
            <Panel name="gates">
                {{$L('确认关卡')}}
                <div slot="content">
                    <p v-if="Object.keys(gates).length === 0">{{$L('按任务风险配置方案评审、部署确认或最终验收。')}}</p>
                    <div v-for="(gate, kind) in gates" :key="kind" class="gate-row">
                        <strong>{{gateName(kind)}}</strong>
                        <span>{{statusName(gate.status)}}</span>
                        <UserAvatar :userid="gate.reviewer_id" :size="22" showName/>
                        <p v-if="gate.evidence" class="gate-evidence">{{gate.evidence}}</p>
                        <p v-if="gate.decided_by">
                            {{$L('确认记录')}}
                            <UserAvatar :userid="gate.decided_by" :size="20" showName/>
                            {{gate.decided_at}}
                        </p>
                        <Button v-if="canDecide(gate)" size="small" @click="openDecision(kind)">{{$L('记录关卡结论')}}</Button>
                        <Button v-if="canConfigure || (managed && !readonly && !task.complete_at && gate.status === 'rejected' && (projectManager || Number(gate.reviewer_id) === Number(userId)))" size="small" type="text" @click="openConfiguration(kind)">{{$L('重新发起')}}</Button>
                    </div>
                    <Button v-if="canConfigure" size="small" icon="md-add" @click="openConfiguration()">{{$L('配置确认关卡')}}</Button>
                    <Button size="small" type="text" :loading="loading" @click="loadGates">{{$L('刷新')}}</Button>
                </div>
            </Panel>
        </Collapse>
        <Modal v-model="configureVisible" :title="$L('配置确认关卡')" :mask-closable="false">
            <Form label-position="top" @submit.native.prevent>
                <FormItem :label="$L('关卡类型')">
                    <Select v-model="configuration.kind" @on-change="selectKind">
                        <Option value="solution">{{$L('方案评审')}}</Option>
                        <Option value="deployment">{{$L('部署确认')}}</Option>
                        <Option value="acceptance">{{$L('最终验收')}}</Option>
                    </Select>
                </FormItem>
                <FormItem :label="$L('关卡确认人')">
                    <UserSelect v-model="configuration.reviewers" :multiple-max="1" :project-id="task.project_id"/>
                </FormItem>
                <p>{{$L('重新发起会保留历史日志，并将当前关卡设为待确认。')}}</p>
            </Form>
            <div slot="footer">
                <Button @click="configureVisible = false">{{$L('取消')}}</Button>
                <Button type="primary" :loading="saving" @click="saveConfiguration">{{$L('保存')}}</Button>
            </div>
        </Modal>
        <Modal v-model="decisionVisible" :title="$L('记录关卡结论')" :mask-closable="false">
            <Form label-position="top" @submit.native.prevent>
                <FormItem :label="$L('结论')">
                    <RadioGroup v-model="decision.status">
                        <Radio label="approved">{{$L('通过')}}</Radio>
                        <Radio label="rejected">{{$L('退回')}}</Radio>
                    </RadioGroup>
                </FormItem>
                <FormItem :label="$L('结论与证据')">
                    <Input v-model="decision.evidence" type="textarea" :rows="5" :maxlength="10000"/>
                </FormItem>
            </Form>
            <div slot="footer">
                <Button @click="decisionVisible = false">{{$L('取消')}}</Button>
                <Button type="primary" :loading="saving" @click="saveDecision">{{$L('保存')}}</Button>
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
        managed: {type: Boolean, default: false},
    },
    data() {
        return {
            gates: {},
            expanded: [],
            loading: false,
            saving: false,
            configureVisible: false,
            decisionVisible: false,
            configuration: {kind: 'solution', reviewers: [], revision: 0},
            decision: {kind: '', revision: 0, status: 'approved', evidence: ''},
        };
    },
    computed: {
        ...mapState(['userId', 'cacheProjects']),
        projectManager() {
            return !!this.cacheProjects.find(project => Number(project.id) === Number(this.task.project_id) && project.owner);
        },
        taskOwner() {
            return (this.task.task_user || []).some(user => Number(user.userid) === Number(this.userId) && Number(user.owner) === 1);
        },
        canConfigure() {
            return !this.managed && !this.readonly && !this.task.complete_at && (this.projectManager || this.taskOwner);
        },
    },
    watch: {
        'task.id': {
            immediate: true,
            handler() {
                this.gates = {};
                this.configureVisible = false;
                this.decisionVisible = false;
                this.loadGates();
            },
        },
        'task.updated_at'() {
            this.loadGates();
        },
    },
    methods: {
        gateName(kind) {
            return {solution: this.$L('方案评审'), deployment: this.$L('部署确认'), acceptance: this.$L('最终验收')}[kind];
        },
        statusName(status) {
            return {pending: this.$L('待确认'), approved: this.$L('已通过'), rejected: this.$L('已退回')}[status];
        },
        canDecide(gate) {
            return !this.readonly && gate.status === 'pending'
                && (this.projectManager || Number(gate.reviewer_id) === Number(this.userId));
        },
        async loadGates() {
            const taskId = this.task.id;
            if (!taskId) return;
            this.loading = true;
            try {
                const {data} = await this.$store.dispatch('call', {url: 'project/gates/lists', data: {task_id: taskId}});
                if (this.task.id === taskId) this.gates = data || {};
            } catch ({msg}) {
                $A.messageError(msg);
            } finally {
                this.loading = false;
            }
        },
        selectKind(kind) {
            const gate = this.gates[kind];
            this.configuration.reviewers = gate ? [gate.reviewer_id] : [];
            this.configuration.revision = gate?.revision || 0;
        },
        openConfiguration(kind = 'solution') {
            this.configuration.kind = kind;
            this.selectKind(kind);
            this.configureVisible = true;
        },
        openDecision(kind) {
            this.decision = {kind, revision: this.gates[kind].revision, status: 'approved', evidence: ''};
            this.decisionVisible = true;
        },
        async saveConfiguration() {
            await this.save('save', {
                kind: this.configuration.kind,
                revision: this.configuration.revision,
                reviewer_id: this.configuration.reviewers[0] || 0,
            });
        },
        async saveDecision() {
            await this.save('decide', this.decision);
        },
        async save(action, payload) {
            const taskId = this.task.id;
            this.saving = true;
            try {
                const {data} = await this.$store.dispatch('call', {
                    url: `project/gates/${action}`,
                    method: 'post',
                    data: {...payload, task_id: taskId},
                });
                if (this.task.id !== taskId) return;
                this.gates = data;
                this.configureVisible = false;
                this.decisionVisible = false;
                this.$emit('on-update');
            } catch ({msg}) {
                $A.modalError(msg);
            } finally {
                this.saving = false;
            }
        },
    },
};
</script>

<style scoped>
.task-delivery-gates {
    margin: 12px 0;
}
.gate-row {
    margin-bottom: 12px;
}
.gate-row > span {
    margin: 0 8px;
}
.gate-evidence {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}
</style>
