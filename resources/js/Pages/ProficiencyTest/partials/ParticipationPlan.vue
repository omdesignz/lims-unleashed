<script setup>
import { computed, ref, watch } from 'vue'
import { Link } from '@inertiajs/vue3'
import { CalendarPlus, Pause, Pencil, Play, Plus } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { formatDate } from '@/Utils/presentation.mjs'
import { everyMonths, planGaps, planTones, roundLabels, showScore } from '@/Utils/proficiencyRound.mjs'
import PlanForm from './PlanForm.vue'

/** What the laboratory decided to take to external rounds, and where that decision is not being met. */
const props = defineProps({
  entries: { type: Array, required: true },
  suggestions: { type: Array, default: () => [] },
  team: { type: Array, default: () => [] },
  contextLabId: { type: Number, required: true },
  canPlan: Boolean,
  canSchedule: Boolean,
})
const emit = defineEmits(['schedule'])
const chosen = ref([])
const open = ref(null)
watch(() => props.entries, entries => { chosen.value = chosen.value.filter(id => entries.some(entry => entry.id === id && entry.active)) })
const gaps = computed(() => planGaps(props.entries))
const start = (entry = {}, operation = 'configure') => { open.value = { entry, operation } }
const scope = entry => [entry.matrix, entry.method].filter(Boolean).join(' · ')
const due = entry => {
  if (!entry.active) return ''
  if (entry.state === 'alternative') return entry.alternative
  if (entry.state === 'missing') return 'Ainda sem nenhuma ronda'
  if (entry.late) return `A ronda programada passa do prazo, ${formatDate(entry.due_on)}`
  return entry.due_on ? `${entry.state === 'overdue' ? 'Devia ter participado até' : 'Próxima até'} ${formatDate(entry.due_on)}` : ''
}
</script>

<template>
  <div class="grid gap-8">
    <section class="pl-panel" aria-labelledby="plan-title">
      <header class="pl-panel-head flex-wrap gap-3">
        <h2 id="plan-title" class="pl-k">Plano de participação</h2>
        <div class="flex flex-wrap gap-2">
          <button v-if="canSchedule && gaps.length && !chosen.length" type="button" class="ds-button ds-button-secondary" @click="chosen = gaps.map(entry => entry.id)">Escolher os que faltam</button>
          <button v-if="canSchedule && chosen.length" type="button" class="ds-button ds-button-primary" @click="emit('schedule', chosen)"><CalendarPlus aria-hidden="true" /> Programar ronda com {{ chosen.length }}</button>
          <button v-if="canPlan" type="button" class="ds-button ds-button-secondary" @click="start()"><Plus aria-hidden="true" /> Acrescentar parâmetro</button>
        </div>
      </header>
      <p v-if="!entries.length" class="p-5 text-sm text-[var(--pl-muted)]">Diga que parâmetros o laboratório leva a rondas externas e de quanto em quanto tempo. A partir daí vê-se aqui o que falta programar.</p>
      <DataTable v-else>
        <thead>
          <tr>
            <th scope="col">Parâmetro</th><th scope="col">Situação</th><th scope="col">Última ronda</th><th scope="col">Próxima ronda</th><th scope="col">Quem acompanha</th>
            <th scope="col"><span class="sr-only">Acções</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="entry in entries" :key="entry.id">
            <td class="!whitespace-normal">
              <label class="flex items-start gap-3" :class="{ 'cursor-pointer': canSchedule && entry.active }">
                <CheckboxInput v-if="canSchedule && entry.active" v-model="chosen" :value="entry.id" class="mt-1 shrink-0" />
                <span class="min-w-0"><span class="font-medium">{{ entry.parameter }}</span><span class="block text-xs text-[var(--pl-muted)]">{{ scope(entry) }}</span></span>
              </label>
            </td>
            <td class="!whitespace-normal"><StatusChip :tone="planTones[entry.state]">{{ entry.state_label }}</StatusChip><span class="mt-1 block max-w-[34ch] text-xs" :class="entry.late || entry.state === 'overdue' ? 'text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">{{ due(entry) }}</span></td>
            <td>
              <template v-if="entry.last"><Link :href="entry.last.url" class="ds-link">{{ entry.last.reference }}</Link><span class="block text-xs text-[var(--pl-muted)]">{{ [entry.last.score === null ? roundLabels[entry.last.outcome ?? 'pending'] : showScore(entry.last.score), formatDate(entry.last.date)].join(' · ') }}</span></template>
              <template v-else>—</template>
            </td>
            <td><template v-if="entry.next"><Link :href="entry.next.url" class="ds-link">{{ entry.next.reference }}</Link><span class="pl-num block text-xs text-[var(--pl-muted)]">{{ formatDate(entry.next.date) }}</span></template><template v-else>—</template></td>
            <td class="!whitespace-normal">{{ entry.owner || '—' }}<span class="block text-xs text-[var(--pl-muted)]" :title="entry.rationale">{{ everyMonths(entry.interval_months) }}</span></td>
            <td class="text-right">
              <div v-if="canPlan" class="flex justify-end gap-1">
                <button v-if="entry.active" type="button" class="ds-icon-button" :aria-label="`Editar ${entry.label}`" @click="start(entry)"><Pencil aria-hidden="true" /></button>
                <button v-if="entry.active" type="button" class="ds-icon-button" :aria-label="`Suspender ${entry.label}`" @click="start(entry, 'pause')"><Pause aria-hidden="true" /></button>
                <button v-else type="button" class="ds-icon-button" :aria-label="`Retomar ${entry.label}`" @click="start(entry, 'resume')"><Play aria-hidden="true" /></button>
              </div>
            </td>
          </tr>
        </tbody>
      </DataTable>
    </section>

    <section v-if="suggestions.length" aria-labelledby="outside-title" class="grid gap-3">
      <div>
        <h2 id="outside-title" class="font-semibold">Fora do plano</h2>
        <p class="text-sm text-[var(--pl-muted)]">Parâmetros que já foram a uma ronda ou têm carta de controlo, e que o plano não prevê.</p>
      </div>
      <ul class="flex flex-wrap gap-2">
        <li v-for="item in suggestions" :key="item.name">
          <button v-if="canPlan" type="button" class="ds-chip" @click="start({ parameter: item.name, unit: item.unit })"><Plus aria-hidden="true" class="size-3.5" /> {{ item.name }}</button>
          <span v-else class="ds-chip">{{ item.name }}</span>
        </li>
      </ul>
    </section>
    <PlanForm v-if="open" :entry="open.entry" :operation="open.operation" :team="team" :context-lab-id="contextLabId" @closed="open = null" />
  </div>
</template>
