<script setup>
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import LaboratorySetupGuide from '@/Components/LaboratorySetupGuide.vue'
import { usePermission } from '@/Composables/usePermissions'
import { agendaRows, systemMap, tools } from '@/Support/qualityAgenda.mjs'
import { counted, daysUntil, formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

/** What is waiting across the system, and where each requirement of the standard is kept. */
const props = defineProps({
  summary: { type: Object, required: true },
  coverage: { type: Object, required: true },
  counts: { type: Object, required: true },
  agenda: { type: Array, required: true },
  today: { type: String, required: true },
  expiringQualifications: { type: Array, default: () => [] },
  qualificationFollowUps: { type: Array, default: () => [] },
  renewalReadyQualifications: { type: Array, default: () => [] },
  dueSupplierAssessments: { type: Array, default: () => [] },
  receivingNonConformities: { type: Array, default: () => [] },
  dueDocumentReviews: { type: Array, default: () => [] },
})
const { hasPermission } = usePermission()
const rows = computed(() => agendaRows({
  agenda: props.agenda, today: props.today, suppliers: props.dueSupplierAssessments, receiving: props.receivingNonConformities, documents: props.dueDocumentReviews,
  qualifications: [...props.expiringQualifications, ...props.qualificationFollowUps.filter(row => row.follow_up_state !== 'scheduled'), ...props.renewalReadyQualifications],
}).map(row => ({ ...row, href: row.url ?? (!row.permission || hasPermission(row.permission) ? route(...row.to) : null) })))
const tool = ref(null)
const everything = ref(false)
const present = computed(() => Object.entries(tools).map(([key, label]) => ({ key, label, rows: rows.value.filter(row => row.tool === key) })).filter(item => item.rows.length))
const shown = computed(() => rows.value.filter(row => !tool.value || row.tool === tool.value))
const visible = computed(() => (everything.value ? shown.value : shown.value.slice(0, 12)))
const late = computed(() => rows.value.filter(row => row.state === 'late').length)
const sections = computed(() => systemMap(props))
const when = row => (row.state === 'undated' ? 'Sem data' : row.state === 'late' ? `Há ${counted(-daysUntil(row.due, props.today), 'dia', 'dias')}` : row.due === props.today ? 'Hoje' : formatDate(row.due))
</script>

<template>
  <div class="pl-page space-y-8" data-template="queue">
    <PageHeader title="Gestão da qualidade" :trail="[{ title: 'Gestão da qualidade' }]" lede="O que precisa de atenção nos próximos 45 dias e onde está cada requisito da ISO/IEC 17025." />

    <section class="qa" aria-labelledby="agenda-title">
      <header><h2 id="agenda-title">{{ rows.length ? counted(rows.length, 'assunto a tratar', 'assuntos a tratar') : 'Nada à espera' }}</h2><p v-if="late" class="text-sm text-[var(--pl-bad)]">{{ late === 1 ? '1 fora do prazo' : `${late} fora do prazo` }}</p></header>
      <div v-if="present.length > 1" class="qa-tools" role="group" aria-label="Mostrar só"><button v-for="item in present" :key="item.key" type="button" :aria-pressed="tool === item.key" @click="tool = tool === item.key ? null : item.key; everything = false">{{ item.label }} <span class="pl-num" :data-late="item.rows.some(row => row.state === 'late') || undefined">{{ item.rows.length }}</span></button></div>
      <ul v-if="rows.length">
        <li v-for="row in visible" :key="row.key" :data-state="row.state">
          <time class="pl-num" :datetime="row.due || undefined" :title="row.due ? formatDate(row.due) : undefined">{{ when(row) }}</time>
          <div class="min-w-0"><component :is="row.href ? Link : 'span'" :href="row.href || undefined" class="qa-title">{{ row.title }}</component><small>{{ [row.reference, row.note].filter(Boolean).join(' · ') }}</small></div>
          <span class="qa-tool">{{ tools[row.tool] }}</span>
        </li>
      </ul>
      <p v-else class="text-sm text-[var(--pl-muted)]">Sem prazos vencidos nem a vencer nos registos que pode ver.</p>
      <button v-if="shown.length > 12" type="button" class="ds-link justify-self-start text-sm" @click="everything = !everything">{{ everything ? 'Mostrar menos' : `Mostrar os ${shown.length}` }}</button>
    </section>

    <section class="qm" aria-labelledby="map-title">
      <h2 id="map-title">O sistema, cláusula a cláusula</h2>
      <div class="qm-sections">
        <div v-for="section in sections" :key="section.section"><h3><span class="pl-num">{{ section.section }}</span> {{ section.title }}</h3>
          <ul><li v-for="row in section.rows" :key="row.subject" :data-none="row.none || undefined"><component :is="!row.permission || hasPermission(row.permission) ? Link : 'span'" :href="!row.permission || hasPermission(row.permission) ? route(...row.to) : undefined"><span class="pl-num">{{ row.clause }}</span><span><strong>{{ row.subject }}</strong><small>{{ row.text }}</small></span></component></li></ul>
        </div>
      </div>
      <p class="text-sm text-[var(--pl-muted)]">Os números contam registos. Não comprovam conformidade nem acreditação.</p>
    </section>

    <LaboratorySetupGuide :coverage="coverage" :summary="summary" />
  </div>
</template>

<style scoped>
.qa, .qm { display: grid; gap: 14px; }
.qa > header { display: flex; align-items: baseline; justify-content: space-between; gap: 16px; }
h2 { font-size: var(--type-lead); font-weight: 600; }
.qa-tools { display: flex; flex-wrap: wrap; gap: 1px; border: 1px solid var(--pl-line); background: var(--pl-line); }
.qa-tools > button { min-height: 40px; flex: 1 1 auto; background: var(--pl-bg); padding: 0 10px; font-size: var(--type-body); }
.qa-tools > button:hover { background: var(--pl-layer); }
.qa-tools > button > span { margin-left: 4px; color: var(--pl-muted); }
.qa-tools > button > [data-late] { color: var(--pl-bad); }
.qa-tools > [aria-pressed='true'] { background: var(--pl-accent); color: var(--pl-accent-ink); }
.qa-tools > [aria-pressed='true'] > span { color: inherit; }
.qa > ul { border-top: 1px solid var(--pl-line-strong); }
.qa > ul > li { display: grid; grid-template-columns: 112px minmax(0, 1fr) auto; align-items: baseline; gap: 20px; border-bottom: 1px solid var(--pl-line); padding: 12px 0; font-size: var(--type-body); }
.qa time { color: var(--pl-muted); }
.qa [data-state='late'] time { color: var(--pl-bad); font-weight: 600; }
.qa-title { font-weight: 600; overflow-wrap: anywhere; }
a.qa-title:hover { color: var(--pl-accent-text); }
.qa small, .qm small { display: block; color: var(--pl-muted); font-size: var(--type-caption); }
.qa-tool { color: var(--pl-muted); font-size: var(--type-caption); }
.qm-sections { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 28px 32px; }
.qm-sections > div:nth-child(1) { grid-column: 1; grid-row: 1; }
.qm-sections > div:nth-child(2) { grid-column: 1; grid-row: 2; }
.qm-sections > div:nth-child(3) { grid-column: 1; grid-row: 3 / span 6; }
.qm-sections > div:nth-child(4) { grid-column: 2; grid-row: 1 / span 8; }
.qm-sections > div:nth-child(5) { grid-column: 3; grid-row: 1 / span 8; }
.qm h3 { display: flex; gap: 10px; border-bottom: 1px solid var(--pl-line-strong); padding-bottom: 8px; font-size: var(--type-body); font-weight: 600; }
.qm h3 > .pl-num { color: var(--pl-accent-text); }
.qm li > * { display: grid; grid-template-columns: 40px minmax(0, 1fr); gap: 8px; border-bottom: 1px solid var(--pl-line); padding: 10px 0; font-size: var(--type-body); }
.qm li > * > .pl-num { color: var(--pl-muted); font-size: var(--type-caption); line-height: 1.7; }
.qm li > a:hover { background: var(--pl-layer); }
.qm li > a:hover strong { color: var(--pl-accent-text); }
.qm strong { font-weight: 500; }
.qm [data-none] small { color: var(--pl-bad); }
@media (max-width: 1099px) { .qm-sections { grid-template-columns: repeat(2, minmax(0, 1fr)); } .qm-sections > div:nth-child(n) { grid-column: auto; grid-row: auto; } }
@media (max-width: 767px) { .qm-sections { grid-template-columns: minmax(0, 1fr); } .qa > ul > li { grid-template-columns: minmax(0, 1fr) auto; gap: 4px 16px; } .qa > ul > li > div { grid-column: 1 / -1; grid-row: 2; } .qa-tools > button { min-height: 44px; } }
</style>
