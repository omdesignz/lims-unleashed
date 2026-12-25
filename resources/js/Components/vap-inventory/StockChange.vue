<template>
  <dl class="grid grid-cols-2 gap-px border border-[var(--pl-line)] bg-[var(--pl-line)]" role="status">
    <div class="bg-[var(--pl-bg)] px-4 py-3">
      <dt class="text-xs text-[var(--pl-muted)]">{{ label }} agora</dt>
      <dd class="pl-num mt-1">{{ withUnit(before, unit) }}</dd>
    </div>
    <div class="bg-[var(--pl-bg)] px-4 py-3">
      <dt class="text-xs text-[var(--pl-muted)]">Depois</dt>
      <dd class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1">
        <span class="pl-num font-semibold" :class="{ 'text-[var(--pl-bad)]': after < 0 }">{{ after === null ? '—' : withUnit(after, unit) }}</span>
        <StatusChip v-if="after !== null && state !== 'in_stock'" :tone="stockStatuses[state].tone">{{ after < 0 ? 'Não chega' : stockStatuses[state].label }}</StatusChip>
      </dd>
    </div>
  </dl>
</template>

<script setup>
import { computed } from 'vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { stockStatus, stockStatuses, withUnit } from '@/Support/inventory.mjs'

/** The balance of one warehouse before and after what is being recorded. */
const props = defineProps({
  position: { type: Object, required: true },
  after: { type: Number, default: null },
  unit: { type: String, default: '' },
  label: { type: String, default: 'Saldo' },
})

const before = computed(() => Number(props.position.qty_available ?? 0))
const state = computed(() => stockStatus({ ...props.position, qty_available: props.after, usable_quantity: props.after }))
</script>
