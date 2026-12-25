<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { risks, usage } from '@/Support/supplierAssessments.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  supplier: Object, scope: { type: String, default: 'supply' }, decision: Object,
  order: Number, task: Number, editing: Boolean,
})
const card = computed(() => props.supplier?.qualification)
const state = computed(() => usage(card.value, props.scope))
const origin = computed(() => props.order ? { supplier_order: props.order } : props.task ? { supplier_task: props.task } : null)
</script>

<template>
  <div v-if="state" class="pl-banner flex-wrap text-sm" :class="{ 'pl-banner-bad': state.blocked, 'pl-banner-warn': state.tone === 'wait' }">
    <div class="grid min-w-0 gap-1">
      <strong>{{ state.scope }} · {{ state.label }}</strong>
      <span v-if="card.current" class="text-xs">
        {{ card.current.reference }} · {{ card.current.total_score }}/100 · Risco {{ risks[card.current.risk_level]?.label.toLowerCase() }}
        <template v-if="card.current.next_review_at"> · Revisão {{ formatDate(card.current.next_review_at) }}</template>
      </span>
      <span v-if="state.message">{{ state.message }}</span>
      <span v-if="card.conditions && !state.blocked" class="whitespace-pre-line">{{ card.conditions }}</span>
      <span v-if="card.action_due">Medidas até {{ formatDate(card.action_due) }}</span>
      <div v-if="decision" class="mt-1 border-t border-current/20 pt-2 text-xs">
        <p>Na contratação · {{ decision.name }} · {{ formatDate(decision.checked_at) }}</p>
        <Link v-if="card.url && decision.assessment" :href="route('supplier-assessments.show', { supplier: supplier.id, assessment: decision.assessment.id })" class="ds-link">{{ decision.assessment.reference }}</Link>
        <span v-else>{{ decision.assessment?.reference || 'Sem avaliação formal' }}</span>
        <span v-if="decision.conditions && (state.blocked || card.conditions !== decision.conditions)"> · {{ decision.conditions }}</span>
      </div>
      <div v-if="card.url" class="mt-1 flex flex-wrap gap-3">
        <a v-if="editing" class="ds-link" :href="card.url" target="_blank" rel="noopener">Consultar fornecedor ↗</a>
        <Link v-else :href="card.url" class="ds-link">Ficha do fornecedor</Link>
        <Link v-if="origin && card.create_case && (!task || card.equipment)" :href="route('vap_non_conformities.create', origin)" class="ds-link">Abrir não conformidade</Link>
      </div>
    </div>
  </div>
</template>
