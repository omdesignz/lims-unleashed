<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { Download, Mail } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import PlanoChart from '@/Components/plano/PlanoChart.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import ReportTable from './partials/ReportTable.vue'
import ScheduleForm from './partials/ScheduleForm.vue'
import { changeText, figureColumns, headline, plainSeries, reportQuery, reportValue } from '@/Support/reports.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  labId: { type: Number, required: true },
  report: { type: Object, required: true },
  period: { type: Object, required: true },
  presets: { type: Array, required: true },
  customers: { type: Array, default: null },
  customerId: { type: Number, default: null },
  content: { type: Object, default: null },
  people: { type: Array, required: true },
  frequencies: { type: Array, required: true },
})
const CHOSEN = 'chosen'
const errors = computed(() => usePage().props.errors ?? {})
const userId = computed(() => usePage().props.auth.user.id)
const asked = reactive({})
const loading = ref(false)
const scheduling = ref(false)
watch(() => [props.period, props.customerId], () => Object.assign(asked, { preset: props.period.preset ?? CHOSEN, from: props.period.from, to: props.period.to, customer: props.customerId }), { immediate: true })

const tables = computed(() => props.content?.tables.filter(table => table.rows.length) ?? [])
const empty = computed(() => props.content && !tables.value.length && !props.content.charts.length)
const query = computed(() => ({ report: props.report.key, ...reportQuery(props.period, props.customerId) }))

function read() {
  const period = asked.preset === CHOSEN ? { from: asked.from, to: asked.to } : { preset: asked.preset }
  if (asked.preset === CHOSEN && !(asked.from && asked.to)) return
  router.get(route('laboratory-reports.show', props.report.key), reportQuery(period, asked.customer), {
    preserveState: true, preserveScroll: true, replace: true, onStart: () => { loading.value = true }, onFinish: () => { loading.value = false },
  })
}
function choose(preset) {
  asked.preset = preset
  if (preset !== CHOSEN) read()
}
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <PageHeader :title="report.title" :trail="[{ title: 'Relatórios', url: route('laboratory-reports.index') }, { title: report.title }]" :lede="content ? `${[content.customer?.name, content.period.label].filter(Boolean).join(', ')}. Comparado com ${content.compared.label}.` : report.question">
      <template v-if="content" #actions>
        <a :href="route('laboratory-reports.pdf', query)" class="ds-button ds-button-secondary"><Download aria-hidden="true" class="size-4" /> PDF</a>
        <a :href="route('laboratory-reports.excel', query)" class="ds-button ds-button-secondary"><Download aria-hidden="true" class="size-4" /> Excel</a>
        <button type="button" class="ds-button ds-button-secondary" @click="scheduling = true"><Mail aria-hidden="true" class="size-4" /> Receber por e-mail</button>
      </template>
    </PageHeader>

    <form class="lr-filter" aria-label="Período do relatório" @submit.prevent="read">
      <RecordSelect v-if="customers" v-model="asked.customer" label="Cliente" :records="customers" placeholder="Escolher cliente" @update:model-value="$event && read()" />
      <BaseSelect :model-value="asked.preset" label="Período" :options="[...presets, { value: CHOSEN, label: 'Outras datas' }]" @update:model-value="choose" />
      <template v-if="asked.preset === CHOSEN">
        <BaseInput v-model="asked.from" type="date" label="De" :max="asked.to" :error="errors.from" />
        <BaseInput v-model="asked.to" type="date" label="Até" :min="asked.from" :error="errors.to" />
        <button type="submit" class="ds-button ds-button-primary" :disabled="loading">Ver</button>
      </template>
    </form>

    <div v-if="!content" class="ds-empty-state grid justify-items-start gap-2 p-6"><p class="font-semibold">{{ customers?.length ? 'Escolha o cliente.' : 'Ainda não há clientes com amostras.' }}</p><p class="max-w-xl text-sm text-[var(--pl-muted)]">{{ customers?.length ? report.question : 'Os clientes aparecem aqui depois de receber a primeira amostra.' }}</p></div>

    <div v-else class="space-y-6" :class="{ 'opacity-50': loading }" :aria-busy="loading">
      <ul v-if="content.findings.length" class="lr-findings" aria-label="O que se destaca"><li v-for="finding in content.findings" :key="finding.text" :data-tone="finding.tone">{{ finding.text }}</li></ul>

      <dl class="lr-figures" :style="{ '--columns': figureColumns(content.figures.length) }">
        <div v-for="figure in content.figures" :key="figure.label">
          <dt>{{ figure.label }}</dt>
          <dd><strong class="pl-num" :class="{ 'text-[var(--pl-bad)]': figure.alert }" :title="reportValue(figure.value, figure.format)">{{ headline(figure) }}</strong><span v-if="changeText(figure)" :data-direction="figure.direction">{{ changeText(figure) }}</span><small v-if="figure.detail">{{ figure.detail }}</small></dd>
        </div>
      </dl>

      <div v-if="content.charts.length" class="lr-charts" :data-single="content.charts.length === 1 || undefined">
        <section v-for="chart in content.charts" :key="chart.title" class="pl-panel" :aria-label="chart.title"><div class="pl-panel-head"><h2 class="pl-k">{{ chart.title }}</h2></div><div class="p-4"><PlanoChart :kind="chart.kind" :label="chart.title" :categories="chart.categories" :series="plainSeries(chart.series)" :format="chart.format" :stacked="chart.stacked" :height="260" :points="chart.kind === 'line' || null" /></div></section>
      </div>

      <ReportTable v-for="table in tables" :key="`${table.title}-${content.made_at}`" :table="table" />
      <div v-if="empty" class="ds-empty-state grid justify-items-start gap-2 p-6"><p class="font-semibold">Sem registos neste período.</p><p class="text-sm text-[var(--pl-muted)]">Escolha outro período.</p></div>
    </div>

    <ScheduleForm v-if="scheduling" :lab-id="labId" :reports="[report]" :customers="customers ?? []" :people="people" :frequencies="frequencies" :schedule="{ customer: content?.customer }" :user-id="userId" @closed="scheduling = false" />
  </div>
</template>

<style scoped>
.lr-filter { display: flex; flex-wrap: wrap; align-items: end; gap: 16px; border-block: 1px solid var(--pl-line); padding: 16px 0; }
.lr-filter > * { min-width: 180px; }
.lr-filter > button { min-width: 0; }
.lr-filter > :first-child:not(:nth-last-child(1)) { min-width: min(320px, 100%); }
.lr-findings { display: grid; gap: 8px; }
.lr-findings > li { display: grid; grid-template-columns: 8px minmax(0, 1fr); gap: 12px; font-size: var(--type-lead); }
.lr-findings > li::before { width: 8px; height: 8px; margin-top: 0.55em; background: var(--pl-warn); content: ''; }
.lr-findings > li[data-tone='bad']::before { background: var(--pl-bad); }
.lr-findings > li[data-tone='ok']::before { background: var(--pl-ok); }
.lr-figures { display: grid; grid-template-columns: repeat(var(--columns), minmax(0, 1fr)); gap: 1px; padding: 1px; }
.lr-figures > div { display: grid; align-content: start; gap: 6px; outline: 1px solid var(--pl-line); padding: 16px; }
.lr-figures dt { color: var(--pl-muted); font-size: var(--type-body); }
.lr-figures dd { display: grid; gap: 2px; font-size: var(--type-caption); }
.lr-figures strong { font-size: var(--type-section); font-weight: 500; line-height: 1.2; }
.lr-figures span[data-direction='better'] { color: var(--pl-ok); }
.lr-figures span[data-direction='worse'] { color: var(--pl-bad); }
.lr-figures small { color: var(--pl-muted); font-size: inherit; }
.lr-charts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 24px; }
.lr-charts[data-single] { grid-template-columns: minmax(0, 1fr); }
@media (max-width: 1099px) { .lr-charts { grid-template-columns: minmax(0, 1fr); } .lr-figures { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
@media (max-width: 767px) {
  .lr-filter > * { width: 100%; }
  .lr-figures { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .lr-figures > div { padding: 12px; }
}
</style>
