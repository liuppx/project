<template>
    <article class="proposal-document">
        <div class="recommendation">
            <strong>{{$L('推荐方案')}}</strong>
            <p>{{doc.recommendation}}</p>
        </div>
        <div v-if="doc.decision_points" class="questions">
            <strong>{{$L('请确认')}}</strong>
            <ul><li v-for="(line, i) in doc.decision_points" :key="i">{{line}}</li></ul>
        </div>
        <dl class="estimate">
            <div><dt>{{$L('预计用时')}}</dt><dd>{{doc.estimated_time}}</dd></div>
            <div><dt>{{$L('预计费用')}}</dt><dd>{{doc.estimated_cost}}</dd></div>
        </dl>
        <slot>
            <div v-if="doc.revision_note" class="revision-note">
                <strong>{{$L('本轮回应')}}</strong>
                <p>{{doc.revision_note}}</p>
            </div>
        </slot>
        <TaskProposalResponses v-if="doc.revision_response" :items="doc.revision_response.items"/>
        <div class="context"><strong>{{$L('需求背景')}}</strong><p>{{doc.background}}</p></div>
        <figure>
            <figcaption>{{$L('方案流程')}}</figcaption>
            <ol class="solution-flow" :class="{vertical: doc.flow.length > 4}">
                <li v-for="(step, index) in doc.flow" :key="index">
                    <span class="step" aria-hidden="true">{{index + 1}}</span>
                    <span>{{step}}</span>
                </li>
            </ol>
        </figure>
        <dl class="impact">
            <div>
                <dt>{{$L('变更范围')}}</dt>
                <dd><ul><li v-for="(line, i) in doc.change_scope" :key="i">{{line}}</li></ul></dd>
            </div>
            <div class="risks">
                <dt>{{$L('主要风险')}}</dt>
                <dd><ul><li v-for="(line, i) in doc.risks" :key="i">{{line}}</li></ul></dd>
            </div>
            <div><dt>{{$L('回滚方案')}}</dt><dd>{{doc.rollback}}</dd></div>
            <div>
                <dt>{{$L('验收标准')}}</dt>
                <dd><ol><li v-for="(line, i) in proposalLines(doc.acceptance_criteria)" :key="i">{{line}}</li></ol></dd>
            </div>
        </dl>
        <details :open="full">
            <summary>{{$L('方案比较、测试计划与设计范围')}}</summary>
            <strong>{{$L('备选方案')}}</strong>
            <ul><li v-for="(line, i) in proposalLines(doc.options)" :key="i">{{line}}</li></ul>
            <p v-for="(line, i) in proposalLines(doc.comparison)" :key="'comparison' + i">{{line}}</p>
            <strong>{{$L('测试计划')}}</strong>
            <ol><li v-for="(line, i) in proposalLines(doc.test_plan)" :key="i">{{line}}</li></ol>
            <p v-if="doc.rollout">{{$L('发布安排')}} · {{doc.rollout}}</p>
            <p v-if="doc.documentation_impact">{{$L('文档影响')}} · {{doc.documentation_impact}}</p>
            <section v-for="item in doc.design_scope" :key="item.repository" class="scope">
                <strong>{{item.repository}}</strong>
                <p v-if="item.document_roots && item.document_roots.length">{{$L('文档根目录')}} · {{item.document_roots.join('、')}}</p>
                <p>{{$L('设计文档')}} · {{item.document_paths.join('、')}}</p>
                <p v-if="item.index_paths && item.index_paths.length">{{$L('文档索引')}} · {{item.index_paths.join('、')}}</p>
                <p>{{$L('必需检查')}} · {{item.required_checks.join('、')}}</p>
                <p>{{item.review_required ? $L('设计 PR 需要人工批准') : $L('记录设计 PR 审查状态')}}</p>
            </section>
            <p v-if="doc.next_step">{{$L('下一步')}} · {{doc.next_step}}</p>
            <p v-if="doc.agent.source_tool || model" class="source">
                {{$L('执行工具')}} · {{doc.agent.source_tool || '—'}} · {{model || $L('未提供可核实的模型标识')}}
            </p>
        </details>
        <a v-if="doc.document_url && /^https:\/\//.test(doc.document_url)" :href="doc.document_url"
           target="_blank" rel="noopener noreferrer">{{$L('查看方案文档')}} ↗</a>
    </article>
</template>

<script>
import {proposalLines} from './proposalReview.mjs';
import TaskProposalResponses from './TaskProposalResponses.vue';

export default {
    name: 'TaskProposalDocument',
    components: {TaskProposalResponses},
    props: {doc: {type: Object, required: true}, full: Boolean},
    computed: {
        model() { return (this.doc.agent.models.find(item => item.role === 'primary') || this.doc.agent.models[0])?.id; },
    },
    methods: {proposalLines},
};
</script>

<style scoped>
.proposal-document {
    --ink: #18664d;
    --rule: rgba(126, 140, 148, .26);
    container-type: inline-size;
    font-size: 14px;
    line-height: 1.6;
    overflow-wrap: anywhere;
}
body.dark-mode-reverse .proposal-document { --ink: #70d1af; }
p, dd, dl, figure, ol, ul { margin: 0; }
p, li, dd { white-space: pre-wrap; }
ol, ul { padding-left: 1.35em; }
strong, figcaption, dt, summary { font-size: 13px; font-weight: 600; }
.recommendation strong { color: var(--ink); }
.recommendation p { font-size: 16px; font-weight: 600; line-height: 1.5; margin: 3px 0 8px; }
.questions { margin: 8px 0; }
.estimate { display: flex; flex-wrap: wrap; gap: 3px 20px; }
.estimate > div { display: flex; gap: 8px; align-items: baseline; }
.estimate dt { opacity: .82; font-weight: 400; flex: none; }
.estimate dd { font-variant-numeric: tabular-nums; font-weight: 600; }
.context, .revision-note { margin: 10px 0; }
.revision-note { padding-left: 10px; border-left: 3px solid var(--ink); }
figure { margin: 14px 0 18px; }
.solution-flow { display: flex; list-style: none; padding: 0; gap: 20px; margin: 6px 0 0; }
.solution-flow li {
    position: relative;
    flex: 1;
    min-width: 0;
    padding: 9px;
    border-radius: 5px;
    background: rgba(39, 158, 119, .08);
    border: 1px solid rgba(39, 158, 119, .28);
    font-size: 13px;
}
.step { color: var(--ink); font-weight: 700; font-variant-numeric: tabular-nums; margin-right: 6px; }
.solution-flow li + li::before { content: '→'; position: absolute; left: -21px; width: 20px; top: 50%; transform: translateY(-50%); text-align: center; color: var(--ink); font-size: 16px; }
.solution-flow.vertical { flex-direction: column; }
.solution-flow.vertical li + li::before { left: 8px; top: -11px; content: '↓'; }
.impact > div { display: grid; grid-template-columns: minmax(70px, 17%) 1fr; gap: 12px; padding: 9px 0; border-top: 1px solid var(--rule); }
.impact dd { min-width: 0; }
.impact ul:has(> li:only-child) { padding: 0; list-style: none; }
.risks dt { color: #994617; }
body.dark-mode-reverse .risks dt { color: #ffb77e; }
details { border-top: 1px solid var(--rule); padding: 9px 0 0; }
summary { cursor: pointer; }
details strong { display: block; margin-top: 8px; }
details p { margin: 3px 0; }
.source { opacity: .8; font-size: 12px; }
a { display: inline-block; margin-top: 8px; }
a:focus-visible, summary:focus-visible { outline: 2px solid currentColor; outline-offset: 3px; }
@container (max-width: 480px) {
    .proposal-document .solution-flow { flex-direction: column; }
    .proposal-document .solution-flow li + li::before { left: 8px; top: -11px; content: '↓'; }
    .proposal-document .impact > div { grid-template-columns: 1fr; gap: 2px; }
}
</style>
