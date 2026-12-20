<script setup>
import { computed, ref } from 'vue'
import PlanoChart from '@/Components/plano/PlanoChart.vue'
import { roundLabels, standing } from '@/Utils/proficiencyRound.mjs'

/** Every participant's score for one parameter, lowest to highest: the figure of a round's report. */
const props = defineProps({ form: { type: Object, required: true } })
const chosen = ref(0)
const scored = computed(() => props.form.parameters.map((parameter, index) => props.form.participants
  .map(person => ({ name: person.code || person.name, ...standing(person.results[index], parameter, props.form.scoring_method) }))
  .filter(row => row.score !== null).sort((a, b) => a.score - b.score)))
const current = computed(() => (scored.value[chosen.value]?.length ? chosen.value : Math.max(0, scored.value.findIndex(rows => rows.length))))
const rows = computed(() => scored.value[current.value] ?? [])
const line = (value, label, tone) => [{ value, label: `+${label}`, tone }, { value: -value, label: `−${label}`, tone }]
const limits = computed(() => (props.form.scoring_method === 'en' ? line(1, '1', 'bad') : [...line(3, '3', 'bad'), ...line(2, '2', 'warn')]))
const counts = computed(() => ['satisfactory', 'questionable', 'unsatisfactory'].map(outcome => [roundLabels[outcome], rows.value.filter(row => row.outcome === outcome).length]).filter(([, count]) => count))
</script>

<template>
  <section v-if="rows.length" class="pl-panel" aria-labelledby="scores-title">
    <header class="pl-panel-head">
      <h2 id="scores-title" class="pl-k">Pontuações por ordem</h2>
      <span class="text-sm text-[var(--pl-muted)]">{{ counts.map(([label, count]) => `${label}: ${count}`).join(', ') }}</span>
    </header>
    <div class="grid gap-4 p-5">
      <div v-if="form.parameters.length > 1" class="pl-tabs" role="group" aria-label="Parâmetro">
        <button v-for="(parameter, index) in form.parameters" :key="index" type="button" class="pl-tab" :aria-pressed="index === current" :disabled="!scored[index].length" @click="chosen = index">{{ parameter.name || parameter.code }}</button>
      </div>
      <PlanoChart kind="column" :label="`Pontuações de ${form.parameters[current].name || form.parameters[current].code}, da mais baixa à mais alta`" :categories="rows.map(row => row.name)" :series="[{ name: 'Pontuação', data: rows.map(row => row.score) }]" format="decimal" :height="280" :reference="limits" />
    </div>
  </section>
</template>
