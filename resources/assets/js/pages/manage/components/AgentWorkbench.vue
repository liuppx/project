<template>
    <section v-if="visible" class="agent-workbench" :aria-busy="loading">
        <header>
            <div class="workbench-heading">
                <h2>{{$L('Agent 工作台')}}</h2>
                <p>{{$L('查看自动化任务、待审核事项和待处理异常。')}}</p>
            </div>
            <div class="workbench-actions">
                <button v-if="waitsAvailable" type="button" class="waits-toggle"
                        :aria-expanded="showWaits ? 'true' : 'false'" @click="showWaits = !showWaits">
                    {{$L('评审用时')}} <Icon :type="showWaits ? 'ios-arrow-up' : 'ios-arrow-down'" aria-hidden="true"/>
                </button>
                <Button size="small" :loading="loading" @click="refresh">{{$L('刷新')}}</Button>
            </div>
        </header>
        <Alert v-if="error" type="error">{{error}}</Alert>
        <TaskSolutionWaits v-if="showWaits && waitsAvailable" :key="userId" ref="waits"
                           :now="serverTime" @open="openReview"/>
        <RadioGroup class="workbench-tabs" v-if="total || filterTouched" v-model="filter" type="button" size="small" @on-change="markFilterSelected">
            <Radio label="review">{{$L('需要我审核')}}</Radio>
            <Radio label="running">{{$L('Agent 执行中')}}</Radio>
            <Radio label="waiting">{{$L('等待与异常')}}</Radio>
            <Radio label="all">{{$L('全部')}}</Radio>
        </RadioGroup>
        <p v-if="queueAvailable && filter === 'review' && total > 1" class="review-order">
            {{$L('优先处理复查逾期、待审方案和阻塞任务，同等条件下先看高风险和等待较久的任务。')}}
        </p>
        <div v-if="showSolutionQueues" class="solution-queues" role="group" :aria-label="$L('方案待办')">
            <span>{{$L('方案待办')}}</span>
            <button type="button" :aria-pressed="filter === 'solution_mine' ? 'true' : 'false'" @click="selectFilter('solution_mine')">
                {{$L('等我处理')}} <b>{{solutionCounts.mine}}</b>
            </button>
            <button type="button" :aria-pressed="filter === 'solution_others' ? 'true' : 'false'" @click="selectFilter('solution_others')">
                {{$L('等他人处理')}} <b>{{solutionCounts.others}}</b>
            </button>
            <span v-if="inSolutionQueue && total > 1 && !loading">{{$L('等待最久的在前')}}</span>
        </div>
        <div v-if="loading && !items.length" class="workbench-empty" role="status">{{$L('加载中')}}</div>
        <div v-if="(total || filterTouched) && !items.length && !loading && !error" class="workbench-empty" role="status">
            <span>{{$L('当前分类暂无事项')}}</span>
            <Button v-if="filter !== 'all'" type="text" size="small" @click="selectFilter('all')">{{$L('查看全部')}}</Button>
        </div>
        <ul v-if="items.length">
            <li v-for="item in items" :key="item.task.id">
                <div class="task-heading">
                    <button class="task-link" @click="$store.dispatch('openTask', {id: item.task.id})">#{{item.task.id}} {{item.task.name}}</button>
                    <Button size="small" @click="openReview(item.task.id)">{{$L('查看摘要')}}</Button>
                </div>
                <div class="task-meta">
                    <strong v-if="item.overdue" class="attention">{{$L('复查已逾期')}}</strong>
                    <span v-if="item.automation.risk_level" :class="{attention: item.automation.risk_level === 'high'}">{{riskName(item.automation.risk_level)}}</span>
                    <span v-for="kind in item.reviews" :key="'review-' + kind" class="review-label">{{reviewLabel(kind)}}</span>
                    <span v-for="kind in item.rejected" :key="'returned-' + kind" class="attention">{{$L('(*)已退回', reviewLabel(kind))}}</span>
                    <span v-if="item.reviewer_left" class="attention">{{$L('确认人已离开项目')}}</span>
                    <span v-if="item.needs_proposal" class="attention">{{$L('待发起方案评审')}}</span>
                    <span v-if="item.failed_evidence" class="attention">{{$L('(*)核验未通过', evidenceName(item.failed_evidence))}}</span>
                    <span v-if="item.missing_check_count" class="attention">{{$L('尚未收到 (*) 项必需检查', item.missing_check_count)}}</span>
                    <span v-if="item.state === 'blocked'" class="attention">{{$L('阻塞')}}</span>
                    <span v-else-if="item.state === 'review' && !item.reviews.length && !item.needs_proposal && !item.solution_review">{{$L('待人工审核')}}</span>
                    <span v-if="item.run || item.automation.paused">{{runStatus(item)}}</span>
                    <time v-if="item.review_at" :datetime="item.review_at">{{$L('复查时间')}} · {{localTime(item.review_at)}}</time>
                    <time v-if="!item.solution_review && item.waiting_since && (item.reviews.length || filter === 'waiting')" :datetime="item.waiting_since">{{$L('已等待 (*)', waitDuration(item.waiting_since))}}</time>
                    <span>v{{item.automation.revision}}</span>
                </div>
                <div v-if="item.solution_review" class="solution-inbox" :class="{returned: item.solution_review.status === 'rejected'}">
                    <div class="solution-step">
                        <strong>{{solutionAction(item.solution_review)}}</strong>
                        <template v-if="!isMine(item.solution_review)">
                            <UserAvatar v-for="id in item.solution_review.owner_ids.slice(0, 2)" :key="id" :userid="id" :size="18" showName/>
                            <span v-if="item.solution_review.owner_ids.length > 2">{{$L('共(*)人', item.solution_review.owner_ids.length)}}</span>
                        </template>
                        <time v-if="item.solution_review.waiting_since && item.solution_review.queue !== null" :datetime="item.solution_review.waiting_since" :title="localTime(item.solution_review.waiting_since)">
                            {{$L('已等待 (*)', waitDuration(item.solution_review.waiting_since))}}
                        </time>
                    </div>
                    <p v-if="item.solution_review.return_reason"><b>{{$L('退回意见')}}</b> {{item.solution_review.return_reason}}</p>
                    <p v-else-if="item.solution_review.revision_note"><b>{{$L('本轮回应')}}</b> {{item.solution_review.revision_note}}</p>
                    <p v-else-if="item.solution_review.decision_point"><b>{{$L('请确认')}}</b> {{item.solution_review.decision_point}}</p>
                    <p v-else-if="item.solution_review.summary">{{item.solution_review.summary}}</p>
                </div>
                <div v-if="item.follow_up" class="follow-note">
                    <UserAvatar :userid="item.follow_up.owner_id" :size="20" showName/>
                    <span v-if="item.follow_up.stale || item.follow_up.proposal_changed" class="attention">{{$L('需复核')}}</span>
                    <p>{{item.follow_up.next_action}}</p>
                </div>
                <p v-else-if="reason(item)">{{reason(item)}}</p>
            </li>
        </ul>
        <div>
            <Modal v-model="reviewVisible" :title="$L('审核摘要')" width="660" :mask-closable="false" footer-hide>
                <div v-if="receipt" ref="continuation" class="review-continuation" :class="{returned: receipt.status === 'rejected'}" tabindex="-1">
                    <div aria-live="polite">
                        <strong>{{receipt.status === 'approved' ? $L('已通过 · (*)', reviewLabel(receipt.kind)) : $L('已退回 · (*)', reviewLabel(receipt.kind))}}</strong>
                        <p v-if="queueError" role="alert">{{queueError}}</p>
                        <p v-else-if="queueBusy">{{openingNext ? $L('正在打开下一项') : $L('正在核对待审任务')}}</p>
                        <template v-else-if="queue">
                            <p v-if="queue.current_pending">{{$L('本任务还有关卡待你审核')}}</p>
                            <p v-if="queue.remaining">{{$L('另有 (*) 个任务待你审核', queue.remaining)}}</p>
                            <p v-else-if="!queue.current_pending">{{$L('当前没有其他待审任务')}}</p>
                        </template>
                    </div>
                    <Button v-if="queueError" size="small" :disabled="reviewLoading" @click="retryQueue">{{$L('重新读取')}}</Button>
                    <Button v-else-if="queue && queue.remaining" type="primary" :disabled="reviewLoading || queueBusy"
                            :loading="openingNext" @click="readQueue(true)">{{$L('审核下一项')}}</Button>
                    <Button v-else-if="queue && !queue.current_pending && !queueBusy" size="small" @click="reviewVisible = false">{{$L('返回工作台')}}</Button>
                </div>
                <p v-if="reviewLoading && !summary" role="status">{{$L('加载中')}}</p>
                <Alert v-if="reviewError" type="error">{{reviewError}}</Alert>
                <TaskReviewSummary v-if="summary" ref="summary" :key="summary.review.task_id" :review="summary.review" :budget="summary.budget"
                                   standalone :inline-decision="queueAvailable" :readonly="reviewLoading || openingNext || !!reviewError" @on-update="afterReview"/>
                <div class="summary-actions">
                    <Button size="small" :loading="reviewLoading" :disabled="openingNext" @click="refreshReview">{{$L('刷新')}}</Button>
                    <Button size="small" :disabled="openingNext" @click="openTask">{{$L('打开任务')}}</Button>
                </div>
            </Modal>
        </div>
        <Page v-if="total > 50" :total="total" :page-size="50" :current="page" size="small" @on-change="changePage"/>
        <h3 v-if="versions.length">{{$L('待审核项目配置')}}</h3>
        <p v-for="version in versions" :key="version.id">
            <Button type="text" @click="selectedProject = Number(version.project_id); configVisible = true">{{version.configuration.name}} · #{{version.id}}</Button>
        </p>
        <Modal v-model="configVisible" :title="$L('项目目标与配置版本')" width="800" footer-hide>
            <ProjectAutomation v-if="configVisible" :project-id="selectedProject" editable @on-update="refresh"/>
        </Modal>
    </section>
</template>
<script>
import ProjectAutomation from './ProjectAutomation.vue';
import TaskReviewSummary from './TaskReviewSummary.vue';
import TaskSolutionWaits from './TaskSolutionWaits.vue';
import {solutionAction} from './solutionWaits.mjs';
import {isDecisionReceipt, validReviewQueue} from './reviewQueue.mjs';
export default {
    components: {ProjectAutomation, TaskReviewSummary, TaskSolutionWaits},
    data() {
        return {
            items: [], versions: [], total: 0, page: 1, filter: 'auto', filterTouched: false,
            loading: false, reloadRequested: false, error: '', configVisible: false, selectedProject: 0,
            selectedTask: 0, reviewVisible: false, reviewLoading: false, reviewError: '', reviewSequence: 0,
            summary: null, serverTime: null, clockOffset: 0, solutionCounts: null,
            waitsAvailable: false, showWaits: false,
            queueAvailable: false, receipt: null, queue: null, queueBusy: false, openingNext: false, queueError: '', queueSequence: 0,
        };
    },
    mounted() { this.startClock(); this.load(); },
    activated() { this.startClock(); this.refresh(); },
    deactivated() { this.stopClock(); },
    beforeDestroy() { this.stopClock(); this.reviewSequence++; this.queueSequence++; },
    computed: {
        visible() { return this.total > 0 || this.versions.length > 0 || Boolean(this.error) || this.filterTouched || this.reviewVisible; },
        userId() { return Number(this.$store.state.userId); },
        inSolutionQueue() { return this.filter === 'solution_mine' || this.filter === 'solution_others'; },
        showSolutionQueues() {
            return this.solutionCounts && (this.inSolutionQueue || this.solutionCounts.mine > 0 || this.solutionCounts.others > 0);
        },
    },
    watch: {
        userId(id) {
            this.reviewSequence++;
            this.summary = this.solutionCounts = null;
            this.waitsAvailable = this.showWaits = false;
            this.queueAvailable = false;
            this.clearQueue();
            this.reviewVisible = this.configVisible = this.filterTouched = false;
            this.filter = 'auto';
            this.items = [];
            this.versions = [];
            this.total = 0;
            this.page = 1;
            this.error = '';
            if (id) this.load(true);
        },
        reviewVisible(value) {
            if (!value) {
                this.reviewSequence++;
                this.clearQueue();
                this.summary = null;
            }
        },
    },
    methods: {
        startClock() {
            this.stopClock();
            this.clock = setInterval(() => { this.serverTime = Date.now() + this.clockOffset; }, 60000);
        },
        stopClock() { clearInterval(this.clock); },
        isMine(review) { return review.queue ? review.queue === 'mine' : review.owner_ids.includes(this.userId); },
        solutionAction(review) { return solutionAction(review.action, this.isMine(review), this.$L); },
        riskName(risk) { return {low: this.$L('低风险'), medium: this.$L('中风险'), high: this.$L('高风险')}[risk] || risk; },
        evidenceName(kind) { return {pr: this.$L('PR 合并'), ci: 'CI', tester: 'Tester', deployment: this.$L('部署观察')}[kind] || kind; },
        reason(item) {
            const reason = 'waiting_reason' in item ? item.waiting_reason : item.automation.waiting_reason;
            return reason && item.run?.status === 'succeeded' && !item.review_at ? this.$L(reason) : reason;
        },
        waitDuration(start) {
            const minutes = Math.max(0, Math.floor(((this.serverTime || Date.now()) - new Date(start).getTime()) / 60000));
            if (minutes >= 1440) return this.$L('(*) 天', Math.floor(minutes / 1440));
            if (minutes >= 60) return this.$L('(*) 小时', Math.floor(minutes / 60));
            return minutes ? this.$L('(*) 分钟', minutes) : this.$L('不到 1 分钟');
        },
        localTime(value) { return $A.newDateString(new Date(value), 'YYYY-MM-DD HH:mm'); },
        openReview(taskId) {
            this.clearQueue();
            this.selectedTask = taskId;
            this.reviewVisible = true;
            this.summary = null;
            this.loadReview();
        },
        openTask() {
            this.reviewVisible = false;
            this.$store.dispatch('openTask', {id: this.selectedTask});
        },
        async loadReview() {
            const taskId = this.selectedTask;
            const sequence = ++this.reviewSequence;
            this.reviewLoading = true;
            this.reviewError = '';
            try {
                const {data} = await this.$store.dispatch('call', {url: 'project/execution/one', data: {task_id: taskId, view: 'review'}});
                if (sequence !== this.reviewSequence) return;
                if (Number(data.review?.task_id) !== Number(taskId)) {
                    this.reviewError = this.$L('暂时无法显示摘要，请打开任务查看');
                    this.summary = null;
                    return;
                }
                this.summary = data;
            } catch ({msg}) {
                if (sequence === this.reviewSequence) {
                    this.summary = null;
                    this.reviewError = msg || this.$L('加载失败');
                }
            } finally {
                if (sequence === this.reviewSequence) this.reviewLoading = false;
            }
        },
        clearQueue() {
            this.queueSequence++;
            this.receipt = this.queue = null;
            this.queueError = '';
            this.queueBusy = this.openingNext = false;
        },
        refreshReview() {
            this.loadReview();
            if (this.receipt) this.readQueue(false);
        },
        retryQueue() {
            this.readQueue(false);
            this.focusReviewHeader();
        },
        focusReviewHeader() {
            this.$nextTick(() => {
                if (!this.reviewVisible) return;
                const header = this.$refs.continuation || this.$refs.summary?.$el.querySelector('h3');
                // The same modal may still be scrolled down to the previous decision button.
                const wrap = header?.closest('.ivu-modal-wrap');
                if (wrap) wrap.scrollTop = 0;
                header?.focus({preventScroll: true});
            });
        },
        afterReview(decision) {
            if (!this.reviewVisible || (decision && decision.taskId !== this.selectedTask)) return;
            this.clearQueue();
            if (this.queueAvailable && isDecisionReceipt(decision, this.selectedTask)) {
                this.receipt = decision;
                this.focusReviewHeader();
            }
            this.refreshReview();
            this.refresh();
        },
        async readQueue(open) {
            if (!this.receipt || (open && (this.queueBusy || this.reviewLoading))) return;
            const taskId = this.selectedTask;
            const userId = this.userId;
            const sequence = ++this.queueSequence;
            const current = () => sequence === this.queueSequence && this.reviewVisible
                && taskId === this.selectedTask && userId === this.userId;
            this.queueBusy = true;
            this.openingNext = open;
            this.queueError = '';
            try {
                const {data} = await this.$store.dispatch('call', {
                    url: 'project/execution/workbench', data: {view: 'review_queue', current_task_id: taskId, open: open ? 1 : 0},
                });
                if (!current()) return;
                if (!validReviewQueue(data, taskId, userId, open)) {
                    this.queueError = this.$L('无法核对待审队列，请重新读取');
                    return;
                }
                this.queue = data;
                if (!open) return;
                this.load(true);
                if (!data.next) return;
                this.reviewSequence++;
                this.clearQueue();
                this.reviewError = '';
                this.selectedTask = data.next.review.task_id;
                this.summary = data.next;
                this.focusReviewHeader();
            } catch (error) {
                if (current()) this.queueError = error?.msg || this.$L('无法核对待审队列，请重新读取');
            } finally {
                if (current()) this.queueBusy = this.openingNext = false;
            }
        },
        refresh() {
            this.load(true);
            this.$refs.waits?.load();
        },
        markFilterSelected() {
            this.filterTouched = true;
            this.page = 1;
            this.items = [];
            this.load(true);
        },
        selectFilter(filter) {
            if (filter === this.filter) return;
            this.filter = filter;
            this.markFilterSelected();
        },
        runStatus(item) {
            if (item.automation.paused) return this.$L('已暂停');
            if (item.expired) return this.$L('已过期');
            return {queued: this.$L('排队中'), running: this.$L('执行中'), waiting: this.$L('等待处理'), failed: this.$L('失败'), succeeded: this.$L('执行成功'), expired: this.$L('已过期'), cancelled: this.$L('已取消')}[item.run?.status] || this.$L('未启动');
        },
        reviewLabel(kind) {
            return {solution: this.$L('方案评审'), deployment: this.$L('部署确认'), acceptance: this.$L('最终验收')}[kind] || this.$L('等待你的审核');
        },
        changePage(page) { this.filterTouched = true; this.page = page; this.items = []; this.load(true); },
        async load(queueIfBusy = false) {
            if (this.loading) {
                if (queueIfBusy) this.reloadRequested = true;
                return;
            }
            this.loading = true;
            this.error = '';
            const requestedFilter = this.filterTouched ? this.filter : 'auto';
            const requestedPage = this.page;
            const requestedUser = this.userId;
            const current = () => requestedUser === this.userId && requestedFilter === (this.filterTouched ? this.filter : 'auto') && requestedPage === this.page;
            try {
                const {data} = await this.$store.dispatch('call', {url: 'project/execution/workbench', data: {page: requestedPage, filter: requestedFilter}});
                if (current()) {
                    this.items = data.items;
                    this.solutionCounts = data.solution_counts || null;
                    this.queueAvailable = data.review_queue_available === true;
                    this.waitsAvailable = data.solution_waits_available === true;
                    if (!this.waitsAvailable) this.showWaits = false;
                    this.serverTime = Date.parse(data.server_time) || Date.now();
                    this.clockOffset = this.serverTime - Date.now();
                    this.versions = data.versions;
                    this.total = data.total;
                    this.page = data.page;
                    if (!this.filterTouched) this.filter = data.filter;
                }
            } catch (error) {
                if (current()) this.error = error?.msg || this.$L('加载失败');
            } finally {
                this.loading = false;
                const reloadRequested = this.reloadRequested;
                this.reloadRequested = false;
                if (reloadRequested && this.userId) this.load();
            }
        },
    },
};
</script>
<style scoped>
.agent-workbench { box-sizing: border-box; width: 100%; margin: 24px auto 0; padding: 16px 12px 0; border-top: 1px solid rgba(128,128,128,.2); }
header { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; margin-bottom: 10px; }
.workbench-heading { min-width: 0; }
.workbench-actions, .waits-toggle { display: inline-flex; flex: none; gap: 6px; align-items: center; }
.waits-toggle { background: transparent; border: 0; border-radius: 4px; padding: 5px 6px; color: inherit; font: inherit; font-size: 13px; cursor: pointer; }
.waits-toggle:hover, .waits-toggle[aria-expanded="true"] { background: rgba(40,133,101,.10); color: #14664b; }
.waits-toggle:focus-visible { outline: 2px solid currentColor; outline-offset: 2px; }
body.dark-mode-reverse .waits-toggle { color: #70d1af; }
h2 { font-size: 16px; line-height: 22px; }
.workbench-heading p { margin: 3px 0 0; color: #656d78; font-size: 12px; line-height: 18px; }
.workbench-empty { display: flex; align-items: center; gap: 4px; margin-top: 8px; color: #656d78; font-size: 13px; }
.solution-queues { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-top: 10px; font-size: 13px; }
.solution-queues span { margin-right: 2px; opacity: .8; }
.solution-queues button { display: inline-flex; align-items: center; gap: 6px; padding: 4px 8px; background: transparent; border: 1px solid transparent; border-radius: 5px; color: inherit; font: inherit; cursor: pointer; }
.solution-queues b { font-variant-numeric: tabular-nums; }
.solution-queues button:hover { background: rgba(128,128,128,.09); }
.solution-queues button:focus-visible { outline: 2px solid currentColor; outline-offset: 2px; }
.solution-queues button[aria-pressed="true"] { color: #14664b; border-color: #288565; background: rgba(40,133,101,.08); font-weight: 600; }
body.dark-mode-reverse .solution-queues button[aria-pressed="true"] { color: #70d1af; }
ul { list-style: none; max-height: 260px; overflow: auto; margin: 8px 0; padding: 0; }
li { padding: 12px 0; border-top: 1px solid rgba(128,128,128,.15); }
.task-heading, .task-meta, .follow-note, .summary-actions { display: flex; align-items: center; gap: 5px 10px; }
.task-meta, .follow-note { flex-wrap: wrap; margin-top: 5px; font-size: 12px; }
.task-meta { color: #636b78; }
.task-heading { justify-content: space-between; }
.task-heading .ivu-btn { flex: none; }
.task-link { min-width: 0; background: transparent; color: inherit; font-weight: 600; cursor: pointer; border: 0; text-align: left; overflow-wrap: anywhere; }
.task-link:hover { text-decoration: underline; }
.task-link:focus-visible { outline: 2px solid currentColor; outline-offset: 2px; }
.review-label { padding: 1px 7px; border-radius: 4px; color: #815300; background: rgba(255, 193, 7, .14); }
.solution-inbox { margin-top: 8px; padding-left: 10px; border-left: 2px solid #288565; overflow-wrap: anywhere; }
.solution-step { display: flex; align-items: center; gap: 4px 8px; flex-wrap: wrap; font-size: 13px; }
.solution-step strong { color: #14664b; }
.solution-step time { font-size: 12px; font-variant-numeric: tabular-nums; opacity: .8; }
.solution-inbox p { font-size: 13px; line-height: 1.55; }
.solution-inbox b { font-weight: 500; opacity: .8; margin-right: 4px; }
.solution-inbox.returned { border-color: #c66a29; }
.returned strong { color: #964318; }
body.dark-mode-reverse .solution-step strong { color: #70d1af; }
body.dark-mode-reverse .returned strong { color: #ffb77e; }
.attention { font-weight: 600; color: #b43727; }
li p { margin: 4px 0; overflow-wrap: anywhere; white-space: pre-wrap; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.follow-note p { min-width: 120px; flex: 1; }
h3 { margin-top: 14px; font-size: 14px; }
.summary-actions { justify-content: flex-end; border-top: 1px solid rgba(128,128,128,.2); padding-top: 12px; }
.review-order { margin-top: 7px; font-size: 12px; line-height: 1.5; opacity: .82; }
.review-continuation { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; padding: 10px 12px; margin-bottom: 12px; border-radius: 6px; background: rgba(40,133,101,.08); font-size: 13px; line-height: 1.55; }
.review-continuation strong { color: #14664b; }
.review-continuation.returned { background: rgba(198,106,41,.09); }
.review-continuation.returned strong { color: #964318; }
.review-continuation p { margin: 2px 0 0; overflow-wrap: anywhere; }
.review-continuation [role="alert"] { color: #b43727; }
.review-continuation:focus-visible { outline: 2px solid currentColor; outline-offset: 2px; }
body.dark-mode-reverse .review-continuation strong { color: #70d1af; }
body.dark-mode-reverse .review-continuation.returned strong { color: #ffb77e; }
body.dark-mode-reverse .review-continuation [role="alert"] { color: #ffb77e; }
@media (max-width: 540px) {
    .agent-workbench { padding: 12px 0 0; }
    header { flex-wrap: wrap; gap: 6px; }
    .workbench-actions .ivu-btn, .waits-toggle { min-height: 34px; }
    .workbench-tabs.ivu-radio-group { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 6px; }
    .workbench-tabs .ivu-radio-wrapper { height: auto; min-height: 32px; padding: 4px; text-align: center; white-space: normal; border: 1px solid #c5c8ce; border-radius: 4px; }
    .workbench-tabs .ivu-radio-wrapper-checked { border-color: currentColor; }
    .solution-queues { gap: 2px; }
    .solution-queues button { min-height: 34px; padding: 4px 6px; }
    .task-heading .ivu-btn { min-height: 32px; }
}
</style>
