<template>
    <section class="solution-waits" :aria-label="$L('评审用时')" :aria-busy="loading">
        <p v-if="loading" role="status">{{$L('加载中')}}</p>
        <div v-else-if="error" role="alert">
            {{error}}
            <Button size="small" type="text" @click="load">{{$L('重新读取')}}</Button>
        </div>
        <template v-else-if="overview">
            <h3>{{$L('等待最久的方案')}}</h3>
            <div v-for="queue in queues" :key="queue.key" class="wait-queue" :data-queue="queue.key">
                <span class="queue-label">{{queue.label}}</span>
                <div class="wait-item">
                    <template v-if="queue.oldest">
                        <button type="button" class="open-wait" :title="$L('查看摘要')" @click="$emit('open', queue.oldest.task_id)">
                            #{{queue.oldest.task_id}} {{queue.oldest.name}}
                            <Icon type="ios-arrow-forward" aria-hidden="true"/>
                        </button>
                        <div class="wait-handler">
                            <span>{{queue.action}}</span>
                            <UserAvatar v-for="id in queue.oldest.owner_ids.slice(0, 2)" :key="id" :userid="id" :size="18" showName/>
                            <span v-if="queue.oldest.owner_ids.length > 2">{{$L('共(*)人', queue.oldest.owner_ids.length)}}</span>
                        </div>
                    </template>
                    <span v-else-if="!queue.total" class="muted">{{$L('暂无待办')}}</span>
                    <p v-if="queue.unknown" class="muted">{{$L('(*) 项缺少起始时间，未参与排序', queue.unknown)}}</p>
                </div>
                <time v-if="queue.oldest" :datetime="queue.oldest.waiting_since" :title="localTime(queue.oldest.waiting_since)">
                    {{$L('已等待 (*)', queue.duration)}}
                </time>
            </div>
            <table v-if="history.review.count || history.revision.count">
                <thead>
                    <tr>
                        <th scope="col">{{$L('已完成区间')}}</th>
                        <th scope="col">{{$L('有效次数')}}</th>
                        <th scope="col">{{$L('中位用时')}}</th>
                        <th scope="col">{{$L('最长用时')}}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in samples" :key="row.key" :data-phase="row.key">
                        <th scope="row">{{row.label}}</th>
                        <td>{{row.count}}</td>
                        <td :title="seconds(row.median_seconds)">{{duration(row.median_seconds)}}</td>
                        <td :title="seconds(row.max_seconds)">{{duration(row.max_seconds)}}</td>
                    </tr>
                </tbody>
            </table>
            <p v-else class="no-sample">{{$L('暂无完整的审核或修订记录')}}</p>
            <p class="sample-note muted">
                {{$L('仅统计工作台中可见的未完成任务。本次读取 (*) 个任务的 (*) 条方案记录。', history.tasks, history.events)}}
                <span v-if="history.truncated">{{$L('只取最近 (*) 条，较早的记录未计入。', history.limit)}}</span>
                <span v-if="history.unpaired_decisions">{{$L('有 (*) 次决定缺少可配对的提交，未计入审核用时。', history.unpaired_decisions)}}</span>
            </p>
        </template>
    </section>
</template>
<script>
import {proposalDuration} from './proposalReview.mjs';
import {sampleDuration, solutionAction, validSolutionWaits} from './solutionWaits.mjs';

export default {
    name: 'TaskSolutionWaits',
    props: {now: Number},
    data() { return {overview: null, loading: false, error: '', sequence: 0}; },
    mounted() { this.load(); },
    beforeDestroy() { this.sequence++; },
    computed: {
        history() { return this.overview.history; },
        queues() {
            const elapsed = Math.max(0, Math.floor((this.now - Date.parse(this.overview.server_time)) / 1000));
            return ['mine', 'others'].map(key => {
                const queue = this.overview.queues[key];
                const item = queue.oldest;
                return {
                    key, ...queue, label: key === 'mine' ? this.$L('等我处理') : this.$L('等他人处理'),
                    action: item && solutionAction(item.action, key === 'mine', this.$L),
                    duration: item && proposalDuration(item.waiting_seconds + elapsed, this.$L),
                };
            });
        },
        samples() {
            return [
                {key: 'review', label: this.$L('提交至决定'), ...this.history.review},
                {key: 'revision', label: this.$L('退回至重提'), ...this.history.revision},
            ];
        },
    },
    methods: {
        localTime(value) { return $A.newDateString(new Date(value), 'YYYY-MM-DD HH:mm'); },
        duration(seconds) { return sampleDuration(seconds, this.$L); },
        seconds(value) { return value == null ? this.$L('暂无有效样本') : this.$L('(*) 秒', value); },
        async load() {
            const sequence = ++this.sequence;
            this.loading = true;
            this.overview = null;
            this.error = '';
            try {
                const {data} = await this.$store.dispatch('call', {
                    url: 'project/execution/workbench', data: {view: 'solution_waits'},
                });
                if (sequence !== this.sequence) return;
                if (validSolutionWaits(data)) this.overview = data;
                else this.error = this.$L('无法读取评审用时，请核对服务版本');
            } catch (error) {
                if (sequence === this.sequence) this.error = error?.msg || this.$L('加载失败');
            } finally {
                if (sequence === this.sequence) this.loading = false;
            }
        },
    },
};
</script>
<style scoped>
.solution-waits { font-size: 13px; font-variant-numeric: tabular-nums; line-height: 1.55; margin: 0 0 12px; padding: 10px 0; border-block: 1px solid rgba(128,128,128,.18); overflow-wrap: anywhere; }
h3 { font-size: 14px; margin: 0 0 4px; }
.wait-queue { display: grid; grid-template-columns: 5.5em minmax(0, 1fr) auto; gap: 3px 10px; align-items: baseline; padding: 5px 0; }
.wait-handler { display: flex; align-items: center; gap: 3px 8px; flex-wrap: wrap; margin-top: 2px; font-size: 12px; }
.open-wait { padding: 0; border: 0; background: none; font: inherit; color: #14664b; font-weight: 600; text-align: left; cursor: pointer; overflow-wrap: anywhere; max-width: 100%; }
.open-wait:hover { text-decoration: underline; }
.open-wait:focus-visible { outline: 2px solid currentColor; outline-offset: 2px; }
body.dark-mode-reverse .open-wait { color: #70d1af; }
time { font-weight: 600; }
table { width: 100%; border-collapse: collapse; margin-top: 10px; table-layout: fixed; }
th, td { padding: 5px 4px; border-bottom: 1px solid rgba(128,128,128,.15); text-align: right; }
th:first-child { text-align: left; width: 29%; }
th:nth-child(2) { width: 19%; }
thead { background: rgba(128,128,128,.08); }
tbody th { font-weight: normal; }
.muted { opacity: .8; font-size: 12px; }
.sample-note, .no-sample { margin: 8px 0 0; }
@media (max-width: 540px) {
    .wait-queue { grid-template-columns: minmax(0, 1fr) auto; gap: 3px 6px; }
    .wait-queue + .wait-queue { border-top: 1px solid rgba(128,128,128,.15); }
    .wait-item { grid-column: 1 / -1; }
    .open-wait { min-height: 32px; }
    time { grid-column: 2; grid-row: 1; }
    th, td { padding: 6px 2px; font-size: 12px; }
}
</style>
