<script setup>
import { Link } from '@inertiajs/vue3'
import { ArrowRight } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { assessReading, followUpStates, place } from '@/Support/environment.mjs'
import { daysUntil, formatDate, formatQuantity } from '@/Utils/presentation.mjs'

defineProps({ work: { type: Object, required: true } })
defineEmits(['all'])
const delta = row => assessReading(row).breaches.map(item =>
  item.label + ' ' + (item.where === 'above' ? '+' : '−') + formatQuantity(item.distance) + ' ' + item.unit).join(' · ')
</script>

<template>
  <section v-if="work.total" class="pl-panel min-w-0" aria-labelledby="work-title">
    <div class="pl-panel-head flex-wrap gap-2">
      <h2 id="work-title" class="pl-d3">Desvios por tratar <span class="pl-muted tabular-nums">· {{ work.total }}</span></h2>
      <button type="button" class="ds-table-action" @click="$emit('all')">Ver no registo <ArrowRight aria-hidden="true" /></button>
    </div>
    <ul class="divide-y divide-[var(--pl-line)]">
      <li v-for="row in work.rows" :key="row.id">
        <Link :href="route('environmental-conditions.deviations.show', row.id)" class="grid min-w-0 grid-cols-[1fr_auto] items-center gap-x-4 gap-y-2 px-5 py-3 text-sm hover:bg-[var(--pl-layer)] lg:grid-cols-[1.4fr_1.2fr_1fr_9rem_auto]">
          <span class="grid min-w-0 gap-1 wrap-anywhere"><strong>{{ place(row) }}</strong><small class="pl-muted">AMB-{{ row.id }} · {{ formatDate(row.recorded_at, true) }}</small></span>
          <span class="col-span-2 row-start-2 text-[var(--pl-bad)] tabular-nums lg:col-auto lg:row-auto">{{ delta(row) || 'Fora dos limites' }}</span>
          <span class="col-span-2 grid gap-1 wrap-anywhere lg:col-auto">{{ row.owner || 'Sem responsável' }}
            <small v-if="row.due_on" :class="daysUntil(row.due_on) < 0 ? 'text-[var(--pl-bad)]' : 'pl-muted'">Até {{ formatDate(row.due_on) }}</small>
          </span>
          <StatusChip :tone="followUpStates[row.state].tone" class="col-start-2 row-start-1 justify-self-end lg:col-auto lg:row-auto">{{ followUpStates[row.state].label }}</StatusChip>
          <ArrowRight class="hidden size-4 pl-muted lg:block" aria-hidden="true" />
        </Link>
      </li>
    </ul>
  </section>
</template>
