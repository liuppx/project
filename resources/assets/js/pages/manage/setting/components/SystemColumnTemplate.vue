<template>
    <div class="setting-component-item">
        <Form ref="formDatum" label-width="auto" @submit.native.prevent>
            <Row class="setting-template">
                <Col span="8">{{$L('名称')}}</Col>
                <Col span="16">{{$L('项目模板')}}</Col>
            </Row>
            <Row v-for="(item, key) in formDatum" :key="key" class="setting-template">
                <Col span="8">
                    <Input
                        v-model="item.name"
                        :maxlength="20"
                        :placeholder="$L('请输入名称')"
                        clearable
                        @on-clear="delDatum(key)"/>
                </Col>
                <Col span="16">
                    <TagInput v-model="item.columns"/>
                    <Button type="text" @click="editingTemplate = item">{{$L('配置交付模板')}}</Button>
                </Col>
            </Row>
            <Button type="default" icon="md-add" @click="addDatum">{{$L('添加模板')}}</Button>
        </Form>
        <Modal :value="!!editingTemplate" :title="$L('配置交付模板')" footer-hide @on-visible-change="onEditorVisible">
            <Form v-if="editingTemplate" label-position="top" @submit.native.prevent>
                <FormItem :label="$L('项目用途')">
                    <Input v-model="editingTemplate.purpose" type="textarea" :maxlength="255"/>
                </FormItem>
                <FormItem :label="$L('项目归档条件')">
                    <Input v-model="editingTemplate.archive_condition" type="textarea" :maxlength="1000"/>
                </FormItem>
                <FormItem :label="$L('工作流')">
                    <Select v-model="editingTemplate.workflow">
                        <Option value="delivery">{{$L('小团队交付流程')}}</Option>
                        <Option value="review">{{$L('包含方案评审的交付流程')}}</Option>
                    </Select>
                </FormItem>
                <FormItem :label="$L('默认任务描述')">
                    <Input v-model="editingTemplate.task_content" type="textarea" :rows="10" :maxlength="20000"/>
                </FormItem>
            </Form>
        </Modal>
        <div class="setting-footer">
            <Button :loading="loadIng > 0" type="primary" @click="submitForm">{{$L('提交')}}</Button>
            <Button :loading="loadIng > 0" @click="resetForm">{{$L('重置')}}</Button>
        </div>
    </div>
</template>

<script>
import {mapState} from "vuex";

export default {
    name: 'SystemColumnTemplate',
    data() {
        return {
            loadIng: 0,
            editingTemplate: null,

            formDatum: [],

            nullDatum: {
                'name': '',
                'columns': '',
                'purpose': '',
                'archive_condition': '',
                'workflow': 'delivery',
                'task_content': '',
            }
        }
    },

    mounted() {
        this.systemSetting();
    },

    computed: {
        ...mapState(['columnTemplate']),
    },

    watch: {
        columnTemplate: {
            handler(data) {
                this.formDatum = $A.cloneJSON(data);
                if (this.formDatum.length === 0) {
                    this.addDatum();
                }
            },
            immediate: true,
        }
    },

    methods: {
        submitForm() {
            this.$refs.formDatum.validate((valid) => {
                if (valid) {
                    this.systemSetting(true);
                }
            })
        },

        resetForm() {
            this.formDatum = $A.cloneJSON(this.columnTemplate);
        },

        addDatum() {
            this.formDatum.push({...$A.cloneJSON(this.nullDatum), id: `custom-${Date.now()}-${$A.randNum(1000, 9999)}`});
        },

        onEditorVisible(visible) {
            if (!visible) this.editingTemplate = null;
        },

        delDatum(key) {
            this.formDatum.splice(key, 1);
            if (this.formDatum.length === 0) {
                this.addDatum();
            }
        },

        systemSetting(save) {
            this.loadIng++;
            this.$store.dispatch("call", {
                url: 'system/column/template?type=' + (save ? 'save' : 'get'),
                method: 'post',
                data: {
                    list: this.formDatum
                },
            }).then(({data}) => {
                if (save) {
                    $A.messageSuccess('修改成功');
                }
                this.$store.state.columnTemplate = $A.cloneJSON(data).map(item => {
                    if ($A.isArray(item.columns)) {
                        item.columns = item.columns.join(",")
                    }
                    return item;
                });
            }).catch(({msg}) => {
                if (save) {
                    $A.modalError(msg);
                }
            }).finally(_ => {
                this.loadIng--;
            });
        }
    }
}
</script>
