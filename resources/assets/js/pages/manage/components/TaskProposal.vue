<template>
    <section class="proposal-brief">
        <header>
            <strong>{{$L('方案概况')}}</strong>
            <span>{{$L('方案版本')}} {{snapshot.proposal_version.slice(0, 12)}}</span>
            <Button size="small" type="text" @click="$emit('open', snapshot)">{{$L('查看方案详情')}}</Button>
        </header>
        <p class="source">{{snapshot.source === 'lifecycle_message' ? $L('任务讨论方案') : $L('任务标题与摘要')}}</p>
        <p class="proposal-summary">{{summary || snapshot.title}}</p>
        <template v-if="previous">
            <div v-if="previous.status === 'rejected'" class="feedback">
                <strong>{{$L('上轮退回意见')}}</strong>
                <p>{{previous.evidence}}</p>
            </div>
            <details v-if="changes.length" class="changes">
                <summary>{{$L('查看与上一轮的差异（(*) 处）', changes.length)}}</summary>
                <div v-for="(block, index) in changes" :key="index" class="change">
                    <div v-if="block.removed.length" class="removed">
                        <strong>{{$L('上轮内容')}}</strong>
                        <p>{{block.removed.join('\n')}}</p>
                    </div>
                    <div v-if="block.added.length" class="added">
                        <strong>{{$L('本轮内容')}}</strong>
                        <p>{{block.added.join('\n')}}</p>
                    </div>
                </div>
            </details>
            <p v-else class="unchanged">{{$L('与上一轮相比，标题和正文没有变化。')}}</p>
            <Button type="text" size="small" @click="$emit('open', previous.proposal_snapshot)">{{$L('查看上轮方案')}}</Button>
        </template>
    </section>
</template>

<script>
import {proposalChanges, proposalSummary} from './proposalReview.mjs';

export default {
    name: 'TaskProposal',
    props: {
        snapshot: {type: Object, required: true},
        previous: Object,
    },
    computed: {
        summary() { return proposalSummary(this.snapshot); },
        changes() { return this.previous ? proposalChanges(this.previous.proposal_snapshot, this.snapshot) : []; },
    },
};
</script>

<style scoped>
.proposal-brief { margin: 10px 0; padding: 12px; border: 1px solid rgba(128,128,128,.2); border-radius: 8px; overflow-wrap: anywhere; line-height: 1.6; }
header { display: flex; align-items: center; gap: 4px 10px; flex-wrap: wrap; }
header span, .source { font-size: 12px; opacity: .8; }
header button { margin-left: auto; }
p { white-space: pre-wrap; margin: 4px 0; }
.proposal-summary { display: -webkit-box; -webkit-line-clamp: 4; -webkit-box-orient: vertical; overflow: hidden; }
.feedback { border-left: 3px solid #d88c25; padding-left: 10px; margin: 12px 0; }
.feedback p { max-height: 120px; overflow: auto; }
.unchanged, .changes { padding-top: 8px; border-top: 1px solid rgba(128,128,128,.2); margin-top: 10px; }
summary { cursor: pointer; font-weight: 600; }
.change { margin: 8px 0; display: grid; grid-template-columns: repeat(auto-fit, minmax(min(190px, 100%), 1fr)); gap: 4px; }
.change > div { padding: 8px 10px; border-radius: 4px; min-width: 0; }
.removed { background: rgba(205,75,57,.10); border-left: 3px solid #cd4b39; }
.added { background: rgba(24,160,98,.10); border-left: 3px solid #18a062; }
</style>
