<script setup>
import { displayScore, scoreLabels, scoreTone } from '@/Support/satisfaction.mjs'

defineProps({ rating: { type: Object, required: true } })
</script>

<template>
  <section class="pl-panel min-w-0" aria-labelledby="submitted-scores">
    <header class="pl-panel-head">
      <h2 id="submitted-scores" class="font-semibold">Avaliação enviada</h2>
      <span class="pl-num text-sm">Média <strong>{{ displayScore(rating.average) }}</strong> / 5</span>
    </header>
    <dl class="divide-y divide-[var(--pl-line)] px-4 sm:px-5">
      <div v-for="row in rating.criteria" :key="row.id" class="flex flex-wrap items-center justify-between gap-2 py-4 text-sm">
        <dt class="min-w-0 wrap-anywhere">{{ row.name }}</dt>
        <dd class="flex flex-wrap items-center gap-3">
          <span class="pl-muted text-xs">{{ scoreLabels[row.score] }}</span>
          <span class="score" :data-tone="scoreTone(row.score)">
            <span class="flex gap-1" aria-hidden="true"><i v-for="part in 5" :key="part" class="h-3 w-2.5" :class="part <= row.score ? 'bg-current' : 'bg-[var(--pl-line)]'" /></span>
            {{ row.score }} / 5
          </span>
        </dd>
      </div>
    </dl>
    <div v-if="rating.review || rating.reply_requested" class="grid gap-3 border-t border-[var(--pl-line)] p-4 text-sm leading-6 sm:p-5">
      <p v-if="rating.review" class="whitespace-pre-wrap wrap-anywhere">{{ rating.review }}</p>
      <p v-if="rating.reply_requested" class="pl-acc font-semibold">Resposta solicitada no portal</p>
    </div>
  </section>
</template>

<style scoped>
.score { display: inline-flex; align-items: center; gap: .75rem; font-variant-numeric: tabular-nums; font-weight: 600; }
.score[data-tone="bad"] { color: var(--pl-bad); }
.score[data-tone="ok"] { color: var(--pl-ok); }
</style>
