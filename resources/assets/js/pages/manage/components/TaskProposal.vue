<template>
    <section class="proposal-brief">
        <header>
            <strong>{{$L('方案概况')}}</strong>
            <span>{{$L('方案版本')}} {{snapshot.proposal_version.slice(0, 12)}}</span>
            <Button size="small" type="text" @click="$emit('open', snapshot)">{{$L('查看方案详情')}}</Button>
        </header>
        <p v-if="snapshot.source !== 'structured'" class="source">{{snapshot.source === 'lifecycle_message' ? $L('任务讨论方案') : $L('任务标题与摘要')}}</p>
        <p v-if="!snapshot.document" class="proposal-summary">{{summary || snapshot.title}}</p>
        <component :is="snapshot.document ? 'TaskProposalDocument' : 'div'" :doc="snapshot.document">
            <div v-if="previous && previous.status === 'rejected' && !snapshot.document?.revision_response" class="feedback">
                <strong>{{$L('上轮退回意见')}}</strong>
                <p>{{previous.evidence}}</p>
            </div>
            <div v-if="snapshot.document && snapshot.document.revision_note" class="feedback response">
                <strong>{{$L('本轮回应')}}</strong>
                <p>{{snapshot.document.revision_note}}</p>
            </div>
            <p v-if="previous && !changes" class="unchanged">{{$L('读取两轮完整方案后才能对比差异。')}}</p>
            <details v-else-if="changes.length" class="changes">
                <summary>{{$L('查看与上一轮的差异（(*) 处）', changes.length)}}</summary>
                <div v-for="(block, index) in changes" :key="index" class="change">
                    <strong v-if="block.field" class="field">{{labels[block.field]}}</strong>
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
            <p v-else-if="previous" class="unchanged">{{$L('与上一轮相比，标题和正文没有变化。')}}</p>
            <Button v-if="previous" type="text" size="small" @click="$emit('open', previous.proposal_snapshot)">{{$L('查看上轮方案')}}</Button>
        </component>
    </section>
</template>

<script>
import {proposalChanges, proposalSummary} from './proposalReview.mjs';
import TaskProposalDocument from './TaskProposalDocument.vue';

export default {
    name: 'TaskProposal',
    components: {TaskProposalDocument},
    props: {
        snapshot: {type: Object, required: true},
        previous: Object,
    },
    computed: {
        summary() { return proposalSummary(this.snapshot); },
        labels() {
            return {
                title: this.$L('任务标题'), content: this.$L('方案原文'), recommendation: this.$L('推荐方案'),
                background: this.$L('需求背景'), estimated_time: this.$L('预计用时'), estimated_cost: this.$L('预计费用'),
                flow: this.$L('方案流程'), change_scope: this.$L('变更范围'), risks: this.$L('主要风险'),
                rollback: this.$L('回滚方案'), acceptance_criteria: this.$L('验收标准'), options: this.$L('备选方案'),
                comparison: this.$L('方案比较'), test_plan: this.$L('测试计划'), document_url: this.$L('方案文档'),
                next_step: this.$L('下一步'), summary: this.$L('摘要'), design_scope: this.$L('设计范围'),
                decision_points: this.$L('请确认'), rollout: this.$L('发布安排'), documentation_impact: this.$L('文档影响'),
                document_roots: this.$L('文档根目录'), document_paths: this.$L('设计文档'), index_paths: this.$L('文档索引'),
                required_checks: this.$L('必需检查'), required: this.$L('设计 PR 需要人工批准'), optional: this.$L('记录设计 PR 审查状态'),
            };
        },
        changes() { return this.previous ? proposalChanges(this.previous.proposal_snapshot, this.snapshot, this.labels) : []; },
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
.feedback.response { border-color: var(--ink); }
.unchanged, .changes { padding-top: 8px; border-top: 1px solid rgba(128,128,128,.2); margin-top: 10px; }
summary { cursor: pointer; font-weight: 600; }
.change { margin: 8px 0; display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, max(190px, 48%)), 1fr)); gap: 4px; }
.change > div { padding: 8px 10px; border-radius: 4px; min-width: 0; }
.field, .change > div:only-of-type { grid-column: 1 / -1; }
.proposal-document { margin-top: 10px; }
.removed { background: rgba(205,75,57,.10); border-left: 3px solid #cd4b39; }
.added { background: rgba(24,160,98,.10); border-left: 3px solid #18a062; }
</style>
