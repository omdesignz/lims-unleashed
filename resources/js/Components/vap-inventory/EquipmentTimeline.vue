<script setup>
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import { formatDate } from '@/Utils/presentation.mjs'
import StatusChip from '@/Components/plano/StatusChip.vue'

const props = defineProps({
  record: { type: Object, required: true },
  itemId: { type: Number, required: true },
})
const mode = ref('all')
const limit = ref(10)
const filters = { all: 'Todos', check: 'Verificações', decision: 'Decisões', service: 'Intervenções', sources: 'Qualidade' }
const kinds = {
  check: ['verify'], decision: ['release', 'return', 'retire', 'reactivate', 'hold', 'withdraw'],
  service: ['receive', 'cancel', 'plan', 'start', 'stop', 'maintenance', 'calibration', 'assess', 'void', 'change'],
  sources: ['link', 'request', 'withdraw'],
}
const events = computed(() => props.record.events.filter(event => mode.value === 'all' || kinds[mode.value].includes(event.operation)))
const values = entry => [entry.name, entry.number, entry.certificate, entry.reference, entry.owner, entry.interval_days ? entry.interval_days + ' dias' : null].filter(Boolean).join(' · ')
const notes = entry => [entry.procedure,entry.reason,entry.result,entry.notes,entry.impact_assessment].filter(Boolean)
const decisions = { approved: 'Aprovada', rejected: 'Reprovada', pending: 'Pendente' }
</script>

<template>
  <section class="pl-panel min-w-0" aria-labelledby="instrument-history">
    <div class="pl-panel-head flex-wrap gap-2">
      <h2 id="instrument-history" class="pl-k">Histórico e evidências</h2>
      <div class="pl-segmented max-w-full flex-wrap" role="group" aria-label="Tipo de registo">
        <button v-for="(label, key) in filters" :key="key" type="button" :aria-pressed="mode === key" @click="mode = key">{{ label }}</button>
      </div>
    </div>
    <p v-if="!events.length" class="p-5 text-sm pl-muted">Sem registos para esta selecção.</p>
    <ol class="divide-y divide-[var(--pl-line)] text-sm">
      <li v-for="(event, index) in events.slice(0,limit)" :key="index" class="grid min-w-0 gap-2 p-5 wrap-anywhere">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <strong>{{ event.title }}</strong>
          <StatusChip v-if="event.operation === 'verify'" :tone="event.details.passed ? 'ok' : 'bad'">{{ event.details.passed ? 'Conforme' : 'Não conforme' }}</StatusChip>
          <StatusChip v-else-if="event.details.decision" :tone="event.details.decision === 'approved' ? 'ok' : event.details.decision === 'pending' ? 'wait' : 'bad'">{{ decisions[event.details.decision] }}</StatusChip>
          <span v-else class="pl-muted">{{ event.state_label }}</span>
        </div>
        <p class="pl-muted">{{ formatDate(event.at, true) }} · {{ event.by }}</p>
        <Link v-if="event.details.source" :href="event.details.source.url" class="ds-link justify-self-start">
          {{ event.details.source.label }} · {{ event.details.source.reference }}
        </Link>
        <p v-for="change in event.details.changes" :key="change.field">
          <strong>{{ change.label }}</strong> · {{ change.before ?? 'Sem valor' }} → {{ change.after ?? 'Sem valor' }}
        </p>
        <Link v-if="event.details.job_id" :href="route('calibration.jobs.show',event.details.job_id)" class="ds-link justify-self-start">Ordem {{ event.details.number }}</Link>
        <p v-else-if="values(event.details)" class="font-medium">{{ values(event.details) }}</p>
        <p v-if="event.details.verified_on || event.details.performed_on" class="pl-num">
          Execução em {{ formatDate(event.details.verified_on || event.details.performed_on) }}
          <template v-if="event.details.verification_due_on || event.details.valid_until"> · Válida até {{ formatDate(event.details.verification_due_on || event.details.valid_until) }}</template>
        </p>
        <p v-if="event.details.due_date || event.details.scheduled_on">Prevista para {{ formatDate(event.details.due_date || event.details.scheduled_on) }}</p>
        <p v-for="(note, i) in notes(event.details)" :key="i" class="whitespace-pre-line">{{ note }}</p>
        <div v-for="(check, i) in event.details.checks" :key="'check-' + i" class="grid gap-1 border-l-2 pl-3" :class="check.passed ? 'border-[var(--pl-line)]' : 'border-[var(--pl-bad)]'">
          <strong>{{ check.label }} · {{ check.passed ? 'Conforme' : 'Não conforme' }}</strong>
          <p v-if="check.kind === 'measurement'" class="pl-num">{{ check.measured }} {{ check.unit }} · Referência {{ check.target }} ± {{ check.tolerance }} {{ check.unit }} · Desvio {{ check.difference }}</p>
          <p v-else>{{ check.observation }}</p>
        </div>
        <p v-if="event.details.as_found_failed && event.details.decision !== 'rejected'" class="text-[var(--pl-bad)]">Fora da tolerância antes do ajuste.</p>
        <p v-if="event.details.impact" class="pl-muted">Avaliação {{ event.details.impact.from ? 'desde ' + formatDate(event.details.impact.from) : 'desde o primeiro registo' }} · Resultados {{ event.details.impact.count }} · Amostras {{ event.details.impact.sample_count }} · Lotes de CQ {{ event.details.impact.lot_count }}</p>
        <details v-if="event.details.reviewed?.length">
          <summary class="cursor-pointer font-medium">Resultados avaliados · {{ event.details.reviewed_count }}</summary>
          <ul class="mt-2 max-h-60 overflow-auto">
            <li v-for="row in event.details.reviewed" :key="row.id" class="border-t border-[var(--pl-line)] py-2">
              {{ row.code_label || 'Amostra #' + row.sample_id }} · {{ row.parameter_label }} · Resultado #{{ row.id }}
            </li>
          </ul>
        </details>
        <a v-for="file in event.files" :key="file.id" :href="route('vap-inventory.equipment.evidence', [itemId, file.id])" class="ds-link justify-self-start">{{ file.name }}</a>
      </li>
    </ol>
    <button v-if="events.length > limit" type="button" class="ds-table-action m-4" @click="limit += 10">Mostrar mais registos</button>
  </section>
</template>
