<script setup>
import { computed } from 'vue'
import { evaluateStudy } from '@/Support/methodValidation.mjs'
import { toNumber } from '@/Support/calibration.mjs'

/** The readings as points: along the line they should follow, or around their mean, series by series. */
const props = defineProps({ study: { type: Object, required: true } })
const result = computed(() => evaluateStudy(props.study))
const rows = computed(() => (props.study.readings ?? []).filter(row => row.length))
const linear = computed(() => props.study.characteristic === 'linearity')
const grouped = computed(() => props.study.characteristic === 'intermediate_precision')
const reference = computed(() => (props.study.characteristic === 'trueness' ? toNumber(props.study.reference_value) : null))
const points = computed(() => (linear.value ? rows.value.filter(row => row.length >= 2).map(([x, y]) => [x, y])
  : grouped.value ? rows.value.flatMap((row, index) => row.map(value => [index + 1, value])) : rows.value.flat().map((value, index) => [index + 1, value])))
const line = computed(() => {
  const { slope, intercept, mean } = result.value.figures
  if (linear.value) return slope === undefined ? null : x => intercept + slope * x
  return mean === undefined ? null : () => mean
})
const box = computed(() => {
  const xs = points.value.map(([x]) => x)
  const ys = [...points.value.map(([, y]) => y), ...(line.value ? [line.value(Math.min(...xs)), line.value(Math.max(...xs))] : []), ...(reference.value === null ? [] : [reference.value])]
  const range = (values, pad) => { const [low, high] = [Math.min(...values), Math.max(...values)]; const gap = (high - low || Math.abs(high) || 1) * pad; return [low - gap, high + gap] }
  return { x: range(xs, 0.06), y: range(ys, 0.14) }
})
const left = x => ((x - box.value.x[0]) / (box.value.x[1] - box.value.x[0])) * 100
const top = y => ((box.value.y[1] - y) / (box.value.y[1] - box.value.y[0])) * 100
const ends = computed(() => (line.value ? box.value.x.map(x => [left(x), top(line.value(x))]) : null))
const means = computed(() => (grouped.value ? rows.value.map((row, index) => [left(index + 1), top(row.reduce((sum, value) => sum + value, 0) / row.length)]) : []))
</script>

<template>
  <div v-if="points.length" class="pt" role="img" :aria-label="`${points.length} leituras`">
    <svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
      <line v-if="reference !== null" class="pt-ref" x1="0" x2="100" :y1="top(reference)" :y2="top(reference)" />
      <line v-if="ends" :x1="ends[0][0]" :y1="ends[0][1]" :x2="ends[1][0]" :y2="ends[1][1]" />
    </svg>
    <i v-for="([x, y], index) in points" :key="index" :style="{ left: `${left(x)}%`, top: `${top(y)}%` }" />
    <b v-for="([x, y], index) in means" :key="`mean-${index}`" :style="{ left: `${x}%`, top: `${y}%` }" />
    <span v-if="reference !== null" class="pt-label" :style="{ top: `${top(reference)}%` }">Referência</span>
  </div>
</template>

<style scoped>
.pt { position: relative; height: 130px; border-bottom: 1px solid var(--pl-line-strong); border-left: 1px solid var(--pl-line-strong); }
.pt svg { position: absolute; inset: 0; width: 100%; height: 100%; }
.pt line { stroke: var(--pl-fg); stroke-width: 1; vector-effect: non-scaling-stroke; }
.pt .pt-ref { stroke: var(--pl-accent-text); stroke-dasharray: 5 4; }
.pt i { position: absolute; width: 8px; height: 8px; translate: -50% -50%; border: 1px solid var(--pl-bg); background: var(--pl-accent); }
.pt b { position: absolute; width: 20px; height: 2px; translate: -50% -50%; background: var(--pl-fg); }
.pt-label { position: absolute; right: 0; translate: 0 -110%; color: var(--pl-accent-text); font-size: var(--type-caption); }
</style>
