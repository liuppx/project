<template>
    <section class="task-evidence">
        <h4>{{$L('当前版本交付证据')}}</h4>
        <div v-for="(item, kind) in review.evidence" :key="kind" class="proof">
            <div class="proof-label" :class="item.status">
                <a v-if="isSecureLink(item.url)" :href="item.url" target="_blank" rel="noopener noreferrer">{{proofName(kind)}} · {{proofStatus(item.status)}} ↗</a>
                <span v-else>{{proofName(kind)}} · {{proofStatus(item.status)}}</span>
                <small v-if="!item.required">{{$L('可选')}}</small>
            </div>
            <div class="proof-info">
                <span v-if="kind === 'pr' && item.status === 'pending'">{{$L('等待合并')}}</span>
                <span v-else-if="kind === 'pr' && item.status === 'failed'">{{$L('PR 已关闭，未合并')}}</span>
                <template v-else-if="kind === 'ci' && item.facts">
                    <span v-if="item.facts.missing_count" class="failed">{{$L('尚未收到 (*) 项必需检查', item.facts.missing_count)}} {{missingNames(item.facts.missing_checks, item.facts.missing_count)}}</span>
                    <span v-if="item.facts.check_count === 0">{{$L('当前提交暂无检查结果')}}</span>
                    <span v-else-if="hasCounts(item.facts, 'pending')">{{$L('通过 (*)，未通过 (*)，等待 (*)', item.facts.passed, item.facts.failed, item.facts.pending)}}</span>
                </template>
                <template v-else-if="kind === 'tester' && item.facts">
                    <span v-if="item.facts.missing_count" class="failed">{{$L('缺少 (*) 项必测用例', item.facts.missing_count)}} {{missingNames(item.facts.missing_case_ids, item.facts.missing_count)}}</span>
                    <span v-if="hasCounts(item.facts, 'skipped')">{{$L('通过 (*)，失败 (*)，跳过 (*)', item.facts.passed, item.facts.failed, item.facts.skipped)}}</span>
                    <span v-if="item.facts.flaky">{{$L('重试后通过 (*)', item.facts.flaky)}}</span>
                </template>
                <span v-else-if="kind === 'deployment' && item.facts && item.facts.healthy_seconds != null">{{$L('健康观察 (*) 秒', item.facts.healthy_seconds)}}</span>
                <time v-if="item.received_at && !['unverified', 'checking', 'outdated'].includes(item.status)" :datetime="item.received_at">
                    {{localTime(item.received_at)}}
                </time>
            </div>
        </div>
        <div v-if="sync" class="verification" role="status">
            <div v-if="syncHint" :class="{unverified: sync.hold === 'unverified'}">{{syncHint}}</div>
            <div v-if="failureHint">{{failureHint}}</div>
            <div v-if="sync.attempts">
                {{$L('连续核验失败 (*) 次', sync.attempts)}}
                <span v-if="sync.state === 'retrying' && sync.next_at">{{$L('预计重试 (*)', localTime(sync.next_at))}}</span>
            </div>
            <span v-if="sync.state === 'overdue' || sync.state === 'exhausted'">{{$L('请检查核验服务和仓库权限，恢复后重新核验。')}}</span>
        </div>
        <div v-if="showInfo || canSync" class="controls">
            <details v-if="showInfo">
                <summary>{{$L('查看核验详情')}}</summary>
                <div v-if="sync && sync.last_attempt_at">{{$L('最近核验')}} · {{localTime(sync.last_attempt_at)}}</div>
                <div v-if="sync && sync.state === 'scheduled' && sync.next_at">{{$L('下次核验')}} · {{localTime(sync.next_at)}}</div>
                <div v-if="ci && ci.required_count != null">
                    {{ci.required_count ? $L('已指定 (*) 项必需检查', ci.required_count) : $L('仅核对目标仓库已返回的检查，未指定必需清单。')}}
                </div>
                <div v-if="review.tester_required">
                    {{$L('必测套件')}} · {{review.tester_required.suite}} · <code>{{review.tester_required.suite_revision}}</code>
                    <div>{{$L('必测用例')}} · {{review.tester_required.case_ids.join(', ')}}</div>
                </div>
                <div v-if="tester && tester.run_id">{{$L('测试批次')}} · {{tester.run_id}}</div>
                <div v-if="deployment && deployment.deployment_id">{{$L('部署作业')}} · {{deployment.deployment_id}}</div>
            </details>
            <Button v-if="canSync" size="small" :disabled="readonly || busy" :loading="saving" @click="requestSync">{{$L('重新核验 GitHub')}}</Button>
        </div>
    </section>
</template>
<script>
export default {
    name: 'TaskEvidence',
    props: {review: {type: Object, required: true}, readonly: Boolean},
    data() { return {saving: false}; },
    computed: {
        sync() { return this.review.github_sync; },
        ci() { return this.review.evidence.ci?.facts; },
        tester() { return this.review.evidence.tester?.facts; },
        deployment() { return this.review.evidence.deployment?.facts; },
        showInfo() { return this.sync?.last_attempt_at || this.review.tester_required || this.tester?.run_id || this.deployment?.deployment_id; },
        canSync() { return this.review.permissions.sync_github; },
        busy() { return ['checking', 'queued'].includes(this.sync?.state); },
        syncHint() {
            return {
                unlinked: this.$L('关联 PR 和目标提交后才能核验。'),
                queued: this.$L('已排队，稍后刷新查看核验结果。'),
                checking: this.$L('正在核验 GitHub，稍后刷新查看结果。'),
                overdue: this.$L('核验已逾期，暂不能使用上次结果。'),
                unscheduled: this.$L('尚未安排核验，请重新核验。'),
                exhausted: this.$L('自动重试已停止。'),
            }[this.sync?.state];
        },
        failureHint() {
            if (!this.sync?.failure_code) return '';
            return {
                access: this.$L('无法读取仓库，请检查 GitHub 访问权限。'),
                not_found: this.$L('未找到仓库或 PR，请核对关联和访问权限。'),
                rate_limit: this.$L('GitHub 请求已达上限。'),
                unavailable: this.$L('GitHub 服务暂时不可用。'),
                network: this.$L('连接 GitHub 超时或中断。'),
                incomplete: this.$L('返回的检查不完整，无法确认结果。'),
                changed: this.$L('读取期间 PR 已变化，需要重新核验。'),
                configuration: this.$L('必需检查清单配置无效。'),
            }[this.sync.failure_code] || this.$L('GitHub 证据核验失败，请检查集成配置并重新同步');
        },
    },
    methods: {
        hasCounts(facts, extra) {
            return ['passed', 'failed', extra].every(key => Number.isInteger(facts[key]));
        },
        missingNames(names, count) {
            if (!names?.length) return '';
            return names.join(', ') + (names.length < count ? '…' : '');
        },
        localTime(value) { return $A.newDateString(new Date(value), 'YYYY-MM-DD HH:mm:ss'); },
        isSecureLink(url) {
            try {
                const link = new URL(url);
                return link.protocol === 'https:' && !link.username && !link.password;
            } catch { return false; }
        },
        proofName(kind) { return {pr: this.$L('PR 合并'), ci: 'CI', tester: 'Tester', deployment: this.$L('部署观察')}[kind] || kind; },
        proofStatus(status) {
            return {
                missing: this.$L('未收到'), pending: this.$L('待确认'), passed: this.$L('已通过'), failed: this.$L('失败'),
                checking: this.$L('待核验'), unverified: this.$L('未能核验'), outdated: this.$L('授权已变化'),
            }[status] || status;
        },
        async requestSync() {
            if (!this.canSync || this.readonly || this.saving || this.busy) return;
            const taskId = this.review.task_id;
            this.saving = true;
            try {
                const {msg} = await this.$store.dispatch('call', {
                    url: 'project/execution/sync', method: 'post', data: {task_id: taskId, revision: this.review.revision},
                });
                if (this.review.task_id === taskId) $A.messageSuccess(msg);
            } catch ({msg}) {
                if (this.review.task_id === taskId) $A.messageError(msg || '保存失败');
            } finally {
                this.saving = false;
                if (this.review.task_id === taskId) this.$emit('on-update');
            }
        },
    },
};
</script>
<style scoped>
.task-evidence { min-width: 0; overflow-wrap: anywhere; }
h4 { margin: 10px 0 3px; font-size: 13px; }
.proof, .proof-info, .controls { display: flex; flex-wrap: wrap; align-items: baseline; gap: 2px 10px; }
.proof { padding: 4px 0; border-bottom: 1px solid rgba(128,128,128,.18); }
.proof-label { min-width: 132px; }
.proof-info { flex: 1 1 190px; font-size: 12px; }
time { margin-left: auto; }
.proof-label a { color: inherit; text-decoration: underline; text-underline-offset: 3px; }
small { margin-left: 6px; }
.passed { color: #16764b; }
.failed, .unverified, .outdated { color: #b43727; font-weight: 600; }
.verification, .controls { margin-top: 6px; font-size: 13px; }
.verification:empty { display: none; }
.controls { justify-content: space-between; row-gap: 6px; }
details { min-width: 0; }
details[open] { width: 100%; }
summary { cursor: pointer; padding: 4px 0; }
a:focus-visible, summary:focus-visible { outline: 2px solid currentColor; outline-offset: 2px; }
@media (max-width: 480px) {
    .proof-info:empty { display: none; }
    .proof-info { flex-basis: 100%; }
    time { margin-left: 0; }
    summary, .ivu-btn { min-height: 32px; }
}
</style>
