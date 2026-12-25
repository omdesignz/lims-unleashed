<script setup>
import { amount, periodName } from '@/Support/objectives.mjs'

/** One block per period, in order: kept, missed, or still without a figure. */
defineProps({ track: { type: Array, required: true }, objective: { type: Object, required: true } })
const state = period => !period.closed ? 'running' : period.value === null ? (['nodata', 'absent'].includes(period.stage) ? 'nodata' : 'missing') : period.met ? 'met' : 'missed'
const words = { met: 'cumpre', missed: 'não cumpre', nodata: 'sem dados', missing: 'por medir', running: 'a decorrer' }
</script>

<template>
  <ol class="ps"><li v-for="period in track" :key="period.start" :data-state="state(period)" :data-running="!period.closed || undefined" :title="`${periodName(period.start, objective.frequency)}: ${amount(period.value, objective.unit)}`"><span class="sr-only">{{ periodName(period.start, objective.frequency) }}: {{ amount(period.value, objective.unit) }}, {{ words[state(period)] }}</span></li></ol>
</template>

<style scoped>
.ps { display: flex; gap: 3px; }
.ps > li { width: 14px; height: 14px; border: 1px solid transparent; }
.ps > [data-state='met'] { background: var(--pl-accent); }
.ps > [data-state='missed'] { background: var(--pl-bad); }
.ps > [data-state='missing'] { border: 1px dashed var(--pl-bad); }
.ps > [data-state='nodata'] { background: var(--pl-line); }
.ps > [data-state='running'] { border-color: var(--pl-line-strong); }
.ps > [data-running]:not([data-state='running']) { opacity: 0.45; }
</style>
