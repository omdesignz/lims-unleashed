<template>
  <SlideOver v-if="show" size="narrow" title="Registar calibração" :description="item.name" :disabled="form.processing" @closed="emit('close')">
    <template #content>
      <div v-if="!kinds.length" class="space-y-4 p-6 text-sm">
        <p class="pl-banner pl-banner-warn">As calibrações ficam no registo de manutenção, numa categoria com o código CAL_EXT (externa) ou CAL_INT (interna). Nenhuma existe ainda.</p>
        <Link :href="route('vap-maintenance.categories')" class="ds-button ds-button-secondary">Abrir categorias de manutenção</Link>
      </div>
      <form v-else id="calibration-form" class="space-y-6 p-6" @submit.prevent="submit">
        <fieldset class="min-w-0">
          <legend class="ds-field-label">Resultado</legend>
          <div class="pl-choices mt-2 sm:grid-cols-3">
            <label v-for="outcome in outcomes" :key="outcome.value" class="pl-choice">
              <RadioInput v-model="form.outcome" name="outcome" :value="outcome.value" />
              <span><strong>{{ outcome.label }}</strong><small>{{ outcome.guidance }}</small></span>
            </label>
          </div>
        </fieldset>

        <div class="grid gap-4 sm:grid-cols-2">
          <DateTimePicker v-model="form.calibration_date" label="Data da calibração" required :max="laboratoryDate(new Date())" :error="form.errors.calibration_date" />
          <div v-if="form.outcome !== 'failed'">
            <DateTimePicker v-model="form.next_calibration_date" label="Válida até" required :min="form.calibration_date" :error="form.errors.next_calibration_date" />
            <div class="mt-2 flex gap-2">
              <button v-for="months in [6, 12, 24]" :key="months" type="button" class="ds-chip" :aria-pressed="form.next_calibration_date === monthsAfter(months)" @click="form.next_calibration_date = monthsAfter(months)">{{ months }} meses</button>
            </div>
          </div>
        </div>
        <p v-if="form.outcome === 'failed'" class="pl-banner pl-banner-bad text-sm">O equipamento fica bloqueado para ensaios a partir desta data, até registar uma calibração aprovada.</p>

        <div class="grid gap-4 sm:grid-cols-2">
          <BaseSelect v-model="form.kind" label="Tipo" required :error="form.errors.kind">
            <option v-for="kind in kinds" :key="kind.value" :value="kind.value">{{ kind.label }}</option>
          </BaseSelect>
          <BaseInput v-model="form.performed_by" label="Executada por" required maxlength="255" :error="form.errors.performed_by" />
          <BaseSelect v-if="form.kind === 'external'" v-model="form.supplier_id" label="Prestador" :error="form.errors.supplier_id">
            <option value="">Sem fornecedor registado</option>
            <option v-for="supplier in calibration.suppliers" :key="supplier.id" :value="supplier.id">{{ supplier.name }}</option>
          </BaseSelect>
          <BaseInput v-model="form.certificate_number" label="Número do certificado" maxlength="255" :error="form.errors.certificate_number" />
        </div>

        <fieldset class="min-w-0">
          <legend class="text-sm font-semibold">Medições</legend>
          <div class="mt-3 grid gap-4 sm:grid-cols-2">
            <BaseInput v-model="form.measurement_before" label="Erro encontrado" maxlength="255" placeholder="−0,5 mg" :error="form.errors.measurement_before" />
            <BaseInput v-if="form.outcome === 'adjusted'" v-model="form.measurement_after" label="Erro depois do ajuste" maxlength="255" placeholder="+0,1 mg" :error="form.errors.measurement_after" />
            <BaseInput v-model="form.tolerance" label="Erro máximo admissível" maxlength="255" placeholder="±0,5 mg" :error="form.errors.tolerance" />
            <BaseInput v-model="form.range" label="Gama calibrada" maxlength="255" placeholder="0 a 220 g" :error="form.errors.range" />
          </div>
        </fieldset>
        <BaseTextarea v-model="form.standards_used" label="Padrões usados" :rows="2" :error="form.errors.standards_used" />
        <BaseTextarea v-model="form.notes" label="Observações" :rows="2" :error="form.errors.notes" />
      </form>
    </template>
    <template v-if="kinds.length" #action_buttons>
      <div class="flex justify-end gap-3">
        <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="emit('close')">Cancelar</button>
        <button type="submit" form="calibration-form" class="ds-button ds-button-primary" :disabled="form.processing || !isFormValid">{{ form.processing ? 'A guardar…' : 'Registar calibração' }}</button>
      </div>
    </template>
  </SlideOver>
</template>

<script setup>
import { computed, watch } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import DateTimePicker from '@/Components/base/DateTimePicker.vue'
import RadioInput from '@/Components/base/RadioInput.vue'
import SlideOver from '@/Components/slide-over.vue'
import { addMonths } from '@/Support/inventory.mjs'
import { laboratoryDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  show: Boolean,
  item: { type: Object, default: () => ({}) },
  /** { kinds: { external, internal }, suppliers, history } */
  calibration: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['close', 'success'])

const outcomes = [
  { value: 'passed', label: 'Aprovada', guidance: 'Dentro do erro admissível, sem mexer.' },
  { value: 'adjusted', label: 'Aprovada com ajuste', guidance: 'Ficou dentro do erro depois de ajustar.' },
  { value: 'failed', label: 'Reprovada', guidance: 'Fora do erro admissível. Bloqueia o uso.' },
]
const kinds = computed(() => [{ value: 'external', label: 'Externa' }, { value: 'internal', label: 'Interna' }].filter(kind => props.calibration?.kinds?.[kind.value]))

const form = useForm({
  kind: 'external', outcome: 'passed', calibration_date: laboratoryDate(new Date()), next_calibration_date: '', performed_by: '', supplier_id: '',
  certificate_number: '', range: '', tolerance: '', standards_used: '', measurement_before: '', measurement_after: '', notes: '',
})
const monthsAfter = months => addMonths(form.calibration_date, months)
const isFormValid = computed(() => Boolean(form.calibration_date && form.performed_by && (form.outcome === 'failed' || form.next_calibration_date)))

watch(() => props.show, (show) => {
  if (!show) return
  form.reset()
  form.clearErrors()
  form.calibration_date = laboratoryDate(new Date())
  form.kind = kinds.value[0]?.value ?? 'external'
  form.range = props.item?.range ?? ''
  form.next_calibration_date = monthsAfter(12)
})

const submit = () => {
  if (!isFormValid.value) return

  form.transform(data => ({
    ...data,
    supplier_id: data.kind === 'external' && data.supplier_id ? data.supplier_id : null,
    measurement_after: data.outcome === 'adjusted' ? data.measurement_after : null,
  })).post(route('vap-inventory.calibration.record', props.item.id), {
    preserveScroll: true,
    onSuccess: () => emit('success'),
  })
}
</script>
