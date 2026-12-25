<script setup>
import { computed, nextTick, reactive, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import { useConfirmation } from '@/Composables/useConfirmation'
import SlideOver from '@/Components/slide-over.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { distance, entryValue, figure, judgeReading, states } from '@/Support/controlCharts.mjs'
import { counted, laboratoryDate } from '@/Utils/presentation.mjs'

/**
 * One analytical run, every control value in it: the person at the bench writes the
 * figures down the list and sees at once which chart each one puts out of control.
 */
const props = defineProps({
  charts: { type: Array, required: true },
  rules: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['close'])

const form = useForm({ measured_at: laboratoryDate(new Date()), run_reference: '', entries: [] })
const entries = reactive(Object.fromEntries(props.charts.map(chart => [chart.id, { value: '', replicate_a: '', replicate_b: '' }])))
const method = ref('')
const { confirm, decision } = useConfirmation()
const methods = computed(() => [...new Set(props.charts.map(chart => chart.method).filter(Boolean))].sort((a, b) => a.localeCompare(b, 'pt')))
const shown = computed(() => props.charts.filter(chart => !method.value || chart.method === method.value))

const touched = chart => Object.values(entries[chart.id]).some(value => String(value).trim() !== '')
// A value typed and then hidden by the method filter is still part of the run.
const filled = computed(() => props.charts.filter(touched))
const verdicts = computed(() => Object.fromEntries(filled.value.map(chart => {
  const value = entryValue(entries[chart.id], chart.is_range)
  const reading = judgeReading(chart.points, chart.limits, value, form.measured_at, chart.point_count)
  return [chart.id, reading ? { value, ...reading } : null]
})))
const verdict = chart => verdicts.value[chart.id]
const incomplete = computed(() => filled.value.filter(chart => !verdict(chart)))
const hidden = computed(() => filled.value.filter(chart => !shown.value.includes(chart)))
const out = computed(() => filled.value.filter(chart => verdict(chart)?.state === 'out_of_control').length)

// The server answers by position in what was sent.
const sent = ref([])
const errorOf = chart => {
  const index = sent.value.indexOf(chart.id)
  return index < 0 ? null : form.errors['entries.' + index] || ['chart_id', 'value', 'replicate_a', 'replicate_b'].map(field => form.errors[`entries.${index}.${field}`]).find(Boolean)
}

function close() {
  if (!filled.value.length && !form.run_reference) emit('close')
  else confirm({ title: 'Descartar corrida?', description: 'Os valores introduzidos ainda não foram registados.', confirm: 'Descartar', cancel: 'Continuar a editar', variant: 'warning' })
    .then(ok => { if (ok) emit('close') })
  return false
}

function submit() {
  if (form.processing || incomplete.value.length || !filled.value.length) return
  sent.value = filled.value.map(chart => chart.id)
  form.transform(data => ({ ...data, entries: filled.value.map(chart => ({ chart_id: chart.id, ...entries[chart.id] })) }))
    .post(route('control-charts.runs.store'), {
      preserveScroll: true,
      onSuccess: () => emit('close'),
      onError: () => {
        method.value = ''
        nextTick(() => list.value?.querySelector('[role="alert"]')?.scrollIntoView({ block: 'center' }))
      },
    })
}

const list = ref(null)
function next(event) {
  const inputs = [...list.value.querySelectorAll('input')]
  inputs[inputs.indexOf(event.target) + 1]?.focus()
}
</script>

<template>
  <SlideOver size="wide" title="Registar corrida" description="Escreva os valores de controlo desta corrida. As cartas em branco ficam como estão." :disabled="form.processing" :before-close="close">
    <template #content>
      <ConfirmDialog v-if="decision" v-bind="decision" />
      <form id="control-run" class="grid gap-6 px-6 py-5" @submit.prevent="submit">
        <div class="grid gap-4 sm:grid-cols-3">
          <BaseInput v-model="form.measured_at" type="date" label="Data da medição" :error="form.errors.measured_at" required />
          <BaseInput v-model="form.run_reference" label="Corrida ou lote analítico" :error="form.errors.run_reference" maxlength="120" />
          <BaseSelect v-if="methods.length > 1" v-model="method" label="Método">
            <option value="">Todos os métodos</option>
            <option v-for="name in methods" :key="name" :value="name">{{ name }}</option>
          </BaseSelect>
        </div>
        <p v-if="hidden.length" role="status" class="pl-banner pl-banner-warn p-3 text-sm">
          <span class="min-w-0 wrap-anywhere">
            {{ counted(hidden.length, 'carta preenchida fora do filtro', 'cartas preenchidas fora do filtro') }} · {{ hidden.map(chart => chart.name).join(', ') }}.
            <button type="button" class="font-medium underline" @click="method = ''">Conferir todas</button>
          </span>
        </p>
        <p v-if="form.errors.entries" role="alert" class="ds-field-error">{{ form.errors.entries }}</p>

        <ol ref="list" class="cc-sheet" aria-label="Cartas desta corrida">
          <li v-for="chart in shown" :key="chart.id" :data-state="verdict(chart)?.state">
            <div class="what">
              <strong>{{ chart.name }}</strong>
              <small>{{ [chart.control_material, chart.limits ? (chart.is_range ? `até ${figure(chart.limits.upper_warning)}` : `${figure(chart.limits.lower_warning)} a ${figure(chart.limits.upper_warning)}`) + (chart.unit ? ` ${chart.unit}` : '') : 'sem limites'].filter(Boolean).join(' · ') }}</small>
            </div>
            <div class="values">
              <template v-if="chart.is_range">
                <BaseInput v-model="entries[chart.id].replicate_a" inputmode="decimal" autocomplete="off" :aria-label="`1.ª réplica de ${chart.name}`" placeholder="1.ª" @keydown.enter.prevent="next" />
                <BaseInput v-model="entries[chart.id].replicate_b" inputmode="decimal" autocomplete="off" :aria-label="`2.ª réplica de ${chart.name}`" placeholder="2.ª" @keydown.enter.prevent="next" />
              </template>
              <BaseInput v-else v-model="entries[chart.id].value" inputmode="decimal" autocomplete="off" :aria-label="`Valor de ${chart.name}`" @keydown.enter.prevent="next" />
            </div>
            <div class="says" aria-live="polite">
              <span v-if="verdict(chart)?.incomplete" class="last">Data anterior ao histórico visível. Avaliação no registo.</span>
              <template v-else-if="verdict(chart)">
                <span v-if="verdict(chart).backdated" class="last">Medição anterior</span>
                <StatusChip :tone="states[verdict(chart).state].tone">{{ states[verdict(chart).state].label }}</StatusChip>
                <span class="pl-num">{{ distance(verdict(chart).value, chart.limits, chart.is_range) ?? figure(verdict(chart).value) }}</span>
              </template>
              <span v-else-if="touched(chart)" class="text-[var(--pl-bad)]">{{ chart.is_range ? 'Confira a data e as duas réplicas.' : 'Confira a data e o valor.' }}</span>
              <span v-else class="last">{{ chart.last_measured_at ? `Último em ${chart.last_measured_at}` : 'Sem pontos' }}</span>
            </div>
            <p v-if="errorOf(chart)" role="alert" class="ds-field-error note">{{ errorOf(chart) }}</p>
            <p v-else-if="verdict(chart)?.rules.length" class="note">{{ verdict(chart).rules.map(rule => rules[rule]).join(' ') }}</p>
          </li>
        </ol>
      </form>
    </template>
    <template #action_buttons>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm" :class="out ? 'text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">
          {{ filled.length ? counted(filled.length, 'carta preenchida', 'cartas preenchidas') : 'Nenhum valor escrito' }}<template v-if="out">, {{ out }} fora de controlo</template>
          <template v-if="incomplete.length"> · {{ counted(incomplete.length, 'por completar', 'por completar') }}</template>
        </p>
        <div class="flex gap-2">
          <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="close">Cancelar</button>
          <button type="submit" form="control-run" class="ds-button ds-button-primary" :disabled="form.processing || !filled.length || Boolean(incomplete.length)">Registar corrida</button>
        </div>
      </div>
    </template>
  </SlideOver>
</template>

<style scoped>
.cc-sheet { display: grid; border: 1px solid var(--pl-line); container-type: inline-size; }
.cc-sheet li { display: grid; grid-template-columns: minmax(0, 1fr) 200px 190px; align-items: center; gap: 6px 16px; border-bottom: 1px solid var(--pl-line); padding: 10px 14px; }
.cc-sheet li:last-child { border-bottom: 0; }
.cc-sheet li[data-state="out_of_control"] { box-shadow: inset 3px 0 var(--pl-bad); }
.what strong, .what small { display: block; overflow-wrap: anywhere; }
.what strong { font-size: var(--type-body); font-weight: 600; }
.what small, .last { color: var(--pl-muted); font-size: var(--type-caption); }
.values { display: flex; gap: 8px; }
.values > * { flex: 1; min-width: 0; }
.says { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
.note { grid-column: 1 / -1; color: var(--pl-bad); font-size: var(--type-caption); }
@container (max-width: 620px) {
  .cc-sheet li { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); }
  .what { grid-column: 1 / -1; }
}
</style>
