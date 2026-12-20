<script setup>
import { computed } from 'vue'
import { formatMeasure } from '@/Support/calibrationJobs.mjs'
import { roundStep } from '@/Support/charts'

/**
 * Error at each point with its expanded uncertainty, against the tolerance. The bars say what
 * a table cannot show at a glance: whether the whole interval fits inside the limits.
 * The same figures are in the table beside it, so the drawing is hidden from screen readers.
 */
const props = defineProps({
  points: { type: Array, default: () => [] },
  selected: { type: Number, default: null },
  unit: { type: String, default: '' },
})
defineEmits(['select'])

const width = 720
const height = 240
const box = { left: 76, right: 12, top: 14, bottom: 34 }
const drawn = computed(() => props.points.map((point, index) => ({ ...point, index })).filter(point => point.error !== null && point.uncertainty !== null))
const reach = computed(() => Math.max(...drawn.value.map(point => Math.max(Math.abs(point.reported_error) + point.uncertainty, point.tolerance ?? 0)), 0) || 1)
// Two or three round steps to each side, with room above the longest bar.
const tickStep = computed(() => roundStep(reach.value / 2))
const sides = computed(() => Math.ceil((reach.value * 1.02) / tickStep.value))
const extent = computed(() => sides.value * tickStep.value)
const y = value => box.top + (height - box.top - box.bottom) * (0.5 - value / extent.value / 2)
const step = computed(() => (width - box.left - box.right) / Math.max(1, drawn.value.length))
const x = index => box.left + step.value * (index + 0.5)
const ticks = computed(() => Array.from({ length: sides.value * 2 + 1 }, (_, index) => Number(((sides.value - index) * tickStep.value).toPrecision(12))))
const decimals = computed(() => Math.max(0, ...ticks.value.map(tick => String(tick).includes('e-') ? Number(String(tick).split('e-')[1]) + 1 : (String(tick).split('.')[1]?.length ?? 0))))
const bad = point => ['fail', 'conditional_fail'].includes(point.conformity)
</script>

<template>
  <div class="cal-chart">
    <p v-if="!drawn.length" class="p-6 text-sm text-[var(--pl-muted)]">O gráfico aparece com as primeiras leituras.</p>
    <svg v-else :viewBox="`0 0 ${width} ${height}`" role="presentation" aria-hidden="true">
      <g v-for="tick in ticks" :key="tick">
        <line :x1="box.left" :x2="width - box.right" :y1="y(tick)" :y2="y(tick)" :class="tick === 0 ? 'zero' : 'grid'" />
        <text :x="box.left - 8" :y="y(tick) + 4" text-anchor="end">{{ formatMeasure(tick, decimals) }}</text>
      </g>
      <g v-for="(point, index) in drawn" :key="point.index" :data-bad="bad(point) || undefined" :data-selected="point.index === selected || undefined" @click="$emit('select', point.index)">
        <rect :x="x(index) - step / 2" :y="box.top" :width="step" :height="height - box.top - box.bottom" class="hit" />
        <template v-if="point.tolerance !== null">
          <line v-for="side in [1, -1]" :key="side" :x1="x(index) - step / 2" :x2="x(index) + step / 2" :y1="y(side * point.tolerance)" :y2="y(side * point.tolerance)" class="limit" />
        </template>
        <path :d="`M${x(index)} ${y(point.reported_error - point.uncertainty)}V${y(point.reported_error + point.uncertainty)}M${x(index) - 5} ${y(point.reported_error - point.uncertainty)}h10M${x(index) - 5} ${y(point.reported_error + point.uncertainty)}h10`" class="bar" />
        <rect :x="x(index) - 4" :y="y(point.reported_error) - 4" width="8" height="8" class="mark" />
        <text :x="x(index)" :y="height - 14" text-anchor="middle">{{ formatMeasure(point.nominal) }}{{ point.direction === 'down' ? ' ↓' : '' }}</text>
      </g>
    </svg>
  </div>
</template>

<style scoped>
.cal-chart { overflow-x: auto; }
svg { display: block; width: 100%; min-width: 520px; max-height: 300px; padding: 12px 16px; }
text { fill: var(--pl-muted); font: 500 11px var(--pl-mono); }
.grid { stroke: var(--pl-line); }
.zero { stroke: var(--pl-fg); }
.limit { stroke: var(--pl-bad); stroke-dasharray: 5 4; }
.bar { fill: none; stroke: var(--pl-accent-text); stroke-width: 1.5; }
.mark { fill: var(--pl-accent-text); }
.hit { fill: transparent; cursor: pointer; }
g:hover > .hit, [data-selected] > .hit { fill: var(--pl-layer); }
[data-bad] .bar { stroke: var(--pl-bad); }
[data-bad] .mark { fill: var(--pl-bad); }
</style>
