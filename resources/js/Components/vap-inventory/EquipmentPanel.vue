<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight, CalendarCheck, CircleAlert, ClipboardCheck, FileDown, ShieldCheck } from '@lucide/vue'
import { counted, formatDate } from '@/Utils/presentation.mjs'
import { nextEquipmentAction, workLabels } from '@/Support/equipment.mjs'
import StatusChip from '@/Components/plano/StatusChip.vue'

const props = defineProps({
  record: { type: Object, required: true },
  item: { type: Object, required: true },
  canEdit: Boolean, canCalibrate: Boolean, canInternal: Boolean,
  facts: { type: Array, required: true },
})
const emit = defineEmits(['work', 'calibrate'])
const primary = computed(() => nextEquipmentAction(props.record, props.canCalibrate, props.canEdit))
const currentTask = computed(() => props.record.tasks.find(task => task.id === (props.record.active_task_id || props.record.pending_calibration_id)))
const retired = computed(() => props.record.status.state === 'retired')
const availableForWork = computed(() => !retired.value && !props.record.active_task_id && !['calibrating', 'maintenance'].includes(props.record.status.key))
const pending = computed(() => props.record.links.filter(link => !link.resolved_at))
const secondary = computed(() => {
  const { can, status, active_task_id } = props.record
  return [
    status.state === 'review' && can.manage && 'return',
    availableForWork.value && can.verify && !props.record.traceability?.problem && !status.calibration_issue && status.state !== 'review' && 'verify',
    availableForWork.value && props.canCalibrate && 'calibration',
    availableForWork.value && can.manage && 'configure',
    availableForWork.value && can.verify && status.state !== 'held' && 'hold',
    active_task_id && can.service && 'stop',
  ].filter(action => action && action !== primary.value.operation)
})
function open(action) {
  if (action === 'calibration') emit('calibrate')
  else emit('work', action, ['complete', 'assess'].includes(action) ? currentTask.value : null)
}
</script>

<template>
  <div class="mb-6 grid gap-4">
    <section class="pl-panel min-w-0" aria-labelledby="instrument-status">
      <header class="pl-panel-head flex-wrap gap-2">
        <h2 id="instrument-status" class="pl-k flex items-center gap-2">
          <ShieldCheck class="size-4" aria-hidden="true" /> Controlo do equipamento · {{ record.reference }}
        </h2>
        <div class="flex flex-wrap gap-3">
          <StatusChip v-if="record.critical" tone="wait">Crítico · Autorização independente</StatusChip>
          <a class="ds-table-action" :href="route('vap-inventory.equipment.pdf', item.id)"><FileDown aria-hidden="true" /> Ficha PDF</a>
        </div>
      </header>
      <div class="grid lg:grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)]">
        <div class="grid content-center gap-4 p-5 sm:p-6">
          <div class="grid gap-1.5">
            <h3 class="pl-d2">{{ primary.title }}</h3>
            <p class="max-w-prose text-sm pl-muted">{{ primary.note }}</p>
            <Link v-if="record.active_job_url" :href="record.active_job_url" class="ds-button ds-button-primary mt-2 justify-self-start">Abrir ordem de calibração <ArrowUpRight aria-hidden="true" /></Link>
            <a v-if="record.certificate_url && !record.traceability?.problem" :href="record.certificate_url" class="ds-link justify-self-start">Certificado de calibração interna</a>
            <Link v-if="currentTask" :href="route('vap-maintenance.tasks.show', currentTask.id)" class="ds-link justify-self-start wrap-anywhere">{{ currentTask.number }} · {{ currentTask.name }}</Link>
          </div>
          <div v-if="primary.operation || secondary.length" class="grid justify-items-start gap-3">
            <Link v-if="primary.operation === 'technical'" :href="route('vap-inventory.items.edit', item.id)" class="ds-button ds-button-primary">{{ workLabels.technical }}</Link>
            <button v-else-if="primary.operation" type="button" class="ds-button ds-button-primary" @click="open(primary.operation)">
              <ClipboardCheck aria-hidden="true" class="size-4" /> {{ workLabels[primary.operation] }}
            </button>
            <div v-if="secondary.length" class="flex flex-wrap items-center gap-x-4 gap-y-1">
              <button v-for="action in secondary" :key="action" type="button" class="ds-table-action min-h-9" :class="{ 'ds-table-action-danger': ['hold','stop'].includes(action) }" @click="open(action)">{{ workLabels[action] }}</button>
            </div>
          </div>
        </div>
        <dl class="pl-facts border-t border-[var(--pl-line)] lg:border-l lg:border-t-0">
          <div class="pl-fact"><dt>Responsável</dt><dd>{{ record.owner || 'Por atribuir' }}</dd></div>
          <div class="pl-fact"><dt>Última verificação conforme</dt><dd class="pl-num">{{ record.verified_on ? formatDate(record.verified_on) : 'Por verificar' }}</dd></div>
          <div class="pl-fact"><dt>Próxima verificação</dt><dd class="pl-num" :class="{ 'text-[var(--pl-bad)]': record.status.late }">{{ record.verification_due_on ? formatDate(record.verification_due_on) : 'Sem data' }}</dd></div>
          <div class="pl-fact"><dt>Próxima calibração</dt><dd class="pl-num">{{ record.status.key === 'calibrating' ? 'Em curso' : ['rejected','voided','pending'].includes(record.calibration_disposition) ? 'Pendente' : item.next_calibration_date ? formatDate(item.next_calibration_date) : 'Sem data' }}</dd></div>
        </dl>
      </div>
      <details class="border-t border-[var(--pl-line)] text-sm">
        <summary class="cursor-pointer px-5 py-3 font-medium">Plano e dados metrológicos <span v-if="record.interval_days" class="pl-muted font-normal">· A cada {{ counted(record.interval_days, 'dia') }}</span></summary>
        <p v-if="record.procedure" class="px-5 pb-3 whitespace-pre-line wrap-anywhere">{{ record.procedure }}</p>
        <dl class="pl-facts">
          <div v-for="fact in facts" :key="fact.label" class="pl-fact"><dt>{{ fact.label }}</dt><dd>{{ fact.value }}</dd></div>
        </dl>
        <p v-if="item.metrology_notes" class="px-5 py-3 whitespace-pre-line">{{ item.metrology_notes }}</p>
        <div v-if="availableForWork" class="flex flex-wrap justify-between gap-3 px-5 py-3">
          <Link v-if="canInternal" :href="route('calibration.jobs.create', { item: item.id })" class="ds-table-action"><CalendarCheck aria-hidden="true" /> Abrir ordem de calibração interna</Link>
          <button v-if="record.can.manage && record.calibration_disposition !== 'pending'" type="button" class="ds-table-action ds-table-action-danger" @click="open('retire')">Retirar de serviço</button>
        </div>
      </details>
    </section>
    <section v-if="record.traceability?.standard || record.traceability?.references?.length || record.traceability?.register" class="pl-panel min-w-0" aria-labelledby="instrument-trace">
      <div class="pl-panel-head flex-wrap">
        <h3 id="instrument-trace" class="pl-k">Rastreabilidade metrológica</h3>
        <Link v-if="record.traceability.register && !retired" :href="record.traceability.register" class="ds-table-action">Registar como padrão <ArrowUpRight aria-hidden="true" /></Link>
      </div>
      <Link v-if="record.traceability.standard" :href="record.traceability.standard.url" class="pl-row flex-wrap items-center justify-between gap-2 text-sm hover:bg-[var(--pl-layer)]">
        <span class="grid min-w-0 gap-1 wrap-anywhere"><strong>{{ record.traceability.standard.code }} · {{ record.traceability.standard.name }}</strong><span class="pl-muted">Ficha do padrão de referência</span></span>
        <ArrowUpRight class="size-4 shrink-0" aria-hidden="true" />
      </Link>
      <Link v-for="row in record.traceability.references" :key="row.url" :href="row.url" class="pl-row flex-wrap items-center justify-between gap-2 text-sm hover:bg-[var(--pl-layer)]">
        <span class="grid min-w-0 gap-1 wrap-anywhere"><strong>{{ row.code }} · {{ row.number }}</strong><span class="pl-muted">{{ row.name }} · Utilizado em {{ formatDate(row.used_on) }}</span></span>
        <ArrowUpRight class="size-4 shrink-0" aria-hidden="true" />
      </Link>
      <p v-if="!record.traceability.standard && !record.traceability.references.length" class="p-4 text-sm pl-muted">Ao registar a calibração, indique os certificados dos padrões utilizados.</p>
    </section>

    <section v-if="record.environmental" class="pl-panel min-w-0" aria-labelledby="instrument-points">
      <div class="pl-panel-head flex-wrap gap-2">
        <h2 id="instrument-points" class="pl-k">Monitorização ambiental</h2>
        <Link :href="record.environmental.url" class="ds-table-action">Ver leituras ({{ record.environmental.count }}) <ArrowUpRight aria-hidden="true" /></Link>
      </div>
      <p v-if="record.environmental.open" class="pl-banner pl-banner-warn m-4 text-sm">Desvios ambientais em aberto · {{ record.environmental.open }}</p>
      <Link v-for="point in record.environmental.plans" :key="point.id" class="pl-row flex-wrap items-center gap-2 text-sm hover:bg-[var(--pl-layer)]"
        :href="route('environmental-conditions.index', { plan_id: point.id })">
        <span class="min-w-0 flex-1 wrap-anywhere">{{ [point.area, point.location].filter(Boolean).join(' · ') }}</span>
        <StatusChip :tone="point.active ? 'ok' : 'neutral'">{{ point.active ? 'Activo' : 'Suspenso' }}</StatusChip>
        <ArrowUpRight class="size-4" aria-hidden="true" />
      </Link>
    </section>
    <section v-if="record.impact_required || record.links.length" class="pl-panel min-w-0" aria-labelledby="equipment-quality">
      <header class="pl-panel-head flex-wrap gap-2">
        <h2 id="equipment-quality" class="pl-k flex items-center gap-2"><CircleAlert v-if="record.impact_required" aria-hidden="true" class="size-4" /> Impacto e seguimento</h2>
        <StatusChip v-if="pending.length" tone="wait">{{ pending.length }} {{ pending.length === 1 ? 'pedido pendente' : 'pedidos pendentes' }}</StatusChip>
      </header>
      <div v-if="record.impact_required" class="grid gap-3 p-5 text-sm">
        <p><strong class="pl-num">{{ record.affected_count }}</strong> {{ record.affected_count === 1 ? 'resultado identificado' : 'resultados identificados' }} no período em avaliação. Registe a conclusão antes de autorizar o uso ou retirar de serviço.</p>
        <details v-if="record.affected.length">
          <summary class="cursor-pointer font-medium">Consultar resultados a rever</summary>
          <ul class="mt-2 max-h-60 overflow-auto">
            <li v-for="row in record.affected" :key="row.id" class="flex flex-wrap justify-between gap-2 border-t border-[var(--pl-line)] py-2">
              <span>{{ row.code_label || 'Amostra #' + row.sample_id }} · {{ row.parameter_label || 'Resultado #' + row.id }}</span>
              <span class="pl-num pl-muted">{{ formatDate(row.inserted_date) }} · {{ row.approved_date ? 'Aprovado' : 'Em análise' }}</span>
            </li>
          </ul>
        </details>
      </div>
      <Link v-for="link in record.links" :key="link.link_id" :href="link.url" class="pl-row flex-wrap items-center gap-2 text-sm hover:bg-[var(--pl-layer)]">
        <div class="grid min-w-0 flex-1 gap-1 wrap-anywhere">
          <span class="font-medium">{{ link.label }} · {{ link.reference }} · {{ link.name }}</span>
          <span class="pl-muted">{{ link.reason }}</span>
        </div>
        <StatusChip :tone="link.resolution ? 'neutral' : 'wait'">{{ link.resolution || 'Por responder' }}</StatusChip>
        <ArrowUpRight aria-hidden="true" class="size-4" />
      </Link>
    </section>
  </div>
</template>
