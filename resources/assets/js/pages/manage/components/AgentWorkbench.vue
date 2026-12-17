<template>
    <section class="agent-workbench">
        <header><h2>{{$L('Agent 协作与人工审核')}}</h2><Button size="small" :loading="loading" @click="load">{{$L('刷新')}}</Button></header>
        <Alert v-if="error" type="error">{{error}}</Alert>
        <RadioGroup v-model="filter" type="button">
            <Radio label="review">{{$L('需要我审核')}}</Radio>
            <Radio label="running">{{$L('Agent 执行中')}}</Radio>
            <Radio label="waiting">{{$L('等待与异常')}}</Radio>
            <Radio label="all">{{$L('全部')}}</Radio>
        </RadioGroup>
        <p v-if="!filtered.length && !loading">{{$L('本页暂无符合条件的任务')}}</p>
        <ul>
            <li v-for="item in filtered" :key="item.task.id">
                <button class="task-link" @click="$store.dispatch('openTask', {id: item.task.id})">#{{item.task.id}} {{item.task.name}}</button>
                <span>v{{item.automation.revision}} · {{runStatus(item)}}</span>
                <strong v-if="item.reviews.length">{{$L('等待你的审核')}}</strong>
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
    data() { return {items: [], versions: [], total: 0, page: 1, filter: 'review', loading: false, error: '', configVisible: false, selectedProject: 0}; },
    mounted() { this.load(); },
    activated() { this.load(); },
    computed: {
        filtered() {
            return this.items.filter(item => this.filter === 'all'
                || (this.filter === 'review' && item.reviews.length)
                || (this.filter === 'running' && item.run && ['queued', 'running'].includes(item.run.status) && !item.expired && !item.automation.paused)
                || (this.filter === 'waiting' && (item.expired || item.automation.paused || item.automation.waiting_reason || (item.run && ['waiting', 'failed', 'expired'].includes(item.run.status)))));
        },
    },
    methods: {
        runStatus(item) {
            if (item.automation.paused) return this.$L('已暂停');
            if (item.expired) return this.$L('已过期');
            return {queued: this.$L('排队中'), running: this.$L('执行中'), waiting: this.$L('等待处理'), failed: this.$L('失败'), succeeded: this.$L('执行成功'), expired: this.$L('已过期'), cancelled: this.$L('已取消')}[item.run?.status] || this.$L('未启动');
        },
        changePage(page) { this.page = page; this.load(); },
        async load() {
            if (this.loading) return;
            this.loading = true;
            this.error = '';
            try {
                const {data} = await this.$store.dispatch('call', {url: 'project/execution/workbench', data: {page: this.page}});
                this.items = data.items;
                this.versions = data.versions;
                this.total = data.total;
            } catch ({msg}) { this.error = msg || this.$L('加载失败'); }
            finally { this.loading = false; }
        },
    },
};
</script>
<style scoped>
.agent-workbench { border: 1px solid rgba(128,128,128,.2); border-radius: 8px; padding: 18px; margin: 20px 0; }
header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; }
h2 { font-size: 18px; }
ul { list-style: none; max-height: 320px; overflow: auto; margin: 12px 0; }
li { padding: 12px 0; border-top: 1px solid rgba(128,128,128,.15); }
li span, li strong { margin-left: 12px; }
li p { margin: 6px 0; overflow-wrap: anywhere; white-space: pre-wrap; }
.task-link { background: transparent; color: #2d8cf0; cursor: pointer; border: 0; text-align: left; }
</style>
