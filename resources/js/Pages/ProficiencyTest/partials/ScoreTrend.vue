<script setup>
import { computed } from 'vue'
import { outcomeTones, showScore } from '@/Utils/proficiencyRound.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

/** A parameter's scores, round after round, against the ±2 and ±3 lines. The scale stops at ±4. */
const props = defineProps({
  rounds: { type: Array, required: true },
  name: { type: String, required: true },
  slots: { type: Number, default: 12 },
})
// En is compared with 1, the others with 3: drawn on the same scale, in parts of their limit.
const height = round => (round.score === null ? null : round.method === 'en' ? round.score * 3 : round.score)
const y = value => 50 - (Math.max(-4, Math.min(4, value)) / 4) * 46
const x = index => ((index + 0.5) / Math.max(props.slots, props.rounds.length)) * 100
const path = computed(() => props.rounds.map((round, index) => ({ round, index })).filter(({ round }) => round.score !== null)
  .map(({ round, index }, order) => `${order ? 'L' : 'M'}${x(index).toFixed(2)} ${y(height(round)).toFixed(2)}`).join(''))
</script>

<template>
  <span class="pt-trend" role="img" :aria-label="`${name}: ${counted(rounds.length, 'ronda', 'rondas')}`">
    <svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
      <rect x="0" width="100" :y="y(2)" :height="y(-2) - y(2)" class="band" />
      <path v-for="level in [3, -3]" :key="level" :d="`M0 ${y(level)}H100`" class="limit" vector-effect="non-scaling-stroke" />
      <path :d="`M0 ${y(0)}H100`" class="zero" vector-effect="non-scaling-stroke" />
      <path :d="path" class="line" vector-effect="non-scaling-stroke" />
    </svg>
    <i v-for="(round, index) in rounds" :key="round.id" :data-tone="outcomeTones[round.outcome]" :data-none="round.score === null || undefined" :style="{ left: `${x(index)}%`, top: `${y(height(round) ?? 0)}%` }" :title="`${round.reference}, ${formatDate(round.date)}: ${showScore(round.score)}`" />
  </span>
</template>

<style scoped>
.pt-trend { position: relative; display: block; width: 100%; height: 72px; }
svg { display: block; width: 100%; height: 100%; }
.band { fill: color-mix(in srgb, var(--pl-ok) 9%, transparent); }
path { fill: none; }
.limit { stroke: var(--pl-bad); stroke-opacity: 0.6; }
.zero { stroke: var(--pl-line-strong); }
.line { stroke: var(--pl-faint); stroke-width: 1; }
i { position: absolute; width: 8px; height: 8px; translate: -50% -50%; background: var(--pl-ok); }
i[data-tone="wait"] { border: 2px solid var(--pl-bad); background: var(--pl-bg); }
i[data-tone="bad"] { background: var(--pl-bad); }
i[data-none] { border: 1px solid var(--pl-faint); background: var(--pl-bg); }
</style>
