<script setup>
import { computed } from 'vue'
import { formatMeasure } from '@/Support/calibrationJobs.mjs'

/** Where the uncertainty of one point comes from, largest share first. */
const props = defineProps({
  point: { type: Object, default: null },
  unit: { type: String, default: '' },
})

const components = computed(() => [...(props.point?.components ?? [])].sort((a, b) => (b.share ?? 0) - (a.share ?? 0)))
const figure = value => (value === null || value === undefined ? '—' : formatMeasure(Number(value.toPrecision(3))))
const share = value => `${formatMeasure((value ?? 0) * 100, 0)} %`
const degrees = computed(() => {
  const value = props.point?.degrees_of_freedom
  return value === null || value === undefined || value > 1000 ? '∞' : formatMeasure(Math.floor(value))
})
</script>

<template>
  <div v-if="point && point.expanded !== null">
    <ol class="cal-budget">
      <li v-for="component in components" :key="component.key">
        <span>{{ component.label }}</span>
        <span class="pl-num">{{ figure(component.uncertainty) }}</span>
        <span class="cal-share" aria-hidden="true"><i :style="{ width: `${(component.share ?? 0) * 100}%` }" /></span>
        <span class="pl-num text-[var(--pl-muted)]">{{ component.uncertainty === null ? 'falta' : share(component.share) }}</span>
      </li>
    </ol>
    <dl class="pl-facts">
      <div class="pl-fact"><dt>Incerteza combinada</dt><dd class="pl-num">{{ figure(point.combined) }} {{ unit }}</dd></div>
      <div class="pl-fact"><dt>Graus de liberdade</dt><dd class="pl-num">{{ degrees }}</dd></div>
      <div class="pl-fact"><dt>Factor k (95 %)</dt><dd class="pl-num">{{ formatMeasure(point.coverage_factor, 2) }}</dd></div>
      <div class="pl-fact"><dt>Incerteza expandida</dt><dd class="pl-num font-semibold">{{ formatMeasure(point.uncertainty, point.decimals) }} {{ unit }}</dd></div>
    </dl>
    <p v-if="point.cmc_applied" class="border-t border-[var(--pl-line)] px-4 py-3 text-sm text-[var(--pl-muted)]">A calculada ficou abaixo da melhor capacidade de medição. É esta que se declara.</p>
  </div>
  <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Escolha um ponto com leituras para ver de onde vem a incerteza.</p>
</template>

<style scoped>
.cal-budget li { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 4px 12px; border-bottom: 1px solid var(--pl-line); padding: 10px 16px; font-size: var(--type-body); }
.cal-budget li > :nth-child(even) { text-align: right; }
.cal-share { align-self: center; height: 4px; background: var(--pl-layer); }
.cal-share i { display: block; height: 100%; background: var(--pl-accent-text); }
</style>
