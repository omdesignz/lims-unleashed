<script setup>
import { computed, reactive } from 'vue'
import { ChevronDown, Plus, Trash2 } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { editRoster, hasResult, outcomes, outcomeTones, roundLabels, scoring, showScore, standing } from '@/Utils/proficiencyRound.mjs'
import ScoreScale from './ScoreScale.vue'

/**
 * What this laboratory found, one line per parameter. Before the report arrives only the result
 * matters; with the assigned values in, each line works out its score and says how it went.
 */
const props = defineProps({
  form: { type: Object, required: true },
  own: { type: Number, required: true },
  canEdit: Boolean,
  // Past submission the values handed in stay as they were.
  submitted: Boolean,
})
const method = computed(() => props.form.scoring_method)
const rule = computed(() => scoring[method.value])
const person = computed(() => props.form.participants[props.own])
const rows = computed(() => props.form.parameters.map((parameter, index) => ({ parameter, index, cell: person.value.results[index], ...standing(person.value.results[index], parameter, method.value) })))

// Only what this way of scoring uses is asked for.
const columns = computed(() => [
  { key: 'value', label: 'Resultado', of: 'cell' },
  { key: 'uncertainty', label: 'U (k = 2)', of: 'cell' },
  { key: 'assigned_value', label: 'Valor atribuído', of: 'parameter' },
  ...(['z', 'z_prime'].includes(method.value) ? [{ key: 'standard_deviation', label: 'σpt', hint: 'Desvio-padrão do ensaio', of: 'parameter' }] : []),
  ...(method.value === 'z' ? [] : [{ key: 'assigned_uncertainty', label: 'u atribuído', hint: 'Incerteza padrão do valor atribuído', of: 'parameter' }]),
])
const fixed = (row, column) => props.submitted && column.of === 'cell' && row.cell.handed?.includes(column.key)
const cellErrors = row => ['value', 'uncertainty', 'z_score'].map(field => props.form.errors[`participant_results.${props.own}.results.${row.index}.${field}`])
const parameterErrors = row => ['name', 'code', 'unit', 'assigned_value', 'assigned_uncertainty', 'standard_deviation'].map(field => props.form.errors[`parameters.${row.index}.${field}`])
const problem = row => [...cellErrors(row), ...parameterErrors(row)].find(Boolean)

const open = reactive({})
const isOpen = row => open[row.index] ?? (props.canEdit && !row.parameter.name)
const removable = row => props.canEdit && !props.form.participants.some(other => other !== person.value && hasResult(other.results[row.index]))
function remove(row) {
  editRoster(props.form, 'parameters', row.index)
  Object.keys(open).forEach(key => delete open[key])
}
</script>

<template>
  <section class="pl-panel" aria-labelledby="own-title">
    <header class="pl-panel-head py-2">
      <h2 id="own-title" class="pl-k">Os nossos resultados</h2>
      <label class="pt-code">Código na ronda <BaseInput v-model="person.code" :disabled="!canEdit" maxlength="100" /></label>
    </header>
    <p v-if="!rows.length" class="p-5 text-sm text-[var(--pl-muted)]">{{ canEdit ? 'Acrescente os parâmetros que a ronda pede. Pode também importá-los da folha modelo.' : 'Sem resultados registados.' }}</p>
    <div v-else class="pt-own" :style="{ '--figures': columns.length }">
      <div class="line head" aria-hidden="true"><span>Parâmetro</span><span v-for="column in columns" :key="column.key" :title="column.hint">{{ column.label }}</span><span>{{ rule.symbol }}</span></div>
      <div v-for="row in rows" :key="row.index" class="row" role="group" :aria-label="row.parameter.name || `Parâmetro ${row.index + 1}`">
        <div class="line">
          <div class="name">
            <strong>{{ row.parameter.name || 'Novo parâmetro' }}</strong><small v-if="row.parameter.unit">{{ row.parameter.unit }}</small>
          </div>
          <label v-for="column in columns" :key="column.key" class="figure">
            <span>{{ column.label }}</span>
            <BaseInput v-model="row[column.of][column.key]" :disabled="!canEdit || fixed(row, column)" :title="fixed(row, column) ? 'Valor já entregue ao provedor' : undefined" :aria-label="`${column.hint || column.label}, ${row.parameter.name}`" autocomplete="off" :inputmode="column.key === 'value' ? 'text' : 'decimal'" />
          </label>
          <div class="score">
            <template v-if="row.score !== null">
              <b class="pl-num" :data-tone="outcomeTones[row.outcome]">{{ showScore(row.score) }}</b>
              <ScoreScale :score="row.score" :method="method" />
            </template>
            <StatusChip v-else :tone="outcomeTones[row.outcome]">{{ roundLabels[row.outcome] }}</StatusChip>
          </div>
          <button type="button" class="ds-icon-button" :aria-expanded="isOpen(row)" :aria-label="`Mais sobre ${row.parameter.name || 'este parâmetro'}`" @click="open[row.index] = !isOpen(row)"><ChevronDown aria-hidden="true" :class="{ 'rotate-180': isOpen(row) }" /></button>
        </div>
        <p v-if="problem(row)" class="ds-field-error px-5 pb-3" role="alert">{{ problem(row) }}</p>
        <p v-else-if="row.cell.notes && !isOpen(row)" class="px-5 pb-3 text-xs text-[var(--pl-muted)]">{{ row.cell.notes }}</p>
        <div v-if="isOpen(row)" class="more">
          <BaseInput v-model="row.parameter.name" class="wide" :disabled="!canEdit" label="Nome do parâmetro" maxlength="255" />
          <BaseInput v-model="row.parameter.unit" :disabled="!canEdit" label="Unidade" maxlength="100" />
          <BaseInput v-model="row.cell.z_score" :disabled="!canEdit" :label="`${rule.symbol} do relatório`" :title="'Se o provedor deu uma pontuação diferente, é a dele que conta.'" inputmode="decimal" autocomplete="off" />
          <BaseSelect v-if="row.score === null" v-model="row.cell.outcome" :disabled="!canEdit" label="Avaliação do provedor">
            <option v-for="value in outcomes" :key="value" :value="value">{{ roundLabels[value] }}</option>
          </BaseSelect>
          <BaseInput v-model="row.cell.notes" class="wide" :disabled="!canEdit" label="Observações" maxlength="2000" />
          <button v-if="removable(row)" type="button" class="ds-table-action" @click="remove(row)"><Trash2 aria-hidden="true" /> Retirar da ronda</button>
        </div>
      </div>
    </div>
    <footer v-if="canEdit" class="border-t border-[var(--pl-line)] p-3"><button type="button" class="ds-table-action" @click="editRoster(form, 'parameters')"><Plus aria-hidden="true" /> Acrescentar parâmetro</button></footer>
  </section>
</template>

<style scoped>
.pt-code { display: flex; align-items: center; gap: 10px; color: var(--pl-muted); font-size: var(--type-caption); }
.pt-code > :last-child { width: 110px; }
.pt-own { container-type: inline-size; }
.row + .row { border-top: 1px solid var(--pl-line); }
.line { display: grid; grid-template-columns: minmax(110px, 1.3fr) repeat(var(--figures), minmax(68px, 1fr)) minmax(120px, 1.3fr) 32px; align-items: center; gap: 10px; padding: 12px 12px 12px 20px; }
.head { padding-block: 8px; background: var(--pl-layer); border-bottom: 1px solid var(--pl-line); color: var(--pl-muted); font-size: var(--type-caption); }
.name { min-width: 0; overflow-wrap: anywhere; line-height: 1.35; font-size: var(--type-body); }
.name small { margin-left: 6px; color: var(--pl-muted); font-size: var(--type-caption); }
.figure > span { display: none; color: var(--pl-muted); font-size: var(--type-caption); }
.score { display: grid; grid-template-columns: 52px minmax(0, 1fr); align-items: center; gap: 8px; }
.score > :only-child { grid-column: 1 / -1; justify-self: start; }
.score :deep(.pt-scale) { min-width: 0; }
.score b { font-weight: 600; }
.score b[data-tone="bad"], .score b[data-tone="wait"] { color: var(--pl-bad); }
.more { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); align-items: end; gap: 12px; border-top: 1px solid var(--pl-line); background: var(--pl-layer); padding: 16px 20px; }
.more > .wide { grid-column: span 2; }
@container (max-width: 560px) {
  .head { display: none; }
  .line { position: relative; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; padding: 16px; }
  .line > .name { grid-column: 1 / -1; padding-right: 44px; }
  .line > .ds-icon-button { position: absolute; top: 8px; right: 8px; }
  .line > .score { grid-column: 1 / -1; }
  .figure > span { display: block; margin-bottom: 4px; }
  .more > .wide { grid-column: 1 / -1; }
}
</style>
