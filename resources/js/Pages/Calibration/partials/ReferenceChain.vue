<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { chainRows } from '@/Support/calibrationTrace.mjs'
import { formatMeasure } from '@/Support/calibrationJobs.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  nodes: { type: Array, required: true },
  here: { type: Number, default: null },
  blocked: { type: Array, default: () => [] },
  compact: Boolean,
})
const rows = computed(() => chainRows(props.nodes))
const source = node => route('calibration.standards.show', { standard: node.standard_id, certificate: node.id })
const origins = { external: 'Referência externa', comparison: 'Comparação', internal: 'Calibração interna' }
</script>

<template>
  <ol class="trace-chain text-sm" :class="{ 'trace-compact': compact }" aria-label="Cadeia de rastreabilidade">
    <li v-for="node in rows" :key="node.id" class="relative min-w-0 wrap-anywhere">
      <span class="trace-node pl-num" aria-hidden="true">{{ node.index }}</span>
      <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
        <strong v-if="node.id === here" class="font-semibold">{{ node.code }} · {{ node.number }}</strong>
        <Link v-else :href="source(node)" class="ds-link font-semibold">{{ node.code }} · {{ node.number }}</Link>
        <span class="text-xs pl-muted">{{ origins[node.origin] ?? 'Registo anterior' }}</span>
      </div>
      <p v-if="blocked.includes(node.id) && node.id !== here" class="mt-1 text-xs font-medium text-[var(--pl-bad)]">Referência suspensa ou retirada</p>
      <p v-if="node.usedBy.length" class="mt-1 text-xs pl-muted">Referência de {{ node.usedBy.join(', ') }}</p>
      <p v-if="node.id !== here" class="mt-1">{{ node.name }}</p>
      <p class="mt-1 pl-muted">{{ node.issuer }}<span v-if="node.accreditation"> · {{ node.accreditation }}</span></p>
      <p class="pl-num mt-1 text-xs pl-muted">{{ formatDate(node.calibrated_at) }} a {{ formatDate(node.due_at) }} · k = {{ formatMeasure(node.coverage_factor) }}<span v-if="node.range"> · {{ [...new Set(node.range)].map(n => formatMeasure(n)).join(' a ') }} {{ node.unit }}</span></p>
      <p v-if="!compact && node.method" class="mt-2 text-sm"><span class="pl-muted">Método · </span>{{ node.method }}</p>
      <p v-if="node.reference" class="trace-end mt-2"><span class="font-medium">Referência declarada</span><br />{{ node.reference }}</p>
      <p v-else-if="!node.parents.length" class="mt-2 text-xs pl-muted">A origem anterior a este certificado não está documentada no registo.</p>
    </li>
  </ol>
</template>

<style scoped>
.trace-chain { --indent: 40px; }
.trace-chain li { padding: 0 0 24px var(--indent); }
.trace-chain li:last-child { padding-bottom: 0; }
.trace-chain li:not(:last-child)::before { position: absolute; content: ''; left: 12px; top: 24px; bottom: 0; width: 1px; background: var(--pl-line); }
.trace-node { position: absolute; top: 0; left: 0; display: grid; width: 25px; height: 25px; place-content: center; border: 1px solid var(--pl-line); border-radius: 50%; color: var(--pl-muted); font-size: 12px; }
.trace-chain li:first-child .trace-node { color: var(--pl-accent-text); border-color: currentColor; }
.trace-end { background: var(--pl-layer); border-left: 2px solid var(--pl-accent-text); padding: 10px 12px; }
.trace-compact { --indent: 34px; }
</style>
