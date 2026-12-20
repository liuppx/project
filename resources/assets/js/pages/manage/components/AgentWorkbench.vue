<template>
    <section v-if="visible" class="agent-workbench">
        <header>
            <div class="workbench-heading">
                <h2>{{$L('Agent 工作台')}}</h2>
                <p>{{$L('查看自动化任务、待审核事项和待处理异常。')}}</p>
            </div>
            <Button size="small" :loading="loading" @click="load">{{$L('刷新')}}</Button>
        </header>
        <Alert v-if="error" type="error">{{error}}</Alert>
        <RadioGroup v-if="total || filterTouched" v-model="filter" type="button" size="small" @on-change="markFilterSelected">
            <Radio label="review">{{$L('需要我审核')}}</Radio>
            <Radio label="running">{{$L('Agent 执行中')}}</Radio>
            <Radio label="waiting">{{$L('等待与异常')}}</Radio>
            <Radio label="all">{{$L('全部')}}</Radio>
        </RadioGroup>
        <div v-if="(total || filterTouched) && !filtered.length && !loading" class="workbench-empty">
            <span>{{$L('当前分类暂无事项')}}</span>
            <Button v-if="filter !== 'all'" type="text" size="small" @click="showAll">{{$L('查看全部')}}</Button>
        </div>
        <ul v-if="filtered.length">
            <li v-for="item in filtered" :key="item.task.id">
                <button class="task-link" @click="$store.dispatch('openTask', {id: item.task.id})">#{{item.task.id}} {{item.task.name}}</button>
                <span>v{{item.automation.revision}} · {{runStatus(item)}}</span>
                <span v-for="kind in item.reviews" :key="`review-${kind}`" class="review-label">{{reviewLabel(kind)}}</span>
                <p v-if="item.automation.waiting_reason">{{item.automation.waiting_reason}}</p>
                <p v-if="item.run && item.run.identity">{{item.run.identity.client}} · {{item.run.identity.model || $L('未提供可核实的模型标识')}}</p>
            </li>
        </ul>
        <Page v-if="total > 50" :total="total" :page-size="50" :current="page" size="small" @on-change="changePage"/>
        <h3 v-if="versions.length">{{$L('待审核项目配置')}}</h3>
        <p v-for="version in versions" :key="version.id">
            <Button type="text" @click="selectedProject = Number(version.project_id); configVisible = true">{{version.configuration.name}} · #{{version.id}}</Button>
        </p>
        <Modal v-model="configVisible" :title="$L('项目目标与配置版本')" width="800" footer-hide>
            <ProjectAutomation v-if="configVisible" :project-id="selectedProject" editable @on-update="load"/>
        </Modal>
    </section>
</template>
<script>
import ProjectAutomation from './ProjectAutomation.vue';
export default {
    components: {ProjectAutomation},
    data() { return {items: [], versions: [], total: 0, page: 1, filter: 'auto', filterTouched: false, loading: false, reloadRequested: false, error: '', configVisible: false, selectedProject: 0}; },
    mounted() { this.load(); },
    activated() { this.load(); },
    computed: {
        visible() { return this.total > 0 || this.versions.length > 0 || Boolean(this.error) || this.filterTouched; },
        filtered() {
            return this.items.filter(item => this.filter === 'all'
                || (this.filter === 'review' && item.reviews.length)
                || (this.filter === 'running' && item.run && ['queued', 'running'].includes(item.run.status) && !item.expired && !item.automation.paused)
                || (this.filter === 'waiting' && (item.expired || item.automation.paused || item.automation.waiting_reason || (item.run && ['waiting', 'failed', 'expired'].includes(item.run.status)))));
        },
    },
    methods: {
        markFilterSelected() {
            this.filterTouched = true;
            this.page = 1;
            this.load(true);
        },
        showAll() {
            this.filter = 'all';
            this.filterTouched = true;
            this.page = 1;
            this.load(true);
        },
        runStatus(item) {
            if (item.automation.paused) return this.$L('已暂停');
            if (item.expired) return this.$L('已过期');
            return {queued: this.$L('排队中'), running: this.$L('执行中'), waiting: this.$L('等待处理'), failed: this.$L('失败'), succeeded: this.$L('执行成功'), expired: this.$L('已过期'), cancelled: this.$L('已取消')}[item.run?.status] || this.$L('未启动');
        },
        reviewLabel(kind) {
            return {solution: this.$L('方案评审'), deployment: this.$L('部署确认'), acceptance: this.$L('最终验收')}[kind] || this.$L('等待你的审核');
        },
        changePage(page) { this.page = page; this.load(true); },
        async load(queueIfBusy = false) {
            if (this.loading) {
                if (queueIfBusy) this.reloadRequested = true;
                return;
            }
            this.loading = true;
            this.error = '';
            const requestedFilter = this.filter;
            const requestedPage = this.page;
            try {
                const {data} = await this.$store.dispatch('call', {url: 'project/execution/workbench', data: {page: requestedPage, filter: requestedFilter}});
                if (requestedFilter === this.filter && requestedPage === this.page) {
                    this.items = data.items;
                    this.versions = data.versions;
                    this.total = data.total;
                    this.page = data.page;
                    if (!this.filterTouched) this.filter = data.filter;
                }
            } catch (error) {
                if (requestedFilter === this.filter && requestedPage === this.page) this.error = error?.msg || this.$L('加载失败');
            } finally {
                this.loading = false;
                const reloadRequested = this.reloadRequested;
                this.reloadRequested = false;
                if (reloadRequested) this.load();
            }
        },
    },
};
</script>
<style scoped>
.agent-workbench { box-sizing: border-box; width: 100%; margin: 24px auto 0; padding: 16px 12px 0; border-top: 1px solid rgba(128,128,128,.2); }
header { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; margin-bottom: 10px; }
.workbench-heading { min-width: 0; }
h2 { font-size: 16px; line-height: 22px; }
.workbench-heading p { margin: 3px 0 0; color: #888888; font-size: 12px; line-height: 18px; }
.workbench-empty { display: flex; align-items: center; gap: 4px; margin-top: 8px; color: #888888; font-size: 13px; }
ul { list-style: none; max-height: 260px; overflow: auto; margin: 8px 0; padding: 0; }
li { padding: 12px 0; border-top: 1px solid rgba(128,128,128,.15); }
li span, li strong { margin-left: 12px; }
li .review-label { display: inline-block; padding: 1px 7px; border-radius: 10px; color: #8a5a00; background: rgba(255, 193, 7, .14); font-size: 12px; }
li p { margin: 6px 0; overflow-wrap: anywhere; white-space: pre-wrap; }
h3 { margin-top: 14px; font-size: 14px; }
.task-link { background: transparent; color: #2d8cf0; cursor: pointer; border: 0; text-align: left; }
</style>
