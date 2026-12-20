<script setup>
import { computed, ref } from 'vue'
import { Plus, Users } from '@lucide/vue'
import { editRoster, outcomes, outcomeTones, parseFigure, robust, roundLabels, scoring, showFigure, showScore, standing } from '@/Utils/proficiencyRound.mjs'

/**
 * A round this laboratory runs: every participant against every parameter. The assigned value
 * can be written, or taken from the participants with the robust mean of ISO 13528.
 */
const props = defineProps({
  form: { type: Object, required: true },
  canEdit: Boolean,
})
defineEmits(['roster'])
const method = computed(() => props.form.scoring_method)
const rule = computed(() => scoring[method.value])
const selected = ref(null)
const cellOf = (person, index) => standing(person.results[index], props.form.parameters[index], method.value)
const statistics = computed(() => props.form.parameters.map((_, index) => robust(props.form.participants.map(person => parseFigure(person.results[index].value)).filter(value => value !== null))))
const chosen = computed(() => {
  if (!selected.value) return null
  const person = props.form.participants[selected.value[0]]
  const parameter = props.form.parameters[selected.value[1]]
  return person && parameter ? { person, parameter, cell: person.results[selected.value[1]], ...cellOf(person, selected.value[1]) } : null
})
const name = row => row.name || row.code || 'Sem nome'
const digits = value => Number(value.toPrecision(5))
function adopt(index) {
  const found = statistics.value[index]
  const text = value => String(digits(value)).replace('.', ',')
  Object.assign(props.form.parameters[index], { assigned_value: text(found.mean), assigned_uncertainty: text(found.uncertainty), ...(parseFigure(props.form.parameters[index].standard_deviation) === null ? { standard_deviation: text(found.deviation) } : {}) })
}
</script>

<template>
  <section class="pl-panel" aria-labelledby="grid-title">
    <header class="pl-panel-head">
      <h2 id="grid-title" class="pl-k">Resultados dos participantes</h2>
      <div v-if="canEdit" class="flex gap-3">
        <button type="button" class="ds-table-action" @click="$emit('roster')"><Users aria-hidden="true" /> Participantes e parâmetros</button>
      </div>
    </header>
    <div v-if="!form.participants.length || !form.parameters.length" class="grid justify-items-start gap-3 p-5 text-sm">
      <p class="text-[var(--pl-muted)]">Inscreva os participantes e os parâmetros da ronda, ou importe-os da folha modelo.</p>
      <button v-if="canEdit" type="button" class="ds-button ds-button-secondary" @click="$emit('roster')"><Plus aria-hidden="true" /> Inscrever participantes</button>
    </div>
    <div v-else class="pt-grid" tabindex="0" role="region" aria-labelledby="grid-title">
      <DataTable :stack="false" class="pt-table">
        <thead>
          <tr><th scope="col">Participante</th><th v-for="(parameter, index) in form.parameters" :key="index" scope="col">{{ name(parameter) }}<small v-if="parameter.unit">{{ parameter.unit }}</small></th></tr>
        </thead>
        <tbody>
          <tr v-for="(person, row) in form.participants" :key="row">
            <th scope="row">{{ name(person) }}<small>{{ person.name && person.code ? person.code : roundLabels[person.status] }}</small></th>
            <td v-for="(parameter, index) in form.parameters" :key="index" :data-tone="outcomeTones[cellOf(person, index).outcome]" :data-selected="(selected?.[0] === row && selected[1] === index) || undefined">
              <BaseInput v-model="person.results[index].value" :disabled="!canEdit" autocomplete="off" :aria-label="`${name(parameter)} de ${name(person)}`" @focus="selected = [row, index]" />
              <span class="pl-num">{{ cellOf(person, index).score === null ? (cellOf(person, index).outcome === 'pending' ? '' : roundLabels[cellOf(person, index).outcome]) : showScore(cellOf(person, index).score) }}</span>
            </td>
          </tr>
        </tbody>
        <tfoot>
          <tr><th scope="row">Média robusta<small>Algoritmo A, ISO 13528</small></th>
            <td v-for="(found, index) in statistics" :key="index">
              <template v-if="found"><span class="pl-num block">{{ showFigure(digits(found.mean), 6) }} ± {{ showFigure(digits(found.deviation), 6) }}</span><button v-if="canEdit" type="button" class="ds-link" @click="adopt(index)">Usar como atribuído</button></template>
              <span v-else class="text-[var(--pl-faint)]">Com 3 resultados</span>
            </td></tr>
          <tr><th scope="row">Valor atribuído</th><td v-for="(parameter, index) in form.parameters" :key="index"><BaseInput v-model="parameter.assigned_value" :disabled="!canEdit" inputmode="decimal" :aria-label="`Valor atribuído de ${name(parameter)}`" /></td></tr>
          <tr><th scope="row">u do valor atribuído</th><td v-for="(parameter, index) in form.parameters" :key="index"><BaseInput v-model="parameter.assigned_uncertainty" :disabled="!canEdit" inputmode="decimal" :aria-label="`Incerteza do valor atribuído de ${name(parameter)}`" /></td></tr>
          <tr><th scope="row">Desvio-padrão (σpt)</th><td v-for="(parameter, index) in form.parameters" :key="index"><BaseInput v-model="parameter.standard_deviation" :disabled="!canEdit" inputmode="decimal" :aria-label="`Desvio-padrão de ${name(parameter)}`" /></td></tr>
        </tfoot>
      </DataTable>
    </div>
    <div v-if="chosen" class="pt-cell" aria-live="polite">
      <p><strong>{{ name(chosen.person) }}, {{ name(chosen.parameter) }}</strong><span v-if="chosen.score !== null" class="pl-num block">{{ rule.symbol }} {{ showScore(chosen.score) }}</span></p>
      <BaseInput v-model="chosen.cell.uncertainty" :disabled="!canEdit" label="U (k = 2)" inputmode="decimal" />
      <BaseInput v-model="chosen.cell.z_score" :disabled="!canEdit" :label="`${rule.symbol} escrito à mão`" inputmode="decimal" />
      <BaseSelect v-if="chosen.score === null" v-model="chosen.cell.outcome" :disabled="!canEdit" label="Classificação"><option v-for="value in outcomes" :key="value" :value="value">{{ roundLabels[value] }}</option></BaseSelect>
      <BaseInput v-model="chosen.cell.notes" :disabled="!canEdit" class="grow" label="Observações" maxlength="2000" />
    </div>
  </section>
</template>

<style scoped>
.pt-grid { overflow-x: auto; }
.pt-table { min-width: 100%; border-collapse: separate; border-spacing: 0; font-size: var(--type-body); }
th, td { border-bottom: 1px solid var(--pl-line); border-right: 1px solid var(--pl-line); padding: 8px 10px; text-align: left; vertical-align: top; }
th:first-child { position: sticky; left: 0; z-index: 1; min-width: 170px; max-width: 240px; background: var(--pl-bg); }
td, thead th:not(:first-child) { min-width: 150px; }
thead th { position: static; height: 54px !important; padding-block: 10px !important; background: var(--pl-layer); font-weight: 600; }
thead th:first-child { position: sticky; background: var(--pl-layer); }
th small { display: block; color: var(--pl-muted); font-size: var(--type-caption); font-weight: 400; }
tbody th, tfoot th { font-weight: 500; }
tbody td > .pl-num { display: block; min-height: 18px; margin-top: 4px; color: var(--pl-muted); font-size: var(--type-caption); }
td[data-tone="ok"] { box-shadow: inset 0 -2px var(--pl-ok); }
td[data-tone="wait"] { box-shadow: inset 0 -2px var(--pl-warn); background: color-mix(in srgb, var(--pl-warn) 6%, transparent); }
td[data-tone="bad"] { box-shadow: inset 0 -2px var(--pl-bad); background: color-mix(in srgb, var(--pl-bad) 8%, transparent); }
td[data-tone="bad"] > .pl-num { color: var(--pl-bad); }
td[data-selected] { outline: 2px solid var(--pl-accent-text); outline-offset: -2px; }
tfoot td, tfoot th { background: var(--pl-layer); }
tfoot tr:first-child > * { border-top: 1px solid var(--pl-line-strong); }
.pt-cell { display: flex; flex-wrap: wrap; align-items: end; gap: 12px 16px; border-top: 1px solid var(--pl-line); padding: 16px 20px; }
.pt-cell > p { flex: 1 0 100%; display: flex; gap: 16px; }
.grow { flex: 1 1 220px; }
</style>
