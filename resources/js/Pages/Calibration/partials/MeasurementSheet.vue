<script setup>
import { computed, ref } from 'vue'
import { ArrowDown, ArrowUp, Plus, Trash2 } from '@lucide/vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { toNumber } from '@/Support/calibration.mjs'
import { composePieces, conformities, describePieces, figuresIn, formatMeasure, isMaterialMeasure, piecesOf, pointIssues, readsStandard, samePiece } from '@/Support/calibrationJobs.mjs'

/**
 * The bench sheet: one block for each point with its readings, and beside it the error,
 * the uncertainty and the verdict, worked out while the person writes. Enter goes to the next
 * reading; a column copied from a spreadsheet fills the readings that follow.
 */
const props = defineProps({
  run: { type: Object, required: true },
  results: { type: Object, default: () => ({ points: [] }) },
  model: { type: String, required: true },
  repetitions: { type: Number, default: 1 },
  standards: { type: Array, default: () => [] },
  unit: { type: String, default: '' },
  upDown: Boolean,
  readonly: Boolean,
  selected: { type: Number, default: 0 },
  errors: { type: Object, default: () => ({}) },
  path: { type: String, default: '' },
})
const emit = defineEmits(['select', 'change'])

const sheet = ref(null)
const editing = ref(null)
const paired = computed(() => readsStandard(props.model))
const material = computed(() => isMaterialMeasure(props.model))
const pieces = computed(() => piecesOf(props.standards))
// Pieces are chosen for each point; an instrument with a scale serves them all.
const usesPieces = computed(() => ['indication', 'substitution'].includes(props.model) && pieces.value.length > 0)
const standardUnit = computed(() => props.standards[0]?.unit ?? props.unit)
const itemName = computed(() => (props.model === 'substitution' ? 'Item' : 'Instrumento'))
const rows = computed(() => (paired.value
  ? [{ key: 'reference_readings', label: 'Padrão' }, { key: 'readings', label: itemName.value }]
  : [{ key: 'readings', label: props.model === 'measure' ? `Padrão, ${standardUnit.value}` : 'Leituras' }]))
const worst = computed(() => props.results.points ?? [])
const pointName = (point, index) => (point.nominal === '' ? `ponto ${index + 1}` : `${point.nominal} ${props.unit}${props.upDown ? (point.direction === 'down' ? ', descida' : ', subida') : ''}`)
const errorAt = (index, field) => props.errors[`${props.path}.points.${index}.${field}`]

function cells() {
  // In pairs: the standard first, then the instrument, then the next repetition.
  return [...(sheet.value?.querySelectorAll('[data-reading]') ?? [])].sort((a, b) => Number(a.dataset.reading) - Number(b.dataset.reading))
}
const order = (pointIndex, rowIndex, readingIndex) => pointIndex * 1000 + readingIndex * 2 + rowIndex

function next(event) {
  const all = cells()
  const following = all[all.indexOf(event.target) + (event.shiftKey ? -1 : 1)]
  following?.focus()
  following?.select()
}

function paste(event, pointIndex, row, readingIndex) {
  const figures = figuresIn(event.clipboardData?.getData('text') ?? '')
  if (figures.length < 2) return
  event.preventDefault()
  // The figures go on along the same row, from point to point.
  let [point, reading] = [pointIndex, readingIndex]
  for (const figure of figures) {
    while (point < props.run.points.length && reading >= props.run.points[point][row].length) { point++; reading = 0 }
    if (point >= props.run.points.length) break
    props.run.points[point][row][reading++] = figure.replace('.', ',')
  }
  emit('change')
}

function setNominal(point, value) {
  point.nominal = value
  if (usesPieces.value) point.references = composePieces(pieces.value, value)
  else if (props.model === 'indication' || props.model === 'substitution') point.references = point.references.map(reference => ({ ...reference, nominal: toNumber(value) }))
  emit('change')
}

function togglePiece(point, piece) {
  const has = point.references.some(reference => samePiece(reference, piece))
  point.references = has ? point.references.filter(reference => !samePiece(reference, piece)) : [...point.references, piece].sort((a, b) => b.nominal - a.nominal)
  emit('change')
}

function setStandard(point, id) {
  point.references = id ? [{ standard_id: Number(id), nominal: toNumber(point.nominal), mark: null }] : []
  emit('change')
}

function addPoint() {
  props.run.points.push({
    nominal: '', direction: 'up', references: usesPieces.value ? [] : (props.run.points.at(-1)?.references ?? []).map(reference => ({ ...reference, nominal: null })),
    readings: Array(props.repetitions).fill(''), reference_readings: paired.value ? Array(props.repetitions).fill('') : [],
  })
  emit('change')
}

function removePoint(index) {
  props.run.points.splice(index, 1)
  editing.value = null
  emit('change')
}
</script>

<template>
  <div ref="sheet" class="cal-sheet">
    <section
      v-for="(point, index) in run.points" :key="index" class="cal-point" :data-selected="index === selected || undefined"
      :aria-label="`Ponto ${pointName(point, index)}`" @focusin="emit('select', index)" @click="emit('select', index)"
    >
      <div class="cal-nominal">
        <span v-if="upDown" class="cal-direction" :title="point.direction === 'down' ? 'A descer' : 'A subir'"><component :is="point.direction === 'down' ? ArrowDown : ArrowUp" aria-hidden="true" /></span>
        <strong v-if="readonly" class="pl-num">{{ point.nominal || '—' }}</strong>
        <BaseInput v-else :model-value="point.nominal" class="pl-num" inputmode="decimal" autocomplete="off" :aria-label="`Valor nominal do ponto ${index + 1}`" :aria-invalid="Boolean(errorAt(index, 'nominal'))" @update:model-value="setNominal(point, $event)" />
        <span class="text-[var(--pl-muted)]">{{ unit }}</span>
        <p v-if="usesPieces" class="cal-pieces">
          <span class="pl-num">{{ describePieces(point.references) || 'Sem padrão' }}</span>
          <button v-if="!readonly" type="button" class="ds-link" :aria-expanded="editing === index" :aria-label="`${editing === index ? 'Fechar' : 'Alterar'} as peças de ${pointName(point, index)}`" @click="editing = editing === index ? null : index">{{ editing === index ? 'Fechar' : 'Alterar' }}</button>
        </p>
        <div v-else-if="standards.length > 1" class="cal-pieces">
          <span v-if="readonly">{{ standards.find(item => item.id === point.references[0]?.standard_id)?.code ?? '—' }}</span>
          <div v-else class="w-full">
            <BaseSelect :model-value="point.references[0]?.standard_id ?? ''" :aria-label="`Padrão do ponto ${pointName(point, index)}`" @update:model-value="setStandard(point, $event)">
              <option v-for="standard in standards" :key="standard.id" :value="standard.id">{{ standard.code }}</option>
            </BaseSelect>
          </div>
        </div>
      </div>

      <div class="cal-body">
        <div v-if="editing === index && !readonly" class="cal-picker" role="group" :aria-label="`Peças para ${pointName(point, index)}`">
          <button v-for="piece in pieces" :key="`${piece.standard_id}-${piece.nominal}-${piece.mark}`" type="button" :aria-pressed="point.references.some(reference => samePiece(reference, piece))" @click="togglePiece(point, piece)">{{ formatMeasure(piece.nominal) }}{{ piece.mark }}</button>
        </div>

        <div v-for="(row, rowIndex) in rows" :key="row.key" class="cal-row">
          <span class="cal-label">{{ row.label }}</span>
          <div class="cal-readings" :data-written="readonly || undefined">
            <template v-for="(reading, readingIndex) in point[row.key]" :key="readingIndex">
              <span v-if="readonly" class="cal-written pl-num">{{ reading || '—' }}</span>
              <BaseInput
                v-else v-model="point[row.key][readingIndex]" class="pl-num" inputmode="decimal" autocomplete="off" :data-reading="order(index, rowIndex, readingIndex)"
                :aria-label="`${row.label}, leitura ${readingIndex + 1} de ${pointName(point, index)}`" :aria-invalid="Boolean(errorAt(index, `${row.key}.${readingIndex}`)) || (reading !== '' && toNumber(reading) === null)"
                @update:model-value="emit('change')" @keydown.enter.prevent="next" @paste="paste($event, index, row.key, readingIndex)"
              />
            </template>
          </div>
        </div>
        <ul v-if="worst[index]?.issues?.length && (worst[index].count || readonly)" class="cal-issues">
          <li v-for="issue in worst[index].issues" :key="issue">{{ pointIssues[issue] ?? issue }}</li>
        </ul>
      </div>

      <div class="cal-result">
        <dl>
        <div><dt>{{ material ? 'Valor' : 'Média' }}</dt><dd class="pl-num">{{ formatMeasure(material ? worst[index]?.reference : worst[index]?.mean, worst[index]?.decimals ?? 4) }}</dd></div>
        <div><dt>{{ material ? 'Desvio' : 'Erro' }}</dt><dd class="pl-num font-semibold">{{ formatMeasure(worst[index]?.reported_error ?? null, worst[index]?.decimals) }}</dd></div>
        <div><dt>U</dt><dd class="pl-num">{{ formatMeasure(worst[index]?.uncertainty ?? null, worst[index]?.decimals) }}</dd></div>
        </dl>
        <div class="cal-verdict">
          <StatusChip v-if="worst[index]?.conformity" :tone="conformities[worst[index].conformity].tone">{{ conformities[worst[index].conformity].label }}</StatusChip>
          <button v-if="!readonly && run.points.length > 1" type="button" class="ds-icon-button cal-remove" :aria-label="`Retirar o ponto ${pointName(point, index)}`" @click.stop="removePoint(index)"><Trash2 aria-hidden="true" /></button>
        </div>
      </div>
    </section>
    <div v-if="!readonly" class="p-3"><button type="button" class="ds-button ds-button-ghost" @click="addPoint"><Plus aria-hidden="true" /> Acrescentar um ponto</button></div>
  </div>
</template>

<style scoped>
.cal-sheet { container-type: inline-size; }
.cal-point { display: grid; grid-template-columns: 160px minmax(0, 1fr) 390px; gap: 12px 24px; align-items: start; border-bottom: 1px solid var(--pl-line); border-left: 3px solid transparent; padding: 14px 16px 14px 13px; }
.cal-point[data-selected] { border-left-color: var(--pl-accent-text); background: var(--pl-layer); }
.cal-nominal { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; min-height: 36px; font-size: var(--type-lead); }
.cal-nominal > :deep(.ds-field) { width: 96px; min-height: 36px; font-weight: 600; }
.cal-direction :deep(svg) { width: 16px; height: 16px; color: var(--pl-muted); }
.cal-pieces { display: flex; width: 100%; flex-wrap: wrap; gap: 0 10px; color: var(--pl-muted); font-size: var(--type-body); }
.cal-body { display: grid; gap: 8px; min-width: 0; }
.cal-row { display: grid; grid-template-columns: 76px minmax(0, 1fr); gap: 8px; align-items: center; font-size: var(--type-body); }
.cal-label { color: var(--pl-muted); font-size: var(--type-caption); }
.cal-readings { display: grid; grid-template-columns: repeat(auto-fill, minmax(80px, 1fr)); gap: 6px; }
.cal-readings :deep(.ds-field) { min-height: 36px; padding-inline: 8px; }
.cal-readings[data-written] { display: flex; flex-wrap: wrap; gap: 4px 20px; }
.cal-picker { display: flex; flex-wrap: wrap; gap: 6px; padding-left: 84px; }
.cal-picker button { min-height: 36px; border: 1px solid var(--pl-line-strong); padding: 0 12px; font: 500 var(--type-body)/1 var(--pl-mono); }
.cal-picker button[aria-pressed="true"] { border-color: var(--pl-accent); background: var(--pl-accent); color: var(--pl-accent-ink); }
.cal-issues { padding-left: 84px; color: var(--pl-bad); font-size: var(--type-caption); }
.cal-result { display: grid; grid-template-columns: minmax(0, 1fr) 140px; gap: 4px 8px; text-align: right; }
.cal-result dl { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
.cal-result dt { color: var(--pl-muted); font-size: var(--type-caption); }
.cal-result dd { font-size: var(--type-body); }
.cal-verdict { display: flex; align-items: center; justify-content: flex-end; gap: 8px; min-height: 36px; }
.cal-remove { opacity: 0.55; }
.cal-remove:is(:hover, :focus-visible) { opacity: 1; }
@container (max-width: 959px) {
  .cal-point { grid-template-columns: 180px minmax(0, 1fr); }
  .cal-result { grid-column: 1 / -1; text-align: left; }
}
@container (max-width: 639px) {
  .cal-point { grid-template-columns: minmax(0, 1fr); }
  .cal-row { grid-template-columns: minmax(0, 1fr); gap: 4px; }
  .cal-picker, .cal-issues { padding-left: 0; }
  .cal-readings :deep(.ds-field), .cal-picker button { min-height: 44px; }
  .cal-result { grid-template-columns: minmax(0, 1fr); }
  .cal-verdict { justify-content: space-between; }
}
</style>
