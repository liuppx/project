<template>
    <article class="proposal-alert" :data-state="card && card.state" @click.stop>
        <template v-if="card">
            <header>
                <strong>{{label}}</strong>
                <span>{{$L('方案版本')}} {{card.proposal_version.slice(0, 12)}}</span>
            </header>
            <h4>#{{card.task_id}} {{card.title}}</h4>
            <p v-if="card.return_reason"><b>{{$L('退回意见')}}</b> {{card.return_reason}}</p>
            <template v-else>
                <p v-if="card.revision_note"><b>{{$L('本轮回应')}}</b> {{card.revision_note}}</p>
                <p v-if="card.decision_point"><b>{{$L('请确认')}}</b> {{card.decision_point}}</p>
                <p v-else-if="card.summary">{{card.summary}}</p>
            </template>
            <footer>
                <Button size="small" :type="active ? 'primary' : 'default'" :loading="loading" @click="load(true)">
                    {{card.state === 'review' ? $L('查看并评审') : card.state === 'revise' ? $L('查看退回详情') : $L('查看该版本方案')}}
                </Button>
                <Button size="small" type="text" @click="$store.dispatch('openTask', {id: card.task_id})">{{$L('打开任务')}}</Button>
            </footer>
        </template>
        <p v-else-if="loading" role="status">{{$L('正在读取方案提醒')}}</p>
        <div v-else role="status">
            {{error || $L('方案已不可用或你已无权查看。')}}
            <Button type="text" size="small" @click="load()">{{$L('重新读取')}}</Button>
        </div>
        <TaskDeliveryGates v-if="opened" :task="{id: opened.task_id, project_id: opened.project_id, name: opened.title}"
                           :alert="opened" :readonly="opened.state !== 'review'" @on-update="close"/>
    </article>
</template>

<script>
import {readProposalAlert} from '../../proposalAlerts.mjs';
import TaskDeliveryGates from '../../TaskDeliveryGates.vue';

export default {
    name: 'ProposalAlert',
    components: {TaskDeliveryGates},
    props: {msgId: [Number, String], dialogId: [Number, String]},
    data() {
        return {card: null, opened: null, loading: false, error: '', sequence: 0};
    },
    computed: {
        userId() { return this.$store.state.userId; },
        windowActive() { return this.$store.state.windowActive; },
        latestMessage() {
            return this.$store.state.cacheDialogs.find(dialog => dialog.id === this.dialogId)?.last_msg?.id;
        },
        active() { return ['review', 'revise'].includes(this.card?.state); },
        label() {
            if (this.card.state === 'review') {
                return this.card.event === 'resubmitted' ? this.$L('等你复审方案') : this.$L('等你审核方案');
            }
            return {
                revise: this.$L('请修订方案'), approved: this.$L('评审通过'), rejected: this.$L('评审退回'),
                superseded: this.$L('历史版本'), reassigned: this.$L('已更换确认人'), expired: this.$L('评审已失效'),
            }[this.card.state];
        },
    },
    watch: {
        msgId: {immediate: true, handler() { this.reset(); }},
        userId() { this.reset(); },
        windowActive(active) { if (active && !this.opened && !this.loading) this.load(); },
        latestMessage() { if (!this.opened && !this.loading && this.active) this.load(); },
    },
    beforeDestroy() { this.sequence++; },
    methods: {
        reset() {
            this.card = this.opened = null;
            this.load();
        },
        close() {
            this.opened = null;
            this.load();
        },
        async load(open = false) {
            const sequence = ++this.sequence;
            this.loading = true;
            this.error = '';
            try {
                const card = await readProposalAlert(this.$store, this.msgId, open);
                if (sequence !== this.sequence) return;
                this.card = card;
                if (open) this.opened = card;
            } catch ({msg}) {
                if (sequence !== this.sequence) return;
                this.card = null;
                this.error = msg || this.$L('加载失败');
            } finally {
                if (sequence === this.sequence) this.loading = false;
            }
        },
    },
};
</script>

<style scoped>
.proposal-alert { width: 342px; max-width: 100%; overflow-wrap: anywhere; white-space: normal; line-height: 1.55; }
header, footer { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; }
header { justify-content: space-between; font-size: 12px; }
header span { opacity: .75; }
[data-state="review"] strong { color: #126b54; }
[data-state="revise"] strong { color: #995214; }
h4 { margin: 6px 0; font-size: 14px; white-space: normal; }
p { margin: 4px 0; display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }
footer { margin-top: 10px; }
.task-delivery-gates { margin: 0; }
</style>
