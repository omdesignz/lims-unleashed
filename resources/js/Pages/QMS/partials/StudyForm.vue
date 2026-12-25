<script setup>
import { computed, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Trash2 } from '@lucide/vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import StudyPlot from './StudyPlot.vue'
import StudyEvidence from './StudyEvidence.vue'
import ValidationCriterion from './ValidationCriterion.vue'
import {
  criterionFields, criterionPayload, details, evaluateStudy, guides, issueWords, observationPayload, observations, plain, readingProblem,
  referenceFields, showLimits, showValue, sourceFields, writeReadings,
} from '@/Support/methodValidation.mjs'

const props = defineProps({
  study: Object, validation: Object, characteristics: Object, people: Array, actorId: Number, today: String, access: Object,
})
const emit = defineEmits(['closed'])
const given = props.study
const method = props.validation
const planning = method.status === 'draft'
const note = method.status === 'approved'
const hasData = !!(given.confirmed_version || given.judged || given.readings?.length || given.restricted)
const removing = ref(false)
const busy = ref(false)
const form = useForm({
  ...criterionFields(given), ...sourceFields(given),
  text: given.from_controls ? '' : writeReadings(given.readings), reference_value: plain(given.reference_value),
  reference_uncertainty: plain(given.reference_uncertainty), judged: given.judged ?? null, notes: given.notes ?? '',
  performed_at: given.performed_at ?? props.today, performed_by_id: given.performed_by_id ?? props.actorId, change_reason: '',
})
const unit = method.unit ?? ''
const guide = computed(() => guides[form.characteristic])
const parsed = computed(() => observations(form))
const study = computed(() => ({ ...given, ...referenceFields(form), readings: parsed.value.rows, judged: form.judged }))
const result = computed(() => evaluateStudy(study.value))
const inputError = computed(() => readingProblem(parsed.value))
const readingError = computed(() => inputError.value ?? Object.entries(form.errors)
  .find(([key]) => key === 'readings' || key.startsWith('readings.'))?.[1])
const general = computed(() => ['revision', 'parent_revision', 'context_lab_id', 'history', 'workflow', 'source', 'stock', 'date', 'used_by', 'warehouse_id', 'usage_type', 'project', 'remarks',
  ...Object.keys(form.errors).filter(key => key.includes('.') && !key.startsWith('readings.') && !key.startsWith('controls.'))])
const context = { context_lab_id: method.lab_id, parent_revision: method.revision, ...(given.id && { revision: given.revision }) }
const options = { preserveScroll: true, onSuccess: () => emit('closed') }
const routeFor = action => route('method-validations.studies.' + action, given.id ? [method.id, given.id] : method.id)
const save = note ? 'Guardar nota' : planning ? 'Guardar critério' : 'Guardar resultados'
function submit() {
  form.clearErrors()
  if (removing.value) {
    form.transform(() => context).delete(routeFor('destroy'), options)
    return
  }
  if (planning) {
    form.transform(data => ({ ...criterionPayload(data), ...context }))
    if (given.id) form.put(routeFor('update'), options)
    else form.post(routeFor('store'), options)
    return
  }
  if (note) {
    form.transform(data => ({ notes: data.notes, ...context })).put(routeFor('note'), options)
    return
  }
  if (busy.value) return form.setError('source', 'Aguarde a leitura da ficha de controlo.')
  if (form.origin && !form.material) return form.setError('source', 'Escolha o material ou altere a origem.')
  if (inputError.value) return
  if (form.from_controls && form.controls.some(row => row.changed || !row.importable)) return form.setError('source', 'Reveja as fichas de controlo antes de importar.')
  form.transform(data => ({ ...context, ...observationPayload(data) })).put(routeFor('record'), options)
}
</script>

<template>
  <FormPanel :form="form" :title="given.id ? (given.title || characteristics[given.characteristic]) : 'Nova característica'" :general="general"
    :save="removing ? 'Confirmar remoção' : save" :size="note || removing ? 'narrow' : 'wide'" @submit="submit" @closed="emit('closed')">
    <p v-if="removing" class="pl-banner text-sm">A característica sai do plano. As versões anteriores ficam no histórico. Confirma a remoção?</p>
    <template v-else-if="planning">
      <section class="pl-form-section">
        <header><h3>Característica</h3></header>
        <div class="pl-form-grid">
          <BaseSelect v-model="form.characteristic" label="Característica" required :disabled="hasData" :error="form.errors.characteristic">
            <option v-for="(label, key) in characteristics" :key="key" :value="key">{{ label }}</option>
          </BaseSelect>
          <BaseInput v-model="form.title" :label="form.characteristic === 'other' ? 'Nome' : 'Nível ou condição'" :required="form.characteristic === 'other'" maxlength="200" :error="form.errors.title" />
        </div>
      </section>
      <section class="pl-form-section">
        <header><h3>Critério de aceitação</h3></header>
        <ValidationCriterion :row="form" :unit="unit" :errors="form.errors" />
      </section>
      <p v-if="hasData" class="pl-banner text-sm">Ao confirmar o novo plano, será preciso reavaliar os resultados anteriores.</p>
    </template>
    <template v-else-if="note">
      <p class="text-sm text-[var(--pl-muted)]">A anotação fica no histórico. Os resultados aprovados mantêm-se.</p>
      <BaseTextarea v-model="form.notes" label="Notas da avaliação" :rows="5" required maxlength="5000" :error="form.errors.notes" />
    </template>
    <template v-else>
      <div class="grid gap-1 border-l-2 border-[var(--pl-accent)] pl-4 text-sm">
        <span class="pl-k">Plano v{{ method.plan_version }} · {{ characteristics[given.characteristic] }}</span>
        <strong v-if="guide">{{ guide.measure }} {{ showLimits(given, unit) }}</strong>
        <p v-if="given.minimum_count">Mínimo de {{ given.minimum_count }} {{ given.characteristic === 'linearity' ? 'pontos' : 'leituras' }}</p>
        <p v-if="given.criterion" class="whitespace-pre-line wrap-anywhere">{{ given.criterion }}</p>
      </div>
      <StudyEvidence :form="form" :original="given" :validation="method" :access="access" @busy="busy = $event" />
      <section class="pl-form-section">
        <header><h3>{{ guide ? 'Leituras' : 'Parecer' }}</h3></header>
        <div v-if="guide" class="st">
          <div class="grid min-w-0 content-start gap-2">
            <div v-if="form.from_controls">
              <p class="text-sm font-semibold">Importadas do controlo interno</p>
              <pre class="mt-2 text-sm whitespace-pre-wrap wrap-anywhere">{{ writeReadings(parsed.rows) }}</pre>
              <p v-if="readingError" class="ds-field-error">{{ readingError }}</p>
            </div>
            <template v-else>
              <BaseTextarea v-model="form.text" :label="guide.readings" :rows="7" spellcheck="false" :placeholder="form.characteristic === 'linearity' ? 'x  y' : '5,10 5,11 5,12'" required :error="readingError" />
              <p class="text-xs text-[var(--pl-muted)]">Cole os dados da folha de cálculo. Separe os valores por espaços, tabulações ou ponto e vírgula.</p>
            </template>
          </div>
          <div v-if="!inputError" class="st-result" aria-live="polite">
            <p class="flex flex-wrap items-baseline justify-between gap-2"><span class="text-sm">{{ guide.measure }}</span>
              <StatusChip v-if="result.meets !== null" :tone="result.meets ? 'ok' : 'bad'">{{ result.meets ? 'Cumpre' : 'Não cumpre' }}</StatusChip>
            </p>
            <strong class="pl-num">{{ showValue(study, result, unit) }}</strong>
            <p v-if="result.issue" class="text-sm text-[var(--pl-muted)]">{{ issueWords[result.issue] }}</p>
            <StudyPlot v-if="result.value != null" :study="study" :result="result" :unit="unit" />
            <dl><div v-for="[label, value] in details(study, result, unit)" :key="label"><dt>{{ label }}</dt><dd class="pl-num">{{ value }}</dd></div></dl>
          </div>
        </div>
        <div v-else class="grid gap-3">
          <div class="pl-segmented" role="group" aria-label="Parecer">
            <button type="button" :aria-pressed="form.judged === 'pass'" @click="form.judged = 'pass'">Cumpre</button>
            <button type="button" :aria-pressed="form.judged === 'fail'" @click="form.judged = 'fail'">Não cumpre</button>
          </div>
          <p v-if="form.errors.judged" class="ds-field-error">{{ form.errors.judged }}</p>
        </div>
      </section>
      <section class="pl-form-section">
        <header><h3>Registo</h3></header>
        <div class="pl-form-grid">
          <BaseInput v-model="form.performed_at" label="Realizado a" type="date" :max="today" required :error="form.errors.performed_at" />
          <RecordSelect v-model="form.performed_by_id" :records="people" label="Realizado por" :error="form.errors.performed_by_id" />
          <BaseTextarea v-model="form.notes" class="pl-span-2" :label="!guide ? 'Fundamentação do parecer' : form.characteristic === 'trueness' && !form.origin ? 'Origem do valor de referência e notas' : 'Notas e evidências'"
            :required="!guide || (form.characteristic === 'trueness' && !form.origin)" :rows="3" maxlength="5000" :error="form.errors.notes" />
          <BaseTextarea v-if="hasData" v-model="form.change_reason" class="pl-span-2" label="Motivo da alteração ou reconfirmação" :rows="2"
            required minlength="5" maxlength="2000" :error="form.errors.change_reason" />
        </div>
      </section>
    </template>
    <template v-if="planning && given.id" #extra>
      <button type="button" class="ds-button ds-button-ghost" :disabled="form.processing" @click="removing = !removing">
        <Trash2 v-if="!removing" aria-hidden="true" class="size-4" /> {{ removing ? 'Manter' : 'Retirar' }}
      </button>
    </template>
  </FormPanel>
</template>

<style scoped>
.st { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 24px; }
.st :deep(textarea) { font-family: var(--pl-mono); }
.st-result { display: grid; align-content: start; gap: 10px; background: var(--pl-layer); padding: 16px; }
.st-result > strong { font-size: var(--type-section); font-weight: 500; line-height: 1.1; }
.st-result dl { font-size: var(--type-caption); }
.st-result dl > div { display: flex; justify-content: space-between; gap: 12px; border-top: 1px solid var(--pl-line); padding: 5px 0; }
.st-result dt { color: var(--pl-muted); }
@media (max-width: 767px) { .st { grid-template-columns: minmax(0, 1fr); } }
</style>
