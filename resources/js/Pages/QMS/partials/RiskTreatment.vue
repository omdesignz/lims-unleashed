<script setup>
import { computed } from 'vue'
import { Check, Circle, CircleCheck, Pencil, Plus, RotateCcw, Trash2 } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  risk: { type: Object, required: true }, treatments: { type: Object, required: true },
  outcomes: { type: Object, required: true }, canManage: Boolean, canWork: Boolean,
})
defineEmits(['work'])
const disposition = computed(() => ['accept', 'decline'].includes(props.risk.treatment))
const phase = computed(() => !props.risk.plan_done_at && !disposition.value && !props.risk.closed_at)
const result = computed(() => props.risk.events.find(row => ['decide', 'verify', 'rework'].includes(row.operation) || (row.operation === 'rated' && row.outcome === 'ineffective')))
const evidence = computed(() => props.risk.events.find(row => row.operation === 'implement'))
const note = computed(() => props.risk.outcome && result.value?.outcome === props.risk.outcome ? result.value : props.risk.plan_done_at ? evidence.value : null)
const canNote = computed(() => props.canWork && (props.risk.can_implement || props.risk.measures.some(row => row.can_complete && !row.completed_at)))
const canReturn = computed(() => props.canManage && (props.risk.plan_done_at || (disposition.value && ['monitor', 'recheck'].includes(props.risk.stage))))
</script>

<template>
  <section id="risk-measures" tabindex="-1" class="pl-panel scroll-mt-24" aria-labelledby="plan-title">
    <header class="pl-panel-head">
      <h2 id="plan-title" class="pl-k">{{ disposition ? 'Decisão' : risk.kind === 'risk' ? 'Plano de tratamento' : 'Plano de aproveitamento' }}</h2>
      <StatusChip v-if="risk.plan_done_at" tone="ok">Executado a {{ formatDate(risk.plan_done_at) }}</StatusChip>
      <StatusChip v-else-if="risk.due_at" :tone="risk.issues.includes('plan_late') ? 'bad' : 'neutral'">Até {{ formatDate(risk.due_at) }}</StatusChip>
    </header>
    <div class="grid min-w-0 gap-4 p-5 text-sm wrap-anywhere">
      <div class="grid gap-1">
        <h3 v-if="risk.treatment" class="font-semibold">{{ treatments[risk.kind][risk.treatment] }}</h3>
        <p v-if="risk.plan" class="whitespace-pre-line">{{ risk.plan }}</p>
        <p v-else class="text-[var(--pl-muted)]">{{ risk.score ? 'Defina a estratégia, o responsável e os resultados esperados.' : 'Comece por avaliar o registo para definir a estratégia.' }}</p>
      </div>
      <div v-if="risk.criterion || risk.target" class="grid gap-1 border-l-2 border-[var(--pl-accent)] pl-3">
        <div class="flex flex-wrap items-baseline justify-between gap-1 font-semibold">
          <h3>Critério de eficácia</h3>
          <span v-if="risk.target" class="pl-num">{{ risk.kind === 'risk' ? 'Risco residual ≤ ' : 'Benefício ≥ ' }}{{ risk.target }} / 25</span>
        </div>
        <p v-if="risk.criterion" class="whitespace-pre-line">{{ risk.criterion }}</p>
      </div>
      <div v-if="risk.outdated || risk.outcome || note" class="grid min-w-0 gap-1 border-t border-[var(--pl-line)] pt-3">
        <div class="flex flex-wrap items-center gap-2">
          <StatusChip v-if="risk.outdated" tone="wait">Rever conclusão</StatusChip>
          <StatusChip v-else-if="risk.outcome" :tone="risk.outcome === 'ineffective' ? 'bad' : risk.verified_at ? 'ok' : 'done'">{{ outcomes[risk.outcome] }}</StatusChip>
          <strong v-if="note?.operation === 'implement'">Evidência de execução</strong>
          <span v-if="note" class="text-xs text-[var(--pl-muted)]">{{ note.by }} · {{ formatDate(note.at) }}</span>
        </div>
        <p v-if="note" class="whitespace-pre-line">{{ note.note }}</p>
        <p v-else-if="risk.outcome === 'ineffective'">A última avaliação ficou fora da meta. Reveja as medidas e os prazos.</p>
        <a v-for="file in note?.files" :key="file.url" :href="file.url" class="ds-link justify-self-start">{{ file.name }}</a>
      </div>
    </div>

    <div v-if="risk.measures.length || (canManage && phase && risk.score)" class="border-t border-[var(--pl-line)]">
      <div class="flex flex-wrap items-center justify-between gap-2 px-5 py-3 text-sm">
        <h3 class="font-semibold">Medidas <span v-if="risk.measure_count" class="pl-num ml-1 text-[var(--pl-muted)]">{{ risk.measure_count - risk.pending_count }} / {{ risk.measure_count }}</span></h3>
        <button v-if="canManage && phase" type="button" class="ds-link inline-flex items-center gap-1 py-1" @click="$emit('work', 'add')"><Plus aria-hidden="true" class="size-4" /> Adicionar medida</button>
      </div>
      <p v-if="!risk.measures.length" class="px-5 pb-4 text-sm text-[var(--pl-muted)]">Pode repartir o plano por várias pessoas, cada uma com o seu prazo.</p>
      <ul v-else class="px-5 text-sm">
        <li v-for="(row, index) in risk.measures" :key="row.id" class="flex flex-wrap items-start gap-x-3 gap-y-2 border-t border-[var(--pl-line)] py-4">
          <component :is="row.completed_at ? CircleCheck : Circle" aria-hidden="true" class="mt-0.5 size-4" :class="row.completed_at ? 'text-[var(--pl-ok)]' : 'text-[var(--pl-muted)]'" />
          <div class="grid min-w-0 flex-[1_1_13rem] gap-1 wrap-anywhere">
            <p class="whitespace-pre-line">{{ row.description }}</p>
            <p v-if="row.completed_at" class="text-xs text-[var(--pl-muted)]">Concluída por {{ row.completed_by || 'Pessoa removida' }} · {{ formatDate(row.completed_at) }}</p>
            <p v-else class="text-xs" :class="row.late || row.needs_owner ? 'font-semibold text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">
              {{ row.needs_owner ? 'Reatribuir medida' : row.owner }} · {{ row.late ? 'Em atraso desde' : 'Até' }} {{ formatDate(row.due_on) }}
            </p>
          </div>
          <div v-if="canWork && phase" class="ml-auto flex flex-wrap items-center gap-1">
            <button v-if="canManage && row.completed_at" type="button" class="ds-link inline-flex items-center gap-1 py-1 text-xs" @click="$emit('work', 'undo', row)"><RotateCcw class="size-3.5" aria-hidden="true" /> Reabrir medida</button>
            <template v-else-if="!row.completed_at">
              <button v-if="row.can_complete" type="button" class="ds-button ds-button-secondary" @click="$emit('work', 'complete', row)"><Check class="size-4" aria-hidden="true" /> Concluir</button>
              <template v-if="canManage">
                <button type="button" class="ds-button ds-button-ghost" :aria-label="'Editar medida ' + (index + 1)" title="Editar medida" @click="$emit('work', 'edit', row)"><Pencil class="size-4" aria-hidden="true" /></button>
                <button type="button" class="ds-button ds-button-ghost" :aria-label="'Retirar medida ' + (index + 1)" title="Retirar medida" @click="$emit('work', 'remove', row)"><Trash2 class="size-4" aria-hidden="true" /></button>
              </template>
            </template>
          </div>
        </li>
      </ul>
    </div>
    <footer v-if="canNote || canReturn" class="flex flex-wrap gap-x-5 gap-y-2 border-t border-[var(--pl-line)] px-5 py-3 text-sm">
      <button v-if="canNote" type="button" class="ds-link py-1" @click="$emit('work', 'note')">Registar evolução</button>
      <button v-if="canWork && risk.can_verify && ['verify','recheck','monitor'].includes(risk.stage) && !disposition" type="button" class="ds-link py-1" @click="$emit('work', 'rework')">Registar falta de eficácia</button>
      <button v-if="canWork && risk.can_verify && risk.stage === 'monitor' && !risk.blocked && !risk.late && !risk.has_vacancy" type="button" class="ds-link py-1" @click="$emit('work', 'close')">Encerrar acompanhamento</button>
      <button v-if="canReturn" type="button" class="ds-link py-1" @click="$emit('work', 'revise')">{{ disposition ? 'Rever decisão' : 'Rever plano' }}</button>
    </footer>
  </section>
</template>
