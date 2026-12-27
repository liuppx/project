<template>
    <div class="delivery-target">
        <Button v-if="!editing" size="small" type="primary" :disabled="readonly" @click="editing = true">{{$L('关联 PR')}}</Button>
        <form v-else @submit.prevent="save">
            <strong>{{review.repository}} · {{$L('运行 #(*)', review.report.run_id)}}</strong>
            <label>
                {{$L('PR 编号或当前仓库的 PR 链接')}}
                <input v-model.trim="pull" class="ivu-input" :disabled="locked" autocomplete="off" required/>
            </label>
            <p v-if="pull && !number" role="alert">{{$L('请核对 PR 编号和仓库地址')}}</p>
            <label>
                {{$L('PR 最新提交的完整 SHA')}}
                <input v-model.trim="sha" class="ivu-input" :disabled="locked" autocomplete="off" spellcheck="false" required/>
            </label>
            <p v-if="sha && !validSha" role="alert">{{$L('请填写 40 或 64 位十六进制提交编号')}}</p>
            <p>{{$L('关联会生成新的任务修订，原关卡需重新确认。系统将核验 PR 和 CI。')}}</p>
            <p v-if="error" role="alert">{{error}}</p>
            <div class="buttons">
                <Button v-if="error" size="small" @click="$emit('on-update')">{{$L('重新读取')}}</Button>
                <Button v-else size="small" type="primary" html-type="submit" :disabled="locked || !number || !validSha" :loading="saving">
                    {{$L('确认关联')}}
                </Button>
                <Button size="small" :disabled="saving" @click="editing = false">{{$L('取消')}}</Button>
            </div>
        </form>
    </div>
</template>
<script>
export default {
    name: 'TaskDeliveryTarget',
    props: {review: {type: Object, required: true}, readonly: Boolean},
    data() {
        return {editing: false, saving: false, error: '', pull: '', sha: this.review.head_sha || ''};
    },
    computed: {
        locked() { return this.readonly || this.saving || !!this.error; },
        validSha() { return /^(?:[a-f\d]{40}|[a-f\d]{64})$/i.test(this.sha); },
        number() {
            const link = /^https:\/\/github\.com\/([\w.-]+\/[\w.-]+)\/pull\/([1-9]\d*)\/?$/i.exec(this.pull);
            if (link && link[1].toLowerCase() !== this.review.repository.toLowerCase()) return null;
            const value = link ? link[2] : /^#?([1-9]\d*)$/.exec(this.pull)?.[1];
            return Number(value) <= 4294967295 ? Number(value) : null;
        },
    },
    watch: {
        review() { this.error = ''; },
    },
    methods: {
        async save() {
            if (this.locked || !this.number || !this.validSha) return;
            const {task_id, revision, report} = this.review;
            this.saving = true;
            try {
                const {msg} = await this.$store.dispatch('call', {
                    url: 'project/execution/target', method: 'post',
                    data: {task_id, revision, reported_run_id: report.run_id, head_sha: this.sha.toLowerCase(), pull_number: this.number},
                });
                this.editing = false;
                $A.messageSuccess(msg);
                this.$emit('on-update');
            } catch ({msg}) {
                this.error = msg || this.$L('保存失败');
            } finally {
                this.saving = false;
            }
        },
    },
};
</script>
<style scoped>
.delivery-target { margin: 8px 0; overflow-wrap: anywhere; }
form { padding: 12px; border: 1px solid rgba(128,128,128,.25); border-radius: 6px; }
label { display: block; margin-top: 8px; font-size: 13px; }
input { margin-top: 3px; }
p { margin: 6px 0; font-size: 12px; }
[role="alert"] { color: #b43727; }
.buttons { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
</style>
