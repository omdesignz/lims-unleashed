<script setup>
import { computed, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Trash2 } from '@lucide/vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import StudyPlot from './StudyPlot.vue'
import { details, evaluateStudy, guides, issueWords, judged, parseReadings, showValue, writeReadings } from '@/Support/methodValidation.mjs'

/** One characteristic: the readings go in as they were pasted, and the result shows at once. */
const props = defineProps({ study: { type: Object, required: true }, validation: { type: Object, required: true }, characteristics: { type: Object, required: true }, people: { type: Array, default: () => [] } })
const emit = defineEmits(['closed'])
const given = props.study
const plain = value => (value === null || value === undefined ? '' : String(value).replace('.', ','))
const text = ref(writeReadings(given.readings))
const form = useForm({
  characteristic: given.characteristic, title: given.title ?? '', reference_value: plain(given.reference_value), reference_uncertainty: plain(given.reference_uncertainty), limit_min: plain(given.limit_min), limit_max: plain(given.limit_max),
  judged: given.judged ?? null, notes: given.notes ?? '', performed_at: given.performed_at ?? '', performed_by_id: given.performed_by_id ?? null,
})
const guide = computed(() => guides[form.characteristic])
const parsed = computed(() => parseReadings(text.value))
const study = computed(() => ({ ...form.data(), readings: parsed.value.rows }))
const result = computed(() => evaluateStudy(study.value))
const unit = computed(() => props.validation.unit ?? '')
const limitUnit = computed(() => guide.value?.unit ?? unit.value)
const readingError = computed(() => form.errors.readings ?? Object.entries(form.errors).find(([key]) => key.startsWith('readings.'))?.[1])
const context = () => ({ context_lab_id: props.validation.lab_id, ...(given.id && { revision: given.revision }) })
const options = { preserveScroll: true, onSuccess: () => emit('closed') }
function submit() {
  if (parsed.value.wrong.length && guide.value) return
  const known = guide.value
  form.transform(data => ({
    ...data, ...context(), readings: known ? parsed.value.rows : null, judged: known ? null : data.judged,
    ...(known?.limits.includes('min') ? {} : { limit_min: null }), ...(known?.limits.includes('max') ? {} : { limit_max: null }), ...(data.characteristic === 'trueness' ? {} : { reference_value: null, reference_uncertainty: null }),
  }))
  if (given.id) form.put(route('method-validations.studies.update', [props.validation.id, given.id]), options)
  else form.post(route('method-validations.studies.store', props.validation.id), options)
}
const remove = () => form.transform(context).delete(route('method-validations.studies.destroy', [props.validation.id, given.id]), options)
</script>

<template>
  <FormPanel :form="form" :title="given.id ? (given.title || characteristics[given.characteristic]) : 'Nova característica'" size="wide" @submit="submit" @closed="emit('closed')">
    <section class="pl-form-section"><header><h3>O que se estuda</h3></header><div class="pl-form-grid">
      <BaseSelect v-model="form.characteristic" label="Característica" required :error="form.errors.characteristic"><option v-for="(label, key) in characteristics" :key="key" :value="key">{{ label }}</option></BaseSelect>
      <BaseInput v-model="form.title" :label="form.characteristic === 'other' ? 'Nome' : 'Nível ou condição'" :placeholder="judged.includes(form.characteristic) ? '' : 'Ex.: Repetibilidade a 10 µg/L'" maxlength="200" :error="form.errors.title" />
    </div></section>
    <section v-if="guide" class="pl-form-section"><header><h3>Critério de aceitação</h3></header><div class="pl-form-grid">
      <BaseInput v-if="guide.limits.includes('min')" v-model="form.limit_min" :label="`${guide.measure}, mínimo${limitUnit ? ` (${limitUnit})` : ''}`" inputmode="decimal" :error="form.errors.limit_min" />
      <BaseInput v-if="guide.limits.includes('max')" v-model="form.limit_max" :label="`${guide.measure}, máximo${limitUnit ? ` (${limitUnit})` : ''}`" inputmode="decimal" :error="form.errors.limit_max" />
      <template v-if="form.characteristic === 'trueness'"><BaseInput v-model="form.reference_value" :label="`Valor de referência${unit ? ` (${unit})` : ''}`" inputmode="decimal" :error="form.errors.reference_value" /><BaseInput v-model="form.reference_uncertainty" label="Incerteza-padrão da referência" inputmode="decimal" :error="form.errors.reference_uncertainty" /></template>
    </div></section>
    <section class="pl-form-section"><header><h3>{{ guide ? 'Leituras' : 'Conclusão' }}</h3></header>
      <div v-if="guide" class="st">
        <div><BaseTextarea v-model="text" :label="guide.readings" :rows="9" spellcheck="false" placeholder="10,1 10,2 9,9" :error="readingError || (parsed.wrong.length ? `Não é um número: ${parsed.wrong.slice(0, 3).join(', ')}` : '')" /></div>
        <div class="st-result" aria-live="polite">
          <p class="flex items-baseline justify-between gap-3"><span class="text-sm">{{ guide.measure }}</span><StatusChip v-if="result.meets !== null" :tone="result.meets ? 'ok' : 'bad'">{{ result.meets ? 'Cumpre' : 'Não cumpre' }}</StatusChip></p>
          <strong class="pl-num">{{ showValue(study, result, unit) }}</strong>
          <p v-if="result.issue" class="text-sm text-[var(--pl-muted)]">{{ issueWords[result.issue] }}</p>
          <StudyPlot :study="study" />
          <dl><div v-for="[label, value] in details(study, result, unit)" :key="label"><dt>{{ label }}</dt><dd class="pl-num">{{ value }}</dd></div></dl>
        </div>
      </div>
      <div v-else class="grid gap-3"><div class="pl-segmented" role="group" aria-label="Conclusão"><button type="button" :aria-pressed="form.judged === 'pass'" @click="form.judged = form.judged === 'pass' ? null : 'pass'">Cumpre</button><button type="button" :aria-pressed="form.judged === 'fail'" @click="form.judged = form.judged === 'fail' ? null : 'fail'">Não cumpre</button></div><p v-if="form.errors.judged" class="ds-field-error" role="alert">{{ form.errors.judged }}</p></div>
    </section>
    <section class="pl-form-section"><header><h3>Registo</h3></header><div class="pl-form-grid">
      <BaseInput v-model="form.performed_at" label="Realizado a" type="date" :error="form.errors.performed_at" />
      <RecordSelect v-model="form.performed_by_id" :records="people" label="Realizado por" :error="form.errors.performed_by_id" />
      <BaseTextarea v-model="form.notes" class="pl-span-2" :label="guide ? 'Notas' : 'O que se fez e o que se viu'" :rows="3" maxlength="5000" :error="form.errors.notes" />
    </div></section>
    <template v-if="given.id" #extra><button type="button" class="ds-button ds-button-ghost" :disabled="form.processing" @click="remove"><Trash2 aria-hidden="true" class="size-4" /> Retirar</button></template>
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
