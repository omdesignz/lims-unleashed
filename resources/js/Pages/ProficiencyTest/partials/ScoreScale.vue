<script setup>
import { computed } from 'vue'
import { outcomeOf, outcomeTones, scoring, showScore } from '@/Utils/proficiencyRound.mjs'

/** Where a score falls: the band it should stay in, the warning band, and beyond. */
const props = defineProps({
  score: { type: Number, default: null },
  method: { type: String, default: 'z' },
})
const rule = computed(() => scoring[props.method] ?? scoring.z)
const reach = computed(() => rule.value.limit * 1.4)
const place = value => `${50 + (Math.max(-reach.value, Math.min(reach.value, value)) / reach.value) * 50}%`
const inner = computed(() => rule.value.warning ?? rule.value.limit)
const label = computed(() => (props.score === null ? `Sem ${rule.value.label}` : `${rule.value.label} ${showScore(props.score)}`))
</script>

<template>
  <span class="pt-scale" role="img" :aria-label="label">
    <i class="band" :style="{ left: place(-inner), right: `calc(100% - ${place(inner)})` }" />
    <template v-for="side in [-1, 1]" :key="side">
      <i v-if="rule.warning" class="tick" :style="{ left: place(side * rule.warning) }" />
      <i class="tick limit" :style="{ left: place(side * rule.limit) }" />
    </template>
    <i class="tick zero" style="left: 50%" />
    <b v-if="score !== null" :data-tone="outcomeTones[outcomeOf(score, method)]" :style="{ left: place(score) }" />
  </span>
</template>

<style scoped>
.pt-scale { position: relative; display: block; width: 100%; min-width: 120px; height: 24px; border-bottom: 1px solid var(--pl-line); }
.pt-scale i { position: absolute; top: 0; bottom: 0; }
.band { background: color-mix(in srgb, var(--pl-ok) 10%, transparent); }
.tick { width: 1px; background: var(--pl-line-strong); }
.limit { background: var(--pl-bad); opacity: 0.7; }
.zero { background: var(--pl-faint); }
.pt-scale b { position: absolute; top: 50%; width: 10px; height: 10px; translate: -50% -50%; background: var(--pl-accent-text); }
.pt-scale b[data-tone="ok"] { background: var(--pl-ok); }
.pt-scale b[data-tone="wait"] { border: 2px solid var(--pl-bad); background: var(--pl-bg); }
.pt-scale b[data-tone="bad"] { background: var(--pl-bad); }
</style>
