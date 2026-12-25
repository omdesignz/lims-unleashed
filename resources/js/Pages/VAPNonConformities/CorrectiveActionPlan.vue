<script setup>
import LinkedComplaints from '@/Components/LinkedComplaints.vue'
import LinkedObjectives from '@/Components/LinkedObjectives.vue'
import LinkedRisks from '@/Components/LinkedRisks.vue'
import { computed, nextTick, watch } from 'vue'
import ReviewDecisions from '@/Components/ReviewDecisions.vue'
import { Plus } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { actionStages, isOpen } from '@/Support/nonConformity.mjs'
import { formatDate, laboratoryDate, laboratoryInstant } from '@/Utils/presentation.mjs'

const props = defineProps({
  linkedComplaints: { type: Array, default: () => [] },
  linkedObjectives: { type: Array, default: () => [] },
  linkedRisks: { type: Array, default: () => [] },
  record: { type: Object, required: true },
  plan: { type: Object, required: true },
  selected: Number,
  decisions: { type: Array, default: () => [] },
  canEdit: Boolean,
})
defineEmits(['work'])
const active = computed(() => !props.record.deleted_at && isOpen(props.record))
const editable = computed(() => active.value && props.canEdit)
const actions = computed(() => [...props.record.actions].sort((a, b) => Number(!!a.deleted_at) - Number(!!b.deleted_at)))
function late(action) {
  if (action.deleted_at || props.record.deleted_at || props.record.verified_at) return false
  if (action.implemented_at) return !action.checked_at && action.verification_due_on && action.verification_due_on < laboratoryDate(new Date())
  return action.due_at && laboratoryInstant(action.due_at) < new Date()
}
watch(() => props.selected, async id => {
  if (!id) return
  await nextTick()
  const item = document.getElementById('nc-action-' + id)
  item?.focus({ preventScroll: true })
  item?.scrollIntoView({ block: 'center' })
}, { immediate: true })
</script>

<template>
  <section class="pl-panel" aria-labelledby="nc-actions">
    <div class="pl-panel-head flex-wrap">
      <h2 id="nc-actions" class="font-semibold">Plano de acções</h2>
      <span v-if="plan.total && plan.tracked" class="pl-num text-sm text-[var(--pl-muted)]">{{ plan.implemented }}/{{ plan.total }} com execução comprovada</span>
      <button v-if="editable" type="button" class="ds-button ds-button-secondary" @click="$emit('work', 'plan')"><Plus aria-hidden="true" /> Nova acção</button>
    </div>
    <p v-if="plan.failed" class="pl-banner pl-banner-bad text-sm" role="alert">Há acções ineficazes. Reveja a causa, corrija o plano e registe uma nova execução antes de resolver.</p>
    <p v-else-if="!plan.tracked && editable" class="p-4 text-sm text-[var(--pl-muted)]">Registo anterior ao acompanhamento por acção. Guardar a investigação ou uma acção activa o plano completo.</p>
    <ol v-if="actions.length" class="divide-y divide-[var(--pl-line)]">
      <li v-for="action in actions" :id="'nc-action-' + action.id" :key="action.id" tabindex="-1"
        class="scroll-mt-24 space-y-3 p-4 text-sm wrap-anywhere" :class="{ 'bg-[var(--pl-layer)] ring-2 ring-[var(--pl-accent-text)] ring-inset': selected === action.id }">
        <div class="flex flex-wrap items-center gap-2">
          <span class="pl-num text-[var(--pl-muted)]">#{{ action.id }}</span>
          <StatusChip :tone="actionStages[action.stage]?.tone">{{ actionStages[action.stage]?.label }}</StatusChip>
          <StatusChip v-if="late(action)" tone="bad">{{ action.implemented_at ? 'Verificação em atraso' : 'Execução em atraso' }}</StatusChip>
        </div>
        <h3 class="font-semibold whitespace-pre-line">{{ action.corrective_action || 'Acção por definir' }}</h3>
        <div v-if="action.correction" class="whitespace-pre-line"><span class="font-medium">Correcção · </span>{{ action.correction }}</div>
        <div class="grid gap-3 border-l-2 border-[var(--pl-line-strong)] pl-3">
          <div class="space-y-1">
            <p class="font-medium">{{ action.assigned_to?.name || 'Sem responsável' }} · {{ action.due_at ? 'Executar até ' + formatDate(action.due_at, true) : 'Sem prazo' }}</p>
            <p v-if="action.implementation_evidence" class="whitespace-pre-line">{{ action.implementation_evidence }}</p>
            <p v-if="action.implemented_at" class="text-xs text-[var(--pl-muted)]">Execução · {{ action.implemented_by?.name || 'Registada' }} · {{ formatDate(action.implemented_at, true) }}</p>
          </div>
          <div v-if="action.effectiveness_criterion || action.checked_at" class="space-y-1">
            <p class="font-medium">Critério de eficácia <span v-if="action.verification_due_on">· Verificar até {{ formatDate(action.verification_due_on) }}</span></p>
            <p class="whitespace-pre-line">{{ action.effectiveness_criterion }}</p>
            <p v-if="action.evidence" class="whitespace-pre-line" :class="{ 'text-[var(--pl-bad)]': action.stage === 'ineffective' }">{{ action.evidence }}</p>
            <p v-if="action.checked_at" class="text-xs text-[var(--pl-muted)]">Avaliação · {{ action.checked_by?.name || 'Registada' }} · {{ formatDate(action.checked_at, true) }}</p>
          </div>
        </div>
        <div v-if="active && !action.deleted_at && (editable || (action.can_implement && action.stage === 'planned'))" class="flex flex-wrap gap-2">
          <button v-if="action.can_implement && action.stage === 'planned'" type="button" class="ds-button ds-button-secondary" @click="$emit('work','implement', action)">Registar execução</button>
          <button v-if="editable" type="button" class="ds-button" :class="['draft','ineffective'].includes(action.stage) ? 'ds-button-secondary' : 'ds-button-ghost'" @click="$emit('work','plan', action)">
            {{ action.implemented_at ? 'Rever intervenção' : action.stage === 'draft' ? 'Completar plano' : 'Editar acção' }}
          </button>
          <button v-if="editable && !linkedComplaints.some(row => row.action_id === action.id) && !linkedObjectives.some(row => row.action_id === action.id)" type="button" class="ds-button ds-button-ghost" @click="$emit('work','withdraw', action)">Retirar</button>
        </div>
        <LinkedComplaints :items="linkedComplaints.filter(row => row.action_id === action.id)" />
        <LinkedObjectives :items="linkedObjectives.filter(row => row.action_id === action.id)" />
        <LinkedRisks :items="linkedRisks.filter(row => row.source_id === action.id)" source-type="corrective_action" :source-id="action.deleted_at || record.deleted_at ? null : action.id" />
        <ReviewDecisions :decisions="decisions.filter(row => row.source_id === action.id)" source-type="corrective_action" :source-id="action.deleted_at || record.deleted_at ? null : action.id" />
      </li>
    </ol>
    <p v-if="!plan.total" class="p-4 text-sm text-[var(--pl-muted)]">Sem acções activas. O plano identifica quem executa, o prazo e como comprovar a eficácia.</p>
  </section>
</template>
