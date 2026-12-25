<template>
  <SlideOver v-if="show" size="narrow" title="Registar calibração" :description="item.name" :disabled="form.processing" @closed="emit('close')">
    <template #content>
      <div v-if="!kinds.length" class="space-y-4 p-6 text-sm">
        <p class="pl-banner pl-banner-warn">As calibrações ficam no registo de manutenção, numa categoria com o código CAL_EXT (externa) ou CAL_INT (interna). Nenhuma existe ainda.</p>
        <Link :href="route('vap-maintenance.categories')" class="ds-button ds-button-secondary">Abrir categorias de manutenção</Link>
      </div>
      <form v-else id="calibration-form" class="space-y-6 p-6" @submit.prevent="submit">
        <div v-if="form.hasErrors" role="alert" class="pl-banner pl-banner-bad text-sm">
          <p v-for="(error, key) in form.errors" :key="key">{{ error }}</p>
        </div>
        <fieldset class="min-w-0">
          <legend class="ds-field-label">Resultado</legend>
          <div class="pl-choices mt-2 sm:grid-cols-2">
            <label v-for="outcome in outcomes" :key="outcome.value" class="pl-choice">
              <RadioInput v-model="form.outcome" name="outcome" :value="outcome.value" />
              <span><strong>{{ outcome.label }}</strong><small>{{ outcome.guidance }}</small></span>
            </label>
          </div>
        </fieldset>

        <div class="grid gap-4 sm:grid-cols-2">
          <DateTimePicker v-model="form.calibration_date" label="Data da calibração" required :max="record?.today || laboratoryDate(new Date())" :error="form.errors.calibration_date" />
          <div v-if="approved">
            <DateTimePicker v-model="form.next_calibration_date" label="Válida até" required :min="form.calibration_date" :error="form.errors.next_calibration_date" />
            <div class="mt-2 flex gap-2">
              <button v-for="months in [6, 12, 24]" :key="months" type="button" class="ds-chip" :aria-pressed="form.next_calibration_date === monthsAfter(months)" @click="form.next_calibration_date = monthsAfter(months)">{{ months }} meses</button>
            </div>
          </div>
        </div>
        <p v-if="form.outcome === 'failed'" class="pl-banner pl-banner-bad text-sm">O equipamento fica bloqueado. Avalie o impacto nos resultados e registe a nova calibração antes de autorizar o uso.</p>
        <label v-if="form.outcome === 'adjusted'" class="flex items-start gap-3 text-sm">
          <CheckboxInput v-model="form.as_found_failed" class="ds-checkbox mt-1" />
          <span><strong>Fora da tolerância antes do ajuste</strong><small class="block pl-muted">Requer a avaliação dos resultados anteriores, mesmo com aprovação após o ajuste.</small></span>
        </label>
        <BaseInput v-if="reviewImpact" v-model="form.affected_from" type="date" label="Avaliar resultados desde" :max="form.calibration_date" :error="form.errors.affected_from" />
        <p v-else-if="form.outcome === 'pending'" class="pl-banner text-sm">O equipamento ficará fora de uso e as datas anteriores serão preservadas. Registe a decisão nesta intervenção quando receber o certificado.</p>
        <p v-else class="text-sm pl-muted">A aprovação da calibração é seguida de uma verificação e da autorização de uso.</p>

        <div class="grid gap-4 sm:grid-cols-2">
          <BaseSelect v-model="form.kind" label="Tipo" required :error="form.errors.kind">
            <option v-for="kind in kinds" :key="kind.value" :value="kind.value">{{ kind.label }}</option>
          </BaseSelect>
          <BaseInput v-model="form.performed_by" label="Executada por" required maxlength="255" :error="form.errors.performed_by" />
          <BaseSelect v-if="form.kind === 'external'" v-model="form.supplier_id" label="Prestador" :error="form.errors.supplier_id">
            <option value="">Sem fornecedor registado</option>
            <option v-for="supplier in calibration.suppliers" :key="supplier.id" :value="supplier.id">{{ supplier.name }}</option>
          </BaseSelect>
          <SupplierNotice :supplier="provider" scope="calibration" class="sm:col-span-2" editing />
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
        <CalibrationReferencePicker v-if="record?.can?.references" v-model="form.reference_ids" :date="form.calibration_date" title="Padrões do laboratório" :error="form.errors.reference_ids" />
        <BaseTextarea v-model="form.standards_used" :label="record?.can?.references ? 'Outras referências do certificado' : 'Padrões usados'" :rows="2" :error="form.errors.standards_used" />
        <BaseTextarea v-model="form.notes" label="Observações" :rows="2" :error="form.errors.notes" />
        <AuditEvidenceFiles v-model="form.attachment_files" :form="form" :disabled="form.processing" />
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
import SupplierNotice from '@/Components/vap-inventory/SupplierNotice.vue'
import { computed, watch } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import CheckboxInput from '@/Components/base/CheckboxInput.vue'
import CalibrationReferencePicker from '@/Components/CalibrationReferencePicker.vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import DateTimePicker from '@/Components/base/DateTimePicker.vue'
import RadioInput from '@/Components/base/RadioInput.vue'
import SlideOver from '@/Components/slide-over.vue'
import AuditEvidenceFiles from '@/Pages/QMS/partials/AuditEvidenceFiles.vue'
import { addMonths } from '@/Support/inventory.mjs'
import { impactStart } from '@/Support/equipment.mjs'
import { laboratoryDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  show: Boolean,
  record: { type: Object, default: null },
  item: { type: Object, default: () => ({}) },
  /** { kinds: { external, internal }, suppliers, history } */
  calibration: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['close', 'success'])

const outcomes = [
  { value: 'passed', label: 'Aprovada', guidance: 'Dentro do limite, sem ajuste.' },
  { value: 'adjusted', label: 'Aprovada com ajuste', guidance: 'Dentro do limite após o ajuste.' },
  { value: 'failed', label: 'Reprovada', guidance: 'Fora do limite. Bloqueia o uso.' },
  { value: 'pending', label: 'Pendente', guidance: 'Falta a decisão ou o certificado.' },
]
const kinds = computed(() => [{ value: 'external', label: 'Externa' }, { value: 'internal', label: 'Interna' }].filter(kind => props.calibration?.kinds?.[kind.value]))

const form = useForm({
  revision: '', context_lab_id: null, attachment_files: [], affected_from: '', as_found_failed: false,
  kind: 'external', outcome: 'passed', calibration_date: laboratoryDate(new Date()), next_calibration_date: '', performed_by: '', supplier_id: '',
  certificate_number: '', range: '', tolerance: '', standards_used: '', reference_ids: [], measurement_before: '', measurement_after: '', notes: '',
})
const monthsAfter = months => addMonths(form.calibration_date, months)
const approved = computed(() => ['passed', 'adjusted'].includes(form.outcome))
const reviewImpact = computed(() => form.outcome === 'failed' || (form.outcome === 'adjusted' && form.as_found_failed))
const provider = computed(() => form.kind === 'external' && props.calibration.suppliers.find(item => item.id === Number(form.supplier_id)) || null)
const isFormValid = computed(() => Boolean(!provider.value?.qualification?.blocked.calibration && form.calibration_date && form.performed_by && (!approved.value || form.next_calibration_date)))

watch(() => form.calibration_date, (date, old) => {
  if (!date) return
  const interval = old && [6, 12, 24].find(months => form.next_calibration_date === addMonths(old, months))
  if (interval) form.next_calibration_date = monthsAfter(interval)
  if (form.affected_from > date) form.affected_from = ''
})

watch(() => props.show, (show) => {
  if (!show) return
  form.reset()
  form.clearErrors()
  form.revision = props.record?.revision ?? ''
  form.context_lab_id = props.record?.context_lab_id ?? props.item.lab_id
  form.affected_from = impactStart(props.record, props.item)
  form.calibration_date = props.record?.today ?? laboratoryDate(new Date())
  form.kind = kinds.value[0]?.value ?? 'external'
  form.range = props.item?.range ?? ''
  form.next_calibration_date = monthsAfter(12)
})

const submit = () => {
  if (!isFormValid.value) return

  form.transform(data => ({
    ...data,
    ...(data.revision ? {} : { revision: undefined }),
    affected_from: reviewImpact.value ? data.affected_from : null,
    as_found_failed: data.outcome === 'adjusted' && data.as_found_failed,
    next_calibration_date: approved.value ? data.next_calibration_date : null,
    supplier_id: data.kind === 'external' && data.supplier_id ? data.supplier_id : null,
    measurement_after: data.outcome === 'adjusted' ? data.measurement_after : null,
  })).post(route('vap-inventory.calibration.record', props.item.id), {
    preserveScroll: true,
    onSuccess: () => emit('success'),
  })
}
</script>
