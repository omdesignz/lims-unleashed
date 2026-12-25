<script setup>
import { useId } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { showScore } from '@/Utils/proficiencyRound.mjs'

/** Results of external rounds that weigh on this record. */
defineProps({ results: { type: Array, default: () => [] }, blocked: Boolean })
const title = useId()
</script>

<template>
  <section v-if="results.length || blocked" class="pl-panel min-w-0" :aria-labelledby="title">
    <div class="pl-panel-head"><h2 :id="title" class="pl-k">Ensaios de proficiência</h2></div>
    <p v-if="blocked && !results.length" class="pl-banner pl-banner-warn m-4 text-sm">Há um resultado de ensaio de proficiência em seguimento. Consulte o responsável pela qualidade.</p>
    <component :is="row.url ? Link : 'div'" v-for="row in results" :key="row.id" :href="row.url || undefined" class="pl-row flex-wrap items-center gap-2 text-sm">
      <span class="grid min-w-0 gap-1 wrap-anywhere"><strong>{{ row.name }}</strong><span class="pl-muted">{{ row.reference }}<template v-if="row.score !== null && row.score !== undefined"> · {{ showScore(row.score) }}</template></span></span>
      <span class="flex items-center gap-2"><StatusChip :tone="row.pending ? 'wait' : 'neutral'">{{ row.label }}</StatusChip><ArrowUpRight v-if="row.url" aria-hidden="true" class="size-4 shrink-0" /></span>
    </component>
  </section>
</template>
