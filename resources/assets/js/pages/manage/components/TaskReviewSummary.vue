<template>
    <section class="task-review-summary">
        <h3 v-if="standalone" tabindex="-1">#{{review.task_id}} {{review.goal}}</h3>
        <header>
            <strong :class="{'risk-high': review.risk.level === 'high'}">
                <template v-if="riskChanged">{{riskName(review.risk.previous)}} → </template>{{riskName(review.risk.level)}}
            </strong>
            <span v-if="standalone">v{{review.revision}}</span>
            <span>{{review.paused ? $L('已暂停') : $L('自动化已启用')}}</span>
            <span v-if="review.environment">{{$L('部署环境')}} · {{review.environment}}</span>
        </header>
        <TaskFollowUp :review="review" :readonly="readonly" @on-update="$emit('on-update')"/>
        <p v-if="riskChanged && review.risk.reason">{{$L('风险调整依据')}} · {{review.risk.reason}}</p>
        <TaskDeliveryGates v-if="prioritizeSolution" :task="task" :review="review" :inline-decision="inlineDecision"
                           :readonly="readonly" @on-update="$emit('on-update', standalone ? $event : null)"/>
        <div v-if="review.repository" class="target">
            <a v-if="targetUrl" :href="targetUrl" target="_blank" rel="noopener noreferrer">{{review.repository}}<span v-if="review.pull_number"> · PR #{{review.pull_number}}</span></a>
            <span v-else>{{review.repository}}</span>
            <code v-if="review.head_sha">{{review.head_sha}}</code>
            <span v-else>{{$L('未关联目标提交')}}</span>
        </div>
        <h4>{{$L('验收条件')}}</h4>
        <ul><li v-for="(item, index) in review.acceptance" :key="index">{{item}}</li></ul>
        <div v-if="review.report" class="run">
            <h4>{{$L('Agent 执行报告')}}</h4>
            <strong>#{{review.report.run_id}} · {{reportStatus}}</strong>
            <span v-if="review.report.client">{{review.report.client}} · {{review.report.model || $L('未提供可核实的模型标识')}}</span>
            <p v-if="review.report.summary && review.report.summary !== review.waiting_reason">{{review.report.summary}}</p>
        </div>
        <TaskEvidence v-if="Object.keys(review.evidence).length" :review="review" :readonly="readonly" @on-update="$emit('on-update')"/>
        <p v-if="budget && budget.usage.runs" class="usage">
            {{$L('累计授权时间')}} · {{budget.usage.runtime_seconds == null ? $L('未知') : $L('(*) 秒', budget.usage.runtime_seconds)}}
            · {{$L('报告费用')}} {{cost}} · {{$L('未经账单核验')}}
        </p>
        <TaskDeliveryTarget v-if="review.next_step?.action === 'link_target' && review.permissions.manage && review.report"
                            :key="[review.task_id, review.revision, review.report.run_id].join('-')"
                            :review="review" :readonly="readonly" @on-update="$emit('on-update')"/>
        <TaskDeliveryGates v-if="!prioritizeSolution && Object.keys(review.gates).length" :task="task" :review="review" :inline-decision="inlineDecision"
                           :readonly="readonly" @on-update="$emit('on-update', standalone ? $event : null)"/>
    </section>
</template>
<script>
import TaskDeliveryGates from './TaskDeliveryGates.vue';
import TaskDeliveryTarget from './TaskDeliveryTarget.vue';
import TaskEvidence from './TaskEvidence.vue';
import TaskFollowUp from './TaskFollowUp.vue';

export default {
    name: 'TaskReviewSummary',
    components: {TaskDeliveryGates, TaskDeliveryTarget, TaskEvidence, TaskFollowUp},
    props: {review: {type: Object, required: true}, budget: Object, readonly: Boolean, standalone: Boolean, inlineDecision: Boolean},
    computed: {
        task() { return {id: this.review.task_id, project_id: this.review.project_id, name: this.review.goal}; },
        prioritizeSolution() { return this.review.gates.solution && this.review.gates.solution.status !== 'approved'; },
        riskChanged() { return this.review.risk.previous && this.review.risk.previous !== this.review.risk.level; },
        cost() {
            const value = this.budget.usage.cost_microusd;
            return value == null ? this.$L('未知') : 'USD ' + (value / 1000000).toLocaleString(undefined, {maximumFractionDigits: 6});
        },
        targetUrl() {
            const {repository, pull_number, head_sha} = this.review;
            if (!/^[a-zA-Z0-9-]+\/[a-zA-Z0-9_.-]+$/.test(repository)) return '';
            if (pull_number) return `https://github.com/${repository}/pull/${pull_number}`;
            return head_sha ? `https://github.com/${repository}/commit/${head_sha}` : '';
        },
        reportStatus() {
            const {status, expired} = this.review.report;
            if (expired) return this.$L('已过期');
            return {
                queued: this.$L('排队中'), running: this.$L('执行中'), waiting: this.$L('等待处理'),
                succeeded: this.$L('执行成功'), failed: this.$L('失败'), expired: this.$L('已过期'), cancelled: this.$L('已取消'),
            }[status] || status;
        },
    },
    methods: {
        riskName(risk) { return {low: this.$L('低风险'), medium: this.$L('中风险'), high: this.$L('高风险')}[risk] || risk; },
    },
};
</script>
<style scoped>
.task-review-summary { min-width: 0; overflow-wrap: anywhere; line-height: 1.6; font-size: 14px; }
header, .target { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 12px; }
header { margin-bottom: 6px; }
.target { font-size: 13px; }
.target code { font-size: 12px; }
h3 { margin-bottom: 8px; font-size: 16px; }
h4 { margin: 10px 0 3px; font-size: 13px; }
ul { margin: 0; padding-left: 18px; }
p, li { white-space: pre-wrap; }
.run span { margin-left: 6px; }
.usage { white-space: normal; margin-top: 10px; font-size: 12px; opacity: .85; }
.risk-high { color: #b43727; font-weight: 600; }
a:focus-visible { outline: 2px solid currentColor; outline-offset: 3px; }
</style>
