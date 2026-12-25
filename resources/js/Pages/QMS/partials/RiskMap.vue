<script setup>
import { computed } from 'vue'
import { impacts, levelFor, likelihoods, matrix, placeOf } from '@/Support/risks.mjs'
import { counted } from '@/Utils/presentation.mjs'

/**
 * Likelihood against impact. With records it counts them and filters by a crossing; with a
 * path it draws how one record moved, from its first rating to the place it should reach.
 */
const props = defineProps({
  kind: { type: String, default: 'risk' },
  records: { type: Array, default: null },
  aim: Boolean,
  path: { type: Array, default: () => [] },
  target: { type: Array, default: null },
  modelValue: { type: String, default: null },
})
const emit = defineEmits(['update:modelValue'])
const key = (likelihood, impact) => `${likelihood}-${impact}`
const counts = computed(() => (props.records ?? []).reduce((all, record) => { const at = key(...placeOf(record, props.aim)); all[at] = (all[at] ?? 0) + 1; return all }, {}))
// Ratings that stayed in the same crossing are one stop of the path.
const stops = computed(() => props.path.filter((place, index) => index === 0 || key(...place) !== key(...props.path[index - 1])))
const point = ([likelihood, impact]) => `${impact * 20 - 10},${(6 - likelihood) * 20 - 10}`
const here = computed(() => stops.value.at(-1))
const spoken = computed(() => [`Agora ${here.value?.[0]} × ${here.value?.[1]}`, props.target ? `pretendido ${props.target[0]} × ${props.target[1]}` : ''].filter(Boolean).join(', '))
</script>

<template>
  <figure class="rm" :data-kind="kind" :role="records ? undefined : 'img'" :aria-label="records ? undefined : spoken">
    <span class="rm-axis rm-axis-y" aria-hidden="true">Probabilidade</span>
    <div class="rm-body">
      <div v-for="row in matrix" :key="row.likelihood" class="rm-row">
        <span class="rm-name" :title="likelihoods[row.likelihood - 1]"><b class="pl-num">{{ row.likelihood }}</b><span>{{ likelihoods[row.likelihood - 1] }}</span></span>
        <template v-for="cell in row.cells" :key="cell.impact">
          <button v-if="records" type="button" class="rm-cell" :data-level="cell.level" :data-empty="!counts[key(cell.likelihood, cell.impact)] || undefined" :disabled="!counts[key(cell.likelihood, cell.impact)]" :aria-pressed="modelValue === key(cell.likelihood, cell.impact)" :aria-label="`${likelihoods[cell.likelihood - 1]}, ${impacts[cell.impact - 1].toLowerCase()}: ${counted(counts[key(cell.likelihood, cell.impact)] ?? 0, 'registo', 'registos')}, ${levelFor({ kind, level: cell.level }).label.toLowerCase()}`" @click="emit('update:modelValue', modelValue === key(cell.likelihood, cell.impact) ? null : key(cell.likelihood, cell.impact))">{{ counts[key(cell.likelihood, cell.impact)] || '' }}</button>
          <span v-else class="rm-cell" data-empty :data-level="cell.level" />
        </template>
      </div>
      <div class="rm-row rm-foot" aria-hidden="true"><span /><span v-for="(label, index) in impacts" :key="label"><b class="pl-num">{{ index + 1 }}</b><span>{{ label }}</span></span></div>
      <svg v-if="!records && here" class="rm-path" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
        <polyline v-if="stops.length > 1" :points="stops.map(point).join(' ')" />
        <polyline v-if="target" class="rm-aim" :points="`${point(here)} ${point(target)}`" />
      </svg>
      <div v-if="!records && here" class="rm-path" aria-hidden="true">
        <i v-for="(stop, index) in stops" :key="index" :data-now="index === stops.length - 1 || undefined" :style="{ left: `${stop[1] * 20 - 10}%`, top: `${(6 - stop[0]) * 20 - 10}%` }" />
        <i v-if="target && target.join() !== here.join()" data-target :style="{ left: `${target[1] * 20 - 10}%`, top: `${(6 - target[0]) * 20 - 10}%` }" />
      </div>
    </div>
    <span class="rm-axis" aria-hidden="true">{{ kind === 'opportunity' ? 'Benefício' : 'Impacto' }}</span>
  </figure>
</template>

<style scoped>
.rm { display: grid; gap: 4px; min-width: 0; container-type: inline-size; }
.rm-axis { color: var(--pl-muted); font-size: var(--type-caption); }
.rm-axis:last-child { justify-self: end; }
.rm-body { --names: 108px; --foot: 54px; position: relative; display: grid; gap: 2px; }
.rm-row { display: grid; grid-template-columns: var(--names) repeat(5, minmax(0, 1fr)); gap: 2px; }
.rm-name { display: flex; align-items: center; gap: 8px; font-size: var(--type-caption); }
.rm-name b, .rm-foot b { color: var(--pl-muted); font-weight: 500; }
.rm-foot { height: var(--foot); }
.rm-foot > span { display: grid; align-content: start; justify-items: center; padding-top: 6px; font-size: var(--type-caption); line-height: 1.2; text-align: center; }
.rm-cell { --tone: var(--pl-accent); display: grid; min-height: 52px; place-items: center; background: color-mix(in srgb, var(--tone) var(--ink), var(--pl-bg)); color: var(--pl-bg); font: 600 var(--type-lead)/1 var(--pl-mono); }
.rm-cell[data-level='low'] { --tone: var(--pl-muted); --ink: 70%; }
.rm-cell[data-level='medium'] { --ink: 88%; color: var(--pl-accent-ink); }
.rm-cell[data-level='high'] { --tone: var(--pl-bad); --ink: 78%; }
.rm-cell[data-level='critical'] { --tone: var(--pl-bad); --ink: 100%; }
.rm-cell[data-empty][data-level='low'] { --ink: 9%; }
.rm-cell[data-empty][data-level='medium'] { --ink: 12%; }
.rm-cell[data-empty][data-level='high'] { --ink: 15%; }
.rm-cell[data-empty][data-level='critical'] { --ink: 30%; }
.rm[data-kind='opportunity'] .rm-cell { --tone: var(--pl-accent); }
.rm[data-kind='opportunity'] .rm-cell:not([data-empty]) { --ink: 90%; color: var(--pl-accent-ink); }
.rm[data-kind='opportunity'] .rm-cell:not([data-empty])[data-level='critical'] { --tone: var(--pl-ok); --ink: 100%; }
button.rm-cell:not(:disabled):hover { outline: 1px solid var(--pl-fg); outline-offset: 1px; }
button.rm-cell[aria-pressed='true'] { outline: 2px solid var(--pl-fg); outline-offset: 1px; }
.rm-path { position: absolute; top: 0; right: 0; bottom: calc(var(--foot) + 2px); left: calc(var(--names) + 2px); pointer-events: none; }
svg.rm-path { width: calc(100% - var(--names) - 2px); height: calc(100% - var(--foot) - 2px); overflow: visible; }
.rm-path polyline { fill: none; stroke: var(--pl-fg); stroke-width: 1.5; vector-effect: non-scaling-stroke; }
.rm-path .rm-aim { stroke-dasharray: 4 4; }
.rm-path i { position: absolute; width: 10px; height: 10px; translate: -50% -50%; border: 1.5px solid var(--pl-fg); background: var(--pl-bg); }
.rm-path i[data-now] { width: 18px; height: 18px; background: var(--pl-fg); }
.rm-path i[data-target] { width: 18px; height: 18px; border-style: dashed; background: transparent; }
/* Too narrow for five names: the ends of the scale say which way it runs. */
@container (max-width: 430px) { .rm-foot > span:not(:nth-child(2), :last-child) > span { display: none; } }
@media (max-width: 767px) { .rm-body { --names: 24px; } .rm-name > span { display: none; } }
</style>
