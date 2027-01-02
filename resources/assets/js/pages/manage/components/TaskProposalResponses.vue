<template>
    <section class="proposal-responses">
        <header>
            <strong>{{$L('逐项回应')}}</strong>
            <span>{{$L('已修改 (*) 条', items.length - retained)}}</span>
            <span v-if="retained" class="retained">{{$L('保留原方案 (*) 条', retained)}}</span>
        </header>
        <ol>
            <li v-for="(item, index) in items" :key="index">
                <div class="request">
                    <strong>{{index + 1}}. {{item.request}}</strong>
                    <span :class="{retained: item.outcome === 'retained'}">
                        {{item.outcome === 'retained' ? $L('保留原方案') : $L('已修改')}}
                    </span>
                </div>
                <p>{{item.response}}</p>
                <p class="basis"><strong>{{$L('核对依据')}}</strong> · {{item.evidence}}</p>
            </li>
        </ol>
    </section>
</template>

<script>
export default {
    name: 'TaskProposalResponses',
    props: {items: {type: Array, required: true}},
    computed: {
        retained() { return this.items.filter(item => item.outcome === 'retained').length; },
    },
};
</script>

<style scoped>
.proposal-responses { margin: 12px 0; border-block: 1px solid var(--rule); overflow-wrap: anywhere; }
header, .request { display: flex; flex-wrap: wrap; align-items: baseline; gap: 3px 12px; }
header { padding: 9px 0 0; font-variant-numeric: tabular-nums; }
header strong { margin-right: auto; }
span { color: var(--ink); font-size: 13px; font-weight: 600; }
.retained { color: #964913; }
body.dark-mode-reverse .retained { color: #ffbc86; }
ol { list-style: none; margin: 0; padding: 0; }
li { padding: 9px 0; }
li + li { border-top: 1px dashed var(--rule); }
.request strong { flex: 1 1 14em; min-width: 0; }
.request span { background: rgba(39, 158, 119, .10); padding: 0 7px; border-radius: 4px; }
.request .retained { background: rgba(220, 131, 42, .13); }
p, .request strong { white-space: pre-wrap; }
p { margin: 4px 0 0; }
.basis { font-size: 13px; opacity: .85; }
</style>
