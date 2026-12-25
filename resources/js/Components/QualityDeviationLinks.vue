<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { TriangleAlert } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { stages, stageOf } from '@/Support/nonConformity.mjs'

const props = defineProps({
  records: { type: Array, default: () => [] },
  origin: { type: String, required: true },
  sourceId: { type: Number, required: true },
  canReport: Boolean,
  canReference: Boolean,
})
defineEmits(['reference'])
const point = computed(() => props.origin === 'control_point')
const existing = computed(() => props.records.some(item => item.status !== 'closed' && (point.value || !item.from_point)))
</script>

<template>
  <section v-if="records.length || canReport" aria-label="Não conformidades associadas" class="grid min-w-0 justify-items-start gap-2 border-y border-[var(--pl-line)] py-3 text-sm">
    <h3 v-if="records.length" class="font-semibold">Não conformidades associadas</h3>
    <ul v-if="records.length" class="grid w-full min-w-0 divide-y divide-[var(--pl-line)]">
      <li v-for="item in records" :key="item.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2">
        <Link :href="item.url" class="ds-link font-medium wrap-anywhere">{{ item.number }}</Link>
        <span v-if="item.from_point && !point" class="text-xs text-[var(--pl-muted)]">Carta de controlo</span>
        <StatusChip :tone="item.verified ? 'ok' : 'wait'">{{ item.verified ? 'Eficácia confirmada' : stages[stageOf(item)]?.lane }}</StatusChip>
        <span v-if="item.archived" class="text-xs text-[var(--pl-muted)]">Arquivada</span>
        <span v-else-if="item.status === 'closed'" class="text-xs text-[var(--pl-muted)]">Encerrada</span>
        <button v-if="item.verified && canReference" type="button" class="ds-link" @click="$emit('reference', item.number)">Usar na revisão</button>
      </li>
    </ul>
    <p v-if="point && records.some(item => !item.verified)" class="text-[var(--pl-muted)]">O sinal aguarda a verificação de eficácia no dossier. Uma nota na carta mantém o sinal em aberto.</p>
    <Link v-if="canReport && !existing" :href="route('vap_non_conformities.create', { [origin]: sourceId })" class="ds-button ds-button-secondary">
      <TriangleAlert aria-hidden="true" />{{ records.length ? 'Registar novo desvio' : 'Abrir não conformidade' }}
    </Link>
  </section>
</template>
