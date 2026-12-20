<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { alerts, outcomeTones, scoring, showScore } from '@/Utils/proficiencyRound.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'
import ScoreTrend from './ScoreTrend.vue'

/** One parameter over the rounds this laboratory took part in. */
const props = defineProps({ parameter: { type: Object, required: true } })
const last = computed(() => props.parameter.rounds.at(-1))
const alert = computed(() => alerts[props.parameter.alert])
</script>

<template>
  <li class="pt-record">
    <div>
      <h3>{{ parameter.name }}</h3>
      <p>{{ parameter.judged ? `${parameter.satisfactory} de ${counted(parameter.judged, 'resultado satisfatório', 'resultados satisfatórios')}` : 'Sem avaliação do provedor' }}</p>
    </div>
    <ScoreTrend :rounds="parameter.rounds" :name="parameter.name" />
    <div>
      <Link :href="route('proficiency_tests.show', last.id)" class="ds-link">{{ last.reference }}</Link>
      <p><b class="pl-num mr-2" :data-tone="outcomeTones[last.outcome]">{{ last.score === null ? 'Sem pontuação' : `${scoring[last.method]?.symbol} ${showScore(last.score)}` }}</b> <span class="pl-num">{{ formatDate(last.date) }}</span></p>
    </div>
    <p v-if="alert" class="alert" :data-tone="alert.tone"><strong>{{ alert.label }}.</strong> {{ alert.text }}</p>
  </li>
</template>

<style scoped>
.pt-record { display: grid; grid-template-columns: minmax(150px, 1fr) minmax(0, 2.2fr) minmax(150px, 0.9fr); align-items: center; gap: 10px 28px; border-bottom: 1px solid var(--pl-line); padding: 16px 20px; font-size: var(--type-body); }
.pt-record:last-child { border-bottom: 0; }
h3 { font-weight: 600; }
p { color: var(--pl-muted); }
b { color: var(--pl-fg); font-weight: 600; }
b[data-tone="bad"], .alert[data-tone="bad"] strong { color: var(--pl-bad); }
b[data-tone="wait"], .alert strong { color: var(--pl-warn); }
.alert { grid-column: 1 / -1; max-width: 80ch; }
@media (max-width: 760px) { .pt-record { grid-template-columns: minmax(0, 1fr); } }
</style>
