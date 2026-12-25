<script setup>
import { computed, nextTick, onUnmounted, ref, watch } from 'vue'
import { Link, useHttp } from '@inertiajs/vue3'
import { supplierEvidence } from '@/Support/supplierAssessments.mjs'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { orderStatus } from '@/Support/inventory.mjs'
import { severities, stages } from '@/Support/nonConformity.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({ activity: Object, can: Object, supplier: Object, contextLabId: Number })
defineEmits(['link'])
const groups = computed(() => [
  { key: 'cases', label: 'Não conformidades', visible: props.can.cases, limit: 40 },
  { key: 'orders', label: 'Pedidos', visible: props.can.orders, limit: 20 },
  { key: 'tasks', label: 'Intervenções', visible: props.can.services, limit: 20 },
  { key: 'items', label: 'Artigos', visible: props.activity.items.length > 0, limit: 20 },
].filter(group => group.visible))
const category = ref(groups.value.find(group => props.activity[group.key].length)?.key ?? groups.value[0]?.key)
const active = computed(() => groups.value.find(group => group.key === category.value) ?? groups.value[0])
const request = useHttp({})
const panel = ref(null)
const heading = ref(null)
const filter = ref('')
const result = ref(null)
const failed = ref(false)
const requestedPage = ref(1)
const records = computed(() => filter.value ? result.value?.records ?? [] : props.activity[active.value?.key] ?? [])
let generation = 0

function reset(group) {
  generation++
  request.cancel()
  filter.value = ''
  result.value = null
  failed.value = false
  category.value = group
}
async function inspect(metric, page = 1) {
  reset(supplierEvidence[metric]?.group ?? metric)
  const ticket = generation
  filter.value = metric
  requestedPage.value = page
  await nextTick()
  if (ticket !== generation) return
  heading.value?.focus({ preventScroll: true })
  panel.value?.scrollIntoView({ block: 'start' })
  try {
    const data = await request.get(route('supplier-assessments.activity', {
      supplier: props.supplier.id, metric, page, context_lab_id: props.contextLabId,
    }))
    if (ticket !== generation) return
    if (data.group !== category.value) {
      failed.value = true
      return
    }
    result.value = data
    await nextTick()
    if (ticket === generation && document.activeElement === heading.value) panel.value?.scrollIntoView({ block: 'start' })
  } catch {
    if (ticket === generation) failed.value = true
  }
}
watch(() => props.activity, (next, previous) => {
  reset(next.cases[0]?.id !== previous.cases[0]?.id ? 'cases' : category.value)
})
onUnmounted(() => { generation++; request.cancel() })
defineExpose({ inspect })
const createUrl = (kind, id) => route('vap_non_conformities.create', { [kind]: id })
const caseStatus = row => stages[row.verified && row.status === 'resolved' ? 'verified' : row.status]
</script>

<template>
  <section v-if="active" id="supplier-activity" ref="panel" class="pl-panel scroll-mt-24" aria-labelledby="supplier-work">
    <div class="pl-panel-head flex-wrap">
      <h2 id="supplier-work" ref="heading" tabindex="-1" class="font-semibold">Actividade do fornecedor</h2>
      <div v-if="!supplier.deleted_at" class="flex flex-wrap gap-2">
        <button v-if="can.link" type="button" class="ds-button ds-button-ghost" @click="$emit('link')">Associar NC</button>
        <Link v-if="can.createCase" class="ds-button ds-button-secondary" :href="createUrl('supplier', supplier.id)">Abrir não conformidade</Link>
      </div>
    </div>
    <div class="pl-tabs" role="group" aria-label="Actividade a consultar">
      <button v-for="group in groups" :key="group.key" type="button" class="pl-tab" :aria-pressed="group.key === active.key" @click="reset(group.key)">
        {{ group.label }} <span class="pl-num text-xs">{{ activity[group.key].length }}{{ activity[group.key].length === group.limit ? '+' : '' }}</span>
      </button>
    </div>
    <div v-if="filter" class="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--pl-line)] px-5 py-3 text-sm">
      <div class="flex flex-wrap items-baseline gap-2" role="status">
        <strong>{{ supplierEvidence[filter]?.label ?? active.label }}<template v-if="result"> · {{ result.total }}</template></strong>
        <span v-if="supplierEvidence[filter]" class="pl-muted text-xs">{{ ['unresolved', 'overdue_lines'].includes(filter) ? 'Em aberto' : 'Últimos 12 meses' }}</span>
      </div>
      <button type="button" class="ds-link" @click="reset(active.key)">Voltar à actividade recente</button>
    </div>
    <p v-if="failed" class="p-5 text-sm" role="alert">
      Não foi possível consultar os registos. Confirme o laboratório e as permissões.
      <button type="button" class="ds-link" @click="inspect(filter, requestedPage)">Tentar de novo</button>
    </p>
    <p v-else-if="filter && !result" class="pl-muted p-5 text-sm" role="status">A consultar os registos…</p>
    <ul v-else-if="records.length" class="divide-y divide-[var(--pl-line)]">
      <li v-for="row in records" :key="active.key + row.id" class="flex flex-wrap items-center justify-between gap-3 px-5 py-3 text-sm">
        <div class="min-w-0 flex-[1_1_13rem]">
          <Link class="ds-link break-words" :href="row.url">{{ [row.number, row.name, row.item].filter(Boolean).join(' · ') }}</Link>
          <div class="pl-muted mt-1 flex flex-wrap items-baseline gap-x-3 gap-y-1 text-xs">
            <span v-if="row.expected">Previsto · {{ formatDate(row.expected) }}</span>
            <span v-if="row.date && filter !== 'overdue_lines'">{{ row.order_id ? 'Recebido · ' : row.completed ? 'Executado · ' : '' }}{{ formatDate(row.date) }}</span>
            <span v-if="row.source">{{ row.source }}</span>
            <span v-if="row.lot">Lote {{ row.lot }}</span>
            <span v-if="row.lines">{{ row.lines }} {{ row.lines === 1 ? 'linha' : 'linhas' }}</span>
            <span v-if="row.qualification">{{ row.qualification }}</span>
            <span v-if="row.certificate">Certificado {{ row.certificate }}</span>
            <Link v-if="row.equipment" class="ds-link" :href="row.equipment.url">{{ row.equipment.name }}</Link>
          </div>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <template v-if="active.key === 'cases'">
            <StatusChip :tone="severities[row.severity]?.tone">{{ severities[row.severity]?.label }}</StatusChip>
            <StatusChip :tone="caseStatus(row)?.tone">{{ caseStatus(row)?.label }}</StatusChip>
          </template>
          <template v-else-if="active.key === 'orders'">
            <StatusChip v-if="row.order_id" :tone="filter === 'overdue_lines' || row.punctual === false ? 'bad' : row.punctual ? 'ok' : 'neutral'">
              {{ filter === 'overdue_lines' ? 'Em atraso' : row.punctual == null ? 'Sem prazo' : row.punctual ? 'No prazo' : 'Fora do prazo' }}
            </StatusChip>
            <StatusChip v-else :tone="orderStatus(row.status).tone">{{ orderStatus(row.status).label }}</StatusChip>
            <Link v-if="can.createCase" class="ds-table-action" :href="createUrl('supplier_order', row.order_id ?? row.id)" :aria-label="'Abrir NC do pedido ' + row.name">Abrir NC</Link>
          </template>
          <template v-else-if="active.key === 'tasks'">
            <StatusChip v-if="row.calibration === 'rejected'" tone="bad">Calibração rejeitada</StatusChip>
            <StatusChip v-else :tone="row.completed ? 'done' : 'wait'">{{ row.completed ? 'Executada' : 'Planeada' }}</StatusChip>
            <Link v-if="can.createCase && can.equipment" class="ds-table-action" :href="createUrl('supplier_task', row.id)" :aria-label="'Abrir NC da intervenção ' + row.name">Abrir NC</Link>
          </template>
        </div>
      </li>
    </ul>
    <p v-else class="pl-muted p-5 text-sm">Sem registos associados nesta área.</p>
    <div v-if="result?.pages > 1" class="flex flex-wrap items-center justify-between gap-2 border-t border-[var(--pl-line)] px-5 py-3 text-sm">
      <button type="button" class="ds-button ds-button-secondary" :disabled="result.page <= 1" @click="inspect(filter, result.page - 1)">Anterior</button>
      <span class="pl-muted">Página {{ result.page }} de {{ result.pages }}</span>
      <button type="button" class="ds-button ds-button-secondary" :disabled="result.page >= result.pages" @click="inspect(filter, result.page + 1)">Seguinte</button>
    </div>
    <div v-else-if="!filter && records.length === active.limit" class="px-5 pb-4 text-sm">
      <button type="button" class="ds-link" @click="inspect(active.key)">Consultar todo o histórico</button>
    </div>
  </section>
</template>
