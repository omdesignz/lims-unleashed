<script setup>
import { computed, ref } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { ChevronLeft, ChevronRight, Plus } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import AuditForm from './partials/AuditForm.vue'
import { auditState, auditStates, matchesAudit, span, todayOn } from '@/Support/audits.mjs'
import AuditFollowUpQueue from './partials/AuditFollowUpQueue.vue'
import { counted, formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  audits: { type: Array, required: true },
  coverage: { type: Array, required: true },
  findings: { type: Array, required: true },
  followUp: { type: Object, required: true },
  schedule: { type: Array, default: () => [] },
  counts: { type: Object, required: true },
  year: { type: Number, required: true },
  years: { type: Array, required: true },
  today: { type: String, required: true },
  labId: { type: Number, required: true },
  kinds: { type: Object, required: true },
  clauses: { type: Array, required: true },
  people: { type: Array, default: () => [] },
  departments: { type: Array, default: () => [] },
  canManage: Boolean,
})
const planning = ref(null)
const search = ref('')
const only = ref('')
const visible = computed(() => props.audits.filter(audit => matchesAudit(audit, only.value, search.value)))
const clear = () => {
  only.value = ''
  search.value = ''
}
const months = ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez']
const line = computed(() => todayOn(props.year, props.today))
const go = year => router.get(route('internal-audits.index'), year === Number(props.today.slice(0, 4)) ? {} : { year }, { preserveScroll: true })

const states = { partial: 'em curso', finding: 'com constatações', audited: 'auditada', planned: 'planeada', missing: 'fora do programa' }
const picked = ref(null)
const clause = computed(() => props.coverage.find(item => item.clause === picked.value))
const audited = computed(() => props.coverage.filter(item => ['finding', 'audited'].includes(item.state)).length)
const missing = computed(() => props.coverage.filter(item => item.state === 'missing').map(item => item.clause))
const dates = audit => (audit.planned_from === audit.planned_until ? formatDate(audit.planned_from) : `${formatDate(audit.planned_from)} a ${formatDate(audit.planned_until)}`)
</script>

<template>
  <div class="pl-page space-y-6" data-template="queue">
    <PageHeader title="Auditorias internas" :trail="[{ title: 'Auditorias internas' }]" :lede="followUp.active ? 'Constatações de todos os anos, por ordem de prazo.' : 'Planeie a cobertura do ano e acompanhe cada constatação até à revisão da eficácia.'">
      <template #actions>
        <div v-if="!followUp.active" class="flex items-center gap-1" role="group" aria-label="Ano do programa"><button type="button" class="ds-icon-button" aria-label="Ano anterior" :disabled="year <= 2000" @click="go(year - 1)"><ChevronLeft aria-hidden="true" class="size-4" /></button><strong class="pl-num min-w-12 text-center" aria-live="polite">{{ year }}</strong><button type="button" class="ds-icon-button" aria-label="Ano seguinte" :disabled="year >= 2100" @click="go(year + 1)"><ChevronRight aria-hidden="true" class="size-4" /></button></div>
        <button v-if="canManage && !followUp.active" type="button" class="ds-button ds-button-primary" @click="planning = {}"><Plus aria-hidden="true" class="size-4" /> Planear auditoria</button>
      </template>
    </PageHeader>
    <nav class="pl-tabs flex-wrap max-sm:justify-between" aria-label="Vistas do programa de auditorias">
      <Link :href="route('internal-audits.index', { year })" class="pl-tab" :aria-current="!followUp.active ? 'page' : undefined">Programa {{ year }} · {{ audits.length }}</Link>
      <Link :href="route('internal-audits.index', { year, queue: 'all' })" class="pl-tab" :aria-current="followUp.active ? 'page' : undefined">
        Seguimento · {{ followUp.counts.all }}
        <StatusChip v-if="followUp.counts.late" tone="bad" class="max-sm:hidden">{{ followUp.counts.late }} em atraso</StatusChip>
      </Link>
    </nav>
    <AuditFollowUpQueue v-if="followUp.active" :state="followUp" :rows="findings" :year="year" />
    <template v-else>
    <section aria-labelledby="programme-title">
      <h2 id="programme-title" class="sr-only">Programa de {{ year }}</h2>
      <div v-if="audits.length" class="mb-4 grid items-center gap-2 sm:grid-cols-[minmax(0,1fr)_auto]">
        <BaseInput v-model="search" type="search" aria-label="Pesquisar no programa" placeholder="Referência, título, área ou participante" class="min-w-0 sm:max-w-md" />
        <div class="flex flex-wrap items-center gap-3">
          <button v-if="counts.late" type="button" class="ds-link text-sm !text-[var(--pl-bad)]" :aria-pressed="only === 'late'" @click="only = only === 'late' ? '' : 'late'">{{ counts.late }} em atraso</button>
          <BaseSelect v-model="only" class="w-48" aria-label="Filtrar o programa">
            <option value="">Todas as auditorias</option>
            <option value="mine">Em que participo</option>
            <option value="late">Em atraso</option>
            <option value="pending">Com seguimento</option>
            <option v-for="(item, key) in auditStates" :key="key" :value="key">{{ item.label }}</option>
          </BaseSelect>
        </div>
        <p v-if="visible.length && (search || only)" class="text-sm text-[var(--pl-muted)] sm:col-span-2" role="status">
          {{ visible.length }} de {{ counted(audits.length, 'auditoria') }} <button type="button" class="ds-link ml-3" @click="clear">Limpar filtros</button>
        </p>
      </div>
      <div v-if="visible.length" class="yr">
        <div class="yr-months" aria-hidden="true"><span v-for="month in months" :key="month">{{ month }}</span></div>
        <ul>
          <li v-for="audit in visible" :key="audit.id" :data-off="audit.status === 'cancelled' || undefined">
            <div class="yr-name"><Link :href="route('internal-audits.show', audit.id)">{{ audit.title }}</Link><small>{{ [audit.reference, audit.lead || 'Sem auditor', audit.department].filter(Boolean).join(' · ') }}</small></div>
            <div class="yr-line"><i v-for="(month, index) in months" :key="month" class="yr-month" :style="{ left: `${(index / 12) * 100}%` }" /><i v-if="line !== null" class="yr-today" :style="{ left: `${line}%` }" /><span class="yr-bar" :data-state="audit.late ? 'late' : audit.status" :style="{ left: `${span(audit, year).left}%`, width: `${span(audit, year).width}%` }" /></div>
            <div class="yr-state"><StatusChip :tone="auditState(audit).tone">{{ auditState(audit).label }}</StatusChip><small class="pl-num">{{ dates(audit) }}</small><small v-if="audit.questions">{{ audit.answered }} de {{ counted(audit.questions, 'questão', 'questões') }}<template v-if="audit.tally.nonconform">, <b>{{ audit.tally.nonconform }} NC</b></template></small>
              <Link v-if="audit.pending" :href="route('internal-audits.index', { year, queue: 'all', q: audit.reference + '.' })" class="ds-link text-xs">{{ audit.pending }} por acompanhar</Link>
            </div>
          </li>
        </ul>
      </div>
      <div v-else-if="audits.length" class="ds-empty-state grid justify-items-start gap-2 p-6 text-sm">
        <p role="status">Nenhuma auditoria corresponde aos filtros.</p>
        <button type="button" class="ds-link" @click="clear">Limpar filtros</button>
      </div>
      <div v-else class="ds-empty-state grid justify-items-start gap-2 p-6"><p class="font-semibold">Nenhuma auditoria em {{ year }}.</p><p class="max-w-xl text-sm text-[var(--pl-muted)]">Escolha as cláusulas na grelha abaixo para preparar a lista de verificação.</p><button v-if="canManage" type="button" class="ds-button ds-button-primary mt-2" @click="planning = {}">Planear auditoria</button></div>
    </section>

    <section class="cv" aria-labelledby="coverage-title">
      <header><h2 id="coverage-title" class="text-sm"><strong>{{ audited }} de {{ coverage.length }}</strong> cláusulas da ISO/IEC 17025 auditadas em {{ year }}</h2><button v-if="canManage && missing.length" type="button" class="ds-link text-sm" @click="planning = { clauses: missing }">Planear {{ missing.length === coverage.length ? 'todas' : `as ${missing.length} em falta` }}</button></header>
      <ol><li v-for="item in coverage" :key="item.clause"><button type="button" :data-state="item.state" :aria-pressed="picked === item.clause" :aria-label="`${item.clause} ${item.subject}, ${states[item.state]}`" @click="picked = picked === item.clause ? null : item.clause">{{ item.clause }}</button></li></ol>
      <div class="flex flex-wrap items-center gap-x-3 gap-y-2 text-sm" role="status">
        <template v-if="clause">
          <strong>{{ clause.clause }} {{ clause.subject }}</strong>
          <span>{{ states[clause.state] }}</span>
          <span v-if="clause.questions">{{ clause.answered }} de {{ counted(clause.questions, 'questão respondida', 'questões respondidas') }} · {{ counted(clause.findings, 'constatação', 'constatações') }}</span>
          <Link v-for="reference in clause.audits" :key="reference" :href="route('internal-audits.show', audits.find(audit => audit.reference === reference).id)" class="ds-link pl-num">{{ reference }}</Link>
          <button v-if="canManage" type="button" class="ds-link" @click="planning = { clauses: [clause.clause] }">Planear esta cláusula</button>
        </template>
        <span v-else class="cv-key"><span><i data-state="audited" /> Auditada</span><span><i data-state="finding" /> Com constatações</span><span><i data-state="partial" /> Em curso</span><span><i data-state="planned" /> Planeada</span><span><i data-state="missing" /> Fora do programa</span></span>
      </div>
    </section>

    </template>
    <AuditForm v-if="planning" :audit="planning" :lab-id="labId" :kinds="kinds" :clauses="clauses" :people="people" :departments="departments" :schedule="schedule" @closed="planning = null" />
  </div>
</template>

<style scoped>
.yr { --name: minmax(180px, 1fr); --line: minmax(0, 2.4fr); --state: 190px; }
.yr-months { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); margin: 0 calc(190px + 24px) 0 calc((100% - 190px - 48px) / 3.4 + 24px); border-bottom: 1px solid var(--pl-line-strong); }
.yr-months > span { border-left: 1px solid var(--pl-line); padding: 6px; color: var(--pl-muted); font: 500 var(--type-caption)/1 var(--pl-mono); }
.yr li { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 2.4fr) 190px; align-items: center; gap: 24px; border-bottom: 1px solid var(--pl-line); min-height: 76px; font-size: var(--type-body); }
.yr li[data-off] { opacity: 0.6; }
.yr-name { min-width: 0; padding: 12px 0; }
.yr-name > a { font-weight: 600; overflow-wrap: anywhere; }
.yr-name > a:hover { color: var(--pl-accent-text); }
.yr small { display: block; color: var(--pl-muted); font-size: var(--type-caption); }
.yr small b { color: var(--pl-bad); font-weight: 600; }
.yr-line { position: relative; align-self: stretch; }
.yr-month { position: absolute; inset-block: 0; width: 1px; background: var(--pl-line); }
.yr-bar { position: absolute; top: 50%; min-width: 8px; height: 18px; translate: 0 -50%; border: 1px solid var(--pl-accent); background: var(--pl-bg); }
.yr-bar[data-state='in_progress'] { background: var(--pl-accent); }
.yr-bar[data-state='closed'] { border-color: var(--pl-fg); background: var(--pl-fg); }
.yr-bar[data-state='late'] { border-color: var(--pl-bad); background: var(--pl-bad); }
.yr-bar[data-state='cancelled'] { border-color: var(--pl-faint); border-style: dashed; }
.yr-today { position: absolute; inset-block: 0; width: 1px; background: var(--pl-accent-text); }
.yr-state { display: grid; justify-items: start; gap: 3px; padding: 10px 0; }
.cv { display: grid; gap: 14px; border-block: 1px solid var(--pl-line); padding: 16px 0; }
.cv > header { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 16px; }
.cv ol { display: grid; grid-template-columns: repeat(auto-fit, minmax(42px, 1fr)); gap: 4px; }
.cv button[data-state] { width: 100%; min-height: 36px; border: 1px solid var(--pl-accent); font: 500 var(--type-caption)/1 var(--pl-mono); color: var(--pl-accent-text); }
.cv [data-state='partial'] { background: var(--pl-layer); box-shadow: inset 0 -3px var(--pl-accent); }
.cv [data-state='audited'] { background: var(--pl-accent); color: var(--pl-accent-ink) !important; }
.cv [data-state='finding'] { border-color: var(--pl-bad) !important; background: var(--pl-bad); color: var(--pl-bg) !important; }
.cv [data-state='missing'] { border: 1px dashed var(--pl-line-strong) !important; color: var(--pl-faint) !important; }
.cv button[aria-pressed='true'] { outline: 2px solid var(--pl-fg); outline-offset: 2px; }
.cv-key { display: flex; flex-wrap: wrap; gap: 6px 20px; color: var(--pl-muted); font-size: var(--type-caption); }
.cv-key > span { display: inline-flex; align-items: center; gap: 8px; }
.cv-key i { width: 12px; height: 12px; border: 1px solid var(--pl-accent); }
@media (max-width: 1023px) {
  .yr-months { margin: 0; }
  .yr li { grid-template-columns: minmax(0, 1fr) auto; gap: 8px 16px; padding: 12px 0; }
  .yr-name { padding: 0; }
  .yr-line { grid-column: 1 / -1; grid-row: 2; height: 28px; }
  .yr-state { justify-items: end; padding: 0; text-align: right; }
}
@media (max-width: 767px) { .yr-months > span { overflow: hidden; padding: 4px 1px; font-size: var(--type-caption); } .cv button[data-state] { min-height: 44px; } }
</style>
