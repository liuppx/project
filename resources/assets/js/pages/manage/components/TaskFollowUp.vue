<template>
    <section v-if="current || canSet || suggestion || review.waiting_reason || review.review_at" class="task-follow-up">
        <div v-if="current" class="follow-current">
            <header>
                <strong>{{$L('待跟进')}}</strong>
                <UserAvatar :userid="current.owner_id" :size="20" showName/>
                <time :datetime="current.review_at" :class="{overdue: current.overdue}">
                    {{current.overdue ? $L('复查已逾期') : $L('复查时间')}} · {{localTime(current.review_at)}}
                </time>
            </header>
            <p v-if="current.stale" class="overdue">{{$L('任务版本已变化，请复核这条跟进。')}}</p>
            <dl>
                <dt>{{$L('原因')}}</dt><dd>{{current.reason}}</dd>
                <dt>{{$L('下一步')}}</dt><dd>{{current.next_action}}</dd>
                <dt>{{$L('恢复条件')}}</dt><dd>{{current.resume_when}}</dd>
            </dl>
        </div>
        <div v-if="suggestion" class="suggestion">
            <span>{{$L('下一步')}}</span>
            <UserAvatar v-for="id in review.next_step.owner_ids" :key="id" :userid="id" :size="20" showName/>
            <strong>{{suggestion}}</strong>
        </div>
        <p v-if="waitingReason && (!current || current.reason !== waitingReason)" class="waiting-reason">{{waitingReason}}</p>
        <time v-if="!current && review.review_at" :datetime="review.review_at">{{$L('复查时间')}} · {{localTime(review.review_at)}}</time>
        <div v-if="canResolve || canSet" class="follow-actions">
            <Button v-if="canResolve" size="small" @click="open('resolve')">{{$L('记录处理结果')}}</Button>
            <Button v-if="canSet" size="small" type="text" @click="open('set')">{{current ? $L('编辑跟进') : $L('安排跟进')}}</Button>
        </div>
        <div>
            <Modal v-model="visible" :title="form.action === 'resolve' ? $L('记录处理结果') : $L('安排跟进')" :mask-closable="false" :closable="!saving">
                <Form class="follow-form" label-position="top" @submit.native.prevent>
                    <template v-if="form.action === 'set'">
                        <FormItem :label="$L('跟进人')">
                            <div class="follow-actions">
                                <UserSelect ref="owner" v-model="owners" :multiple-max="1" :project-id="review.project_id" avatar-name :add-icon="false"/>
                                <Button size="small" @click="$refs.owner.onSelection()">{{$L('选择成员')}}</Button>
                                <Button v-if="owners[0] !== userId" size="small" type="text" @click="owners = [userId]">{{$L('指派给我')}}</Button>
                            </div>
                        </FormItem>
                        <FormItem :label="$L('跟进原因')">
                            <textarea v-model="form.reason" class="ivu-input" :aria-label="$L('跟进原因')" :rows="2" :maxlength="500" :placeholder="$L('说明当前卡在哪里')"></textarea>
                        </FormItem>
                        <FormItem :label="$L('下一步')">
                            <input v-model="form.next_action" class="ivu-input" :aria-label="$L('下一步')" :maxlength="500" :placeholder="$L('写明跟进人要做的事')"/>
                        </FormItem>
                        <FormItem :label="$L('恢复条件')">
                            <input v-model="form.resume_when" class="ivu-input" :aria-label="$L('恢复条件')" :maxlength="500" :placeholder="$L('出现什么结果后可以继续')"/>
                        </FormItem>
                        <FormItem :label="$L('复查时间（本地时间）')">
                            <input v-model="reviewTime" class="ivu-input" type="datetime-local" :aria-label="$L('复查时间（本地时间）')"/>
                            <span v-if="reviewTime && !validTime" class="overdue">{{$L('请选择晚于当前时间的复查时间')}}</span>
                        </FormItem>
                    </template>
                    <FormItem v-else :label="$L('处理结果')">
                        <p v-if="current">{{current.next_action}}</p>
                        <textarea v-model="form.result" class="ivu-input" :aria-label="$L('处理结果')" :rows="3" :maxlength="500" :placeholder="$L('说明处理结果和核验依据')"></textarea>
                    </FormItem>
                    <p>{{$L('跟进只记录待办，不会改变任务状态、恢复自动化或通过审核。')}}</p>
                    <Alert v-if="error" type="error">
                        <span>{{error}}</span>
                        <Button type="text" size="small" @click="refresh">{{$L('重新读取')}}</Button>
                    </Alert>
                </Form>
                <div slot="footer">
                    <Button :disabled="saving" @click="visible = false">{{$L('取消')}}</Button>
                    <Button type="primary" :disabled="!valid" :loading="saving" @click="save">
                        {{form.action === 'resolve' ? $L('结束跟进') : $L('保存跟进')}}
                    </Button>
                </div>
            </Modal>
        </div>
    </section>
</template>
<script>
import {mapState} from 'vuex';
import UserSelect from '../../../components/UserSelect.vue';

export default {
    name: 'TaskFollowUp',
    components: {UserSelect},
    props: {review: {type: Object, required: true}, readonly: Boolean},
    data() {
        return {
            visible: false, saving: false, error: '', version: null, revision: null,
            owners: [], reviewTime: '', form: {action: 'set', reason: '', next_action: '', resume_when: '', result: ''},
        };
    },
    computed: {
        ...mapState(['userId']),
        current() { return this.review.follow_up; },
        waitingReason() {
            if (this.review.github_sync?.failure_code && this.review.waiting_source === 'github') return '';
            return this.review.waiting_reason;
        },
        suggestion() {
            return {
                reassign: this.$L('跟进人已无法查看任务，请重新指派'),
                reassign_reviewer: this.$L('请更换无法查看任务的确认人'),
                submit_solution: this.$L('核对方案内容，选择确认人并发起评审'),
                check_pause: this.$L('核对暂停原因，确认可以继续后再恢复'),
                revise: this.$L('按退回意见补充依据后重新发起'),
                sync_github: this.$L('检查 GitHub 集成并重新核验'),
                check_evidence: this.review.evidence.ci?.facts?.missing_count ? this.$L('核对当前提交是否已触发全部必需检查') : this.$L('检查失败报告并补充当前版本的证据'),
                unblock: this.$L('明确阻塞原因、跟进人和恢复条件'),
                check_run: this.$L('核对执行报告和剩余额度，再决定是否重试'),
                link_target: this.$L('核对执行报告，关联 PR 和目标提交'),
                verify_delivery: this.$L('核对当前提交尚未通过的必需证据'),
                prepare_acceptance: this.$L('对照验收条件检查成果，确认后推进到待验收'),
                check_waiting: this.$L('确认当前等待事项和复查时间'),
            }[this.review.next_step?.action];
        },
        canSet() { return !this.readonly && this.review.permissions.set_follow_up; },
        canResolve() { return !this.readonly && this.review.permissions.resolve_follow_up; },
        validTime() { return new Date(this.reviewTime).getTime() > Date.now(); },
        valid() {
            if (this.form.action === 'resolve') return this.canResolve && !!this.form.result.trim();
            return this.canSet && Number(this.owners[0]) > 0 && this.validTime
                && [this.form.reason, this.form.next_action, this.form.resume_when].every(text => !!text.trim());
        },
    },
    watch: {'review.task_id'() { this.visible = false; }},
    methods: {
        localTime(value) { return $A.newDateString(new Date(value), 'YYYY-MM-DD HH:mm'); },
        open(action) {
            const active = this.current;
            this.version = this.review.follow_up_version;
            this.revision = this.review.revision;
            this.error = '';
            this.owners = [active?.owner_id || this.userId];
            const due = new Date(this.review.review_at || Date.now() + 3600000);
            this.reviewTime = new Date(due.getTime() - due.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
            this.form = action === 'resolve' ? {action, result: ''} : {
                action, reason: active?.reason || (this.review.waiting_reason || '').slice(0, 500),
                next_action: active?.next_action || '', resume_when: active?.resume_when || '',
            };
            this.visible = true;
        },
        refresh() {
            this.visible = false;
            this.$emit('on-update');
        },
        async save() {
            if (!this.valid || this.saving) return;
            if (this.form.action === 'set' && new Date(this.reviewTime).getTime() <= Date.now()) {
                this.error = this.$L('请选择晚于当前时间的复查时间');
                return;
            }
            const taskId = this.review.task_id;
            const change = {...this.form};
            if (change.action === 'set') {
                change.owner_id = Number(this.owners[0]);
                change.review_at = new Date(this.reviewTime).toISOString();
            }
            this.saving = true;
            this.error = '';
            try {
                const {msg} = await this.$store.dispatch('call', {
                    url: 'project/execution/followup', method: 'post',
                    data: {task_id: taskId, revision: this.revision, follow_up_version: this.version, change},
                });
                if (this.review.task_id !== taskId) return;
                this.visible = false;
                $A.messageSuccess(msg);
                this.$emit('on-update');
            } catch ({msg}) {
                if (this.review.task_id === taskId) this.error = msg || this.$L('保存失败');
            } finally {
                this.saving = false;
            }
        },
    },
};
</script>
<style scoped>
textarea.ivu-input { height: auto; resize: vertical; }
.task-follow-up { margin: 8px 0; }
.follow-current { padding: 8px 12px; border-left: 3px solid #d99018; background: rgba(217,144,24,.06); }
.suggestion { margin: 6px 0; }
.follow-actions, header, .suggestion { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 10px; }
.follow-actions { margin: 6px 0; }
.follow-form .ivu-form-item { margin-bottom: 12px; }
.follow-form p, dd, .waiting-reason { overflow-wrap: anywhere; white-space: pre-wrap; }
dl { display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: 3px 12px; margin: 6px 0; }
dd { margin: 0; }
dt, time { opacity: .85; }
.overdue { font-weight: 600; color: #bd392a; }
</style>
