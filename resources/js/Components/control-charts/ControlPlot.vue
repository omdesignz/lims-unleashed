<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { distance, figure, pointsBehind, states } from '@/Support/controlCharts.mjs'

/**
 * A control chart: the zone the method should stay in, its warning and action limits,
 * and the points in order. The value being typed is drawn before it is recorded.
 * Small on the wall, where the figures are written beside it; large on the chart's page.
 */
const props = defineProps({
  points: { type: Array, default: () => [] },
  limits: { type: Object, default: null },
  isRange: Boolean,
  unit: { type: String, default: '' },
  label: { type: String, required: true },
  compact: Boolean,
  decimals: { type: Number, default: null },
  /** { value, state } of the entry being typed. */
  pending: { type: Object, default: null },
})
const emit = defineEmits(['choose'])

const root = ref(null)
const measured = ref(props.compact ? 320 : 960)
let observer = null
onMounted(() => {
  if (props.compact || typeof ResizeObserver === 'undefined') return
  observer = new ResizeObserver(([entry]) => { measured.value = Math.max(280, Math.round(entry.contentRect.width)) })
  observer.observe(root.value)
})
onBeforeUnmount(() => observer?.disconnect())

const width = computed(() => measured.value)
const height = computed(() => (props.compact ? 104 : width.value < 560 ? 260 : 340))
const box = computed(() => (props.compact ? { left: 4, right: 6, top: 6, bottom: 6 } : { left: 12, right: width.value < 560 ? 76 : 108, top: 16, bottom: 30 }))

const drawn = computed(() => props.points.map((point, index) => ({ ...point, index })))
const slots = computed(() => drawn.value.length + (props.pending ? 1 : 0))
const span = computed(() => {
  const levels = props.limits ? Object.values(props.limits).filter(value => value !== null) : []
  const known = [...drawn.value.map(point => Number(point.value)), ...levels, ...(props.pending ? [props.pending.value] : [])]
  if (!known.length) return null
  const [low, high] = [props.isRange ? 0 : Math.min(...known), Math.max(...known)]
  const room = (high - low || Math.abs(high) || 1) * 0.08
  return [props.isRange ? 0 : low - room, high + room]
})
const inner = computed(() => ({ width: width.value - box.value.left - box.value.right, height: height.value - box.value.top - box.value.bottom }))
const step = computed(() => inner.value.width / Math.max(1, slots.value))
const x = index => box.value.left + step.value * (index + 0.5)
const y = value => box.value.top + ((span.value[1] - value) / (span.value[1] - span.value[0])) * inner.value.height

const lines = computed(() => (props.limits ? [
  ['LSA', props.limits.upper_action, 'action'], ['LSV', props.limits.upper_warning, 'warning'], [props.isRange ? 'R̄' : 'LC', props.limits.centre, 'centre'],
  ['LIV', props.limits.lower_warning, 'warning'], ['LIA', props.limits.lower_action, 'action'],
].filter(([, value]) => value !== null).map(([name, value, kind]) => ({ name, value, kind })) : []))
const zone = computed(() => (props.limits ? { top: y(props.limits.upper_warning), bottom: props.limits.lower_warning === null ? height.value - box.value.bottom : y(props.limits.lower_warning) } : null))

const included = computed(() => drawn.value.filter(point => !point.excluded))
const path = computed(() => included.value.map((point, order) => `${order ? 'L' : 'M'}${x(point.index).toFixed(1)} ${y(point.value).toFixed(1)}`).join(''))
const pendingPath = computed(() => {
  const last = included.value.at(-1)
  return props.pending && last ? `M${x(last.index).toFixed(1)} ${y(last.value).toFixed(1)}L${x(slots.value - 1).toFixed(1)} ${y(props.pending.value).toFixed(1)}` : null
})

// The point being read: the one under the pointer, else the last one.
const hovered = ref(null)
const selected = ref(null)
const read = computed(() => drawn.value[hovered.value] ?? drawn.value[selected.value] ?? included.value.at(-1) ?? drawn.value.at(-1) ?? null)
const interactive = computed(() => !props.compact && read.value !== null)
const pointText = computed(() => {
  const point = read.value
  if (!point) return ''
  return ['Ponto ' + point.sequence, point.measured_at, figure(point.value, false, props.decimals), props.unit, point.state_label, point.needs_action && 'Acção pendente'].filter(Boolean).join(' · ')
})
function browse(event) {
  if (!interactive.value || event.altKey || event.ctrlKey || event.metaKey) return
  const index = read.value.index
  const last = drawn.value.length - 1
  const destination = { ArrowLeft: index - 1, ArrowDown: index - 1, ArrowRight: index + 1, ArrowUp: index + 1, Home: 0, End: last }[event.key]
  if (event.key === 'Enter' || event.key === ' ') {
    event.preventDefault()
    selected.value = index
    emit('choose', read.value)
  } else if (typeof destination === 'number') {
    event.preventDefault()
    hovered.value = null
    selected.value = Math.max(0, Math.min(last, destination))
  }
}
const behind = computed(() => {
  const point = read.value
  if (!point?.rules?.length || point.rules.every(rule => rule === 'action')) return null
  return pointsBehind(drawn.value, point.index, point.rules).map((index, order) => `${order ? 'L' : 'M'}${x(index).toFixed(1)} ${y(drawn.value[index].value).toFixed(1)}`).join('')
})
const size = computed(() => (props.compact ? 4.5 : Math.min(8, Math.max(4, step.value * 0.45))))
const dates = computed(() => {
  const every = Math.max(1, Math.ceil(drawn.value.length / Math.max(2, Math.floor(inner.value.width / 92))))
  return drawn.value.filter((_, index) => (drawn.value.length - 1 - index) % every === 0)
})
</script>

<template>
  <div ref="root" class="cc-plot" :class="{ 'is-compact': compact }">
    <p v-if="!compact && read" class="cc-read" aria-hidden="true">
      <b>{{ figure(read.value, false, decimals) }}<small v-if="unit">{{ unit }}</small></b>
      <span>N.º {{ read.sequence }} · {{ read.measured_at }}</span>
      <span v-if="limits">{{ distance(read.value, limits, isRange) }}</span>
      <span :data-tone="states[read.state]?.tone">{{ states[read.state]?.label }}</span>
      <span v-if="read.rule_labels?.length" class="rule">{{ read.rule_labels.join(' ') }}</span>
    </p>
    <svg v-if="span" :viewBox="`0 0 ${width} ${height}`" :role="interactive ? 'slider' : 'img'" :aria-label="label"
      :tabindex="interactive ? 0 : undefined" :aria-valuemin="interactive ? 1 : undefined" :aria-valuemax="interactive ? drawn.length : undefined"
      :aria-valuenow="interactive ? read.index + 1 : undefined" :aria-valuetext="interactive ? pointText : undefined"
      :aria-description="interactive ? 'Use as setas para percorrer a série e Enter para abrir o ponto.' : undefined"
      @keydown="browse" @pointerleave="hovered = null">
      <rect v-if="zone" class="zone" :x="box.left" :width="inner.width" :y="zone.top" :height="Math.max(0, zone.bottom - zone.top)" />
      <g v-for="line in lines" :key="line.name">
        <line :x1="box.left" :x2="width - box.right" :y1="y(line.value)" :y2="y(line.value)" :class="line.kind" />
        <text v-if="!compact" :x="width - box.right + 8" :y="y(line.value) + 4" :class="`${line.kind}-text`">{{ line.name }} {{ figure(line.value) }}</text>
      </g>
      <path :d="path" class="run" />
      <path v-if="behind" :d="behind" class="run behind" />
      <path v-if="pendingPath" :d="pendingPath" class="run next" />
      <g v-for="point in drawn" :key="point.id" :data-state="point.state" :data-read="point === read && !compact || undefined">
        <rect v-if="!compact" class="hit" :x="x(point.index) - step / 2" :width="step" :y="box.top" :height="inner.height" @pointerenter="hovered = point.index" @click="emit('choose', point)" />
        <rect class="mark" :x="x(point.index) - size / 2" :y="y(point.value) - size / 2" :width="size" :height="size" />
        <path v-if="point.corrective_action && !compact" class="acted" :d="`M${x(point.index) - 5} ${height - box.bottom + 1}h10`" />
      </g>
      <g v-if="pending" :data-state="pending.state" class="pending">
        <rect class="mark" :x="x(slots - 1) - size / 2 - 1" :y="y(pending.value) - size / 2 - 1" :width="size + 2" :height="size + 2" />
      </g>
      <template v-if="!compact">
        <text v-for="point in dates" :key="point.id" :x="x(point.index)" :y="height - 8" text-anchor="middle">{{ point.measured_at?.slice(0, 5) }}</text>
      </template>
    </svg>
    <p v-else class="cc-empty">Sem valores registados.</p>
    <p v-if="interactive" class="cc-help">← → Percorrer pontos · Enter para abrir</p>
  </div>
</template>

<style scoped>
.cc-plot { min-width: 0; }
svg { display: block; width: 100%; overflow: visible; }
.cc-read { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 18px; min-height: 44px; color: var(--pl-muted); font: 500 var(--type-caption)/1.5 var(--pl-mono); }
.cc-read b { color: var(--pl-fg); font: 700 var(--type-title)/1 var(--pl-sans); letter-spacing: -0.03em; font-variant-numeric: tabular-nums; }
.cc-read b small { margin-left: 6px; font: 500 var(--type-body)/1 var(--pl-sans); letter-spacing: 0; color: var(--pl-muted); }
.cc-read .rule { font-family: var(--pl-sans); }
.cc-read [data-tone="bad"] { color: var(--pl-bad); }
.cc-read [data-tone="wait"] { color: var(--pl-warn); }
.cc-read [data-tone="ok"] { color: var(--pl-ok); }
.cc-empty { display: grid; place-items: center; min-height: 104px; color: var(--pl-faint); font-size: var(--type-caption); }
text { fill: var(--pl-muted); font: 500 11px var(--pl-mono); }
.zone { fill: color-mix(in srgb, var(--pl-ok) 8%, transparent); }
line { stroke-width: 1; }
.centre { stroke: var(--pl-fg); }
.centre-text { fill: var(--pl-fg); }
.warning { stroke: var(--pl-faint); stroke-dasharray: 4 4; }
.action { stroke: var(--pl-bad); }
.action-text { fill: var(--pl-bad); }
.is-compact .centre { stroke: var(--pl-line-strong); }
.is-compact .action { stroke-opacity: 0.55; }
.is-compact .warning { display: none; }
.run { fill: none; stroke: var(--pl-accent-text); stroke-width: 1.5; stroke-linejoin: round; }
.behind { stroke: var(--pl-bad); stroke-width: 3; }
.next { stroke-dasharray: 3 4; }
.mark { fill: var(--pl-accent-text); }
.mark, .acted { pointer-events: none; }
svg:focus-visible { outline: 2px solid var(--pl-accent-text); outline-offset: 3px; }
.cc-help { display: none; font-size: var(--type-caption); color: var(--pl-muted); padding-top: .5rem; }
svg:focus-visible + .cc-help { display: block; }
[data-state="out_of_control"] .mark { fill: var(--pl-bad); }
[data-state="warning"] .mark { fill: var(--pl-warn); }
[data-state="excluded"] .mark { fill: var(--pl-bg); stroke: var(--pl-faint); }
.pending .mark { stroke: var(--pl-fg); stroke-width: 2; }
[data-read] .mark { stroke: var(--pl-fg); stroke-width: 1.5; }
.acted { stroke: var(--pl-fg); stroke-width: 3; }
.hit { fill: transparent; cursor: pointer; }
.hit:hover { fill: color-mix(in srgb, var(--pl-fg) 5%, transparent); }
</style>
