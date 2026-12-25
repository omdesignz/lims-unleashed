<script setup>
import { computed, nextTick, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { ChevronDown, Gauge } from '@lucide/vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { usePermission } from '@/Composables/usePermissions'
import { assessReading, band, channels, configured, instrumentOption, limitKeys, measurementIssue, originalAssessment, place, readingValues } from '@/Support/environment.mjs'
import { formatDate, formatQuantity } from '@/Utils/presentation.mjs'
import InstrumentPicker from './InstrumentPicker.vue'
import LimitFields from './LimitFields.vue'

const props = defineProps({
  round: { type: Object, default: null },
  record: { type: Object, default: null },
  point: { type: Object, default: null },
  seed: { type: Object, default: null },
  source: { type: Object, default: null },
  plans: { type: Array, default: () => [] },
  areas: { type: Array, default: () => [] },
  contextLabId: { type: Number, required: true },
})
const emit = defineEmits(['closed', 'saved', 'skip'])
const { hasPermission } = usePermission()
const record = props.record
const repeat = props.source
const locked = Boolean(record?.plan_id || repeat)
const available = computed(() => props.plans.filter(item => item.active))
const selected = ref(props.point)
const knownAreas = computed(() => props.areas.filter(item => !item.plan_id))
const limits = ref(null)
const initial = props.point ?? repeat ?? props.seed
const form = useForm({
  ...readingValues(record, repeat?.confirmation_limits ?? props.point?.limits ?? repeat ?? props.seed?.limits),
  area: record?.area ?? initial?.area ?? '', location: record?.location ?? initial?.location ?? '',
  instrument: instrumentOption(props.point?.equipment),
  revision: record?.revision, reason: '', context_lab_id: props.contextLabId,
})
const round = props.round
const title = round ? place(props.point) : record ? 'Corrigir leitura' : repeat ? 'Nova leitura de confirmação' : 'Registar leitura'
const description = computed(() => round ? 'Ronda · ' + round.position + ' de ' + (round.position + round.remaining.length) + ' · Prevista para ' + formatDate(props.point.due_at, true)
  : record ? place(record) + ' · ' + formatDate(record.recorded_at, true)
  : repeat ? place(repeat) + ' · Desvio AMB-' + repeat.id : 'Introduza os valores lidos no instrumento, com até duas casas decimais.')
const verdict = computed(() => assessReading(form))
const saveLabel = computed(() => {
  if (record) return 'Guardar correcção'
  if (!round) return 'Registar leitura'
  if (verdict.value.status === 'critical') return 'Guardar e ver desvio'
  return round.remaining.length ? 'Guardar e continuar' : 'Guardar e terminar'
})
const original = computed(() => originalAssessment(form, repeat))
const needsAnotherReading = computed(() => verdict.value.status === 'within_limits' && original.value?.status === 'critical')
function hint(field) {
  if (!configured(form, field)) return ''
  const applied = band(form, field)
  if (repeat && selected.value && !configured(selected.value.limits, field)) return 'Limite de origem · ' + applied
  if (configured(repeat, field) && band(repeat, field) !== applied) return 'Plano · ' + applied + ' / Origem · ' + band(repeat, field)
  return applied
}
const measured = computed(() => channels.some(({ value }) => String(form[value] ?? '').trim() !== ''))
const fixed = computed(() => Boolean(selected.value || locked))
const fields = computed(() => fixed.value ? channels.filter(field => configured(form, field) || form[field.value] !== '') : channels)
const labels = { critical: 'Fora dos limites', within_limits: 'Dentro dos limites', pending: 'Sem avaliação completa' }
const general = computed(() => Object.keys(form.errors).filter(key => ['revision', 'round_due_at', 'context_lab_id', 'history', 'plan_id', 'plan_revision',
  'equipment_revision', 'follow_up_id', 'follow_up_revision'].includes(key) || (fixed.value && (key === 'equipment_id' || key === 'area' || key === 'location' || limitKeys.includes(key)))))
function choose(id) {
  const point = available.value.find(row => row.id === Number(id)) ?? null
  selected.value = point
  Object.assign(form, readingValues(null, point?.limits), {
    area: point?.area ?? '', location: point?.location ?? '', instrument: instrumentOption(point?.equipment),
  })
  form.clearErrors()
}
function submit() {
  form.clearErrors()
  if (!record && selected.value?.equipment_required && !form.instrument?.ready) {
    return form.setError('equipment_id', 'Confirme o equipamento do plano antes de registar.')
  }
  if (!record && form.instrument && !form.instrument.ready) return form.setError('equipment_id', 'Escolha um instrumento disponível.')
  if (!measured.value) return form.setError(fields.value[0]?.value || 'temperature_c', 'Introduza pelo menos uma medição.')
  form.transform(({ instrument, ...data }) => ({
    ...data,
    ...(record?.plan_id ? { plan_id: record.plan_id } : {}),
    ...(!record && selected.value ? { plan_id: selected.value.id, plan_revision: selected.value.revision } : {}),
    ...(!record && instrument ? { equipment_id: instrument.value, equipment_revision: instrument.revision } : {}),
    ...(round ? { round_due_at: props.point.due_at } : {}),
    ...(repeat ? { follow_up_id: repeat.id, follow_up_revision: repeat.work_revision } : {}),
  }))
  const options = {
    preserveScroll: true,
    onSuccess: page => emit('saved', page),
    onError: async errors => {
      if (limits.value && limitKeys.some(key => errors[key])) limits.value.open = true
      await nextTick()
      document.querySelector('[role="dialog"] [aria-invalid="true"]')?.focus()
    },
  }
  if (record) form.put(route('environmental-conditions.update', record.id), options)
  else form.post(route('environmental-conditions.store'), options)
}
</script>

<template>
  <FormPanel :form="form" :title="title" :description="description" :general="general" :save="saveLabel"
    @submit="submit" @closed="emit('closed')">
    <BaseSelect v-if="!record && !repeat && !round && available.length" :model-value="selected?.id || 'manual'" label="Ponto de monitorização" @update:model-value="choose">
      <option v-for="plan in available" :key="plan.id" :value="plan.id" :disabled="Boolean(measurementIssue(plan))">{{ [place(plan), measurementIssue(plan)].filter(Boolean).join(' · ') }}</option>
      <option value="manual">Leitura pontual sem plano</option>
    </BaseSelect>
    <div v-if="selected" class="grid min-w-0 gap-2 border-l-2 border-[var(--pl-accent-text)] pl-3 text-sm">
      <span v-if="round" class="text-sm pl-muted">Cada leitura é guardada em separado. Um desvio interrompe a ronda para avaliação.</span>
      <div class="flex flex-wrap items-center justify-between gap-1">
        <span class="font-medium">Plano · Versão {{ selected.version }}</span>
        <button v-if="round?.remaining.length" type="button" class="ds-table-action" :disabled="form.processing || form.isDirty" @click="emit('skip')">Saltar ponto</button>
      </div>
      <p v-if="selected.instructions" class="whitespace-pre-line wrap-anywhere">{{ selected.instructions }}</p>
      <div v-if="selected.equipment_required" class="flex flex-wrap items-center gap-2">
        <Gauge aria-hidden="true" class="size-4" />
        <span>{{ form.instrument?.label || 'Equipamento definido no plano' }}</span>
        <StatusChip v-if="form.instrument" :tone="form.instrument.ready ? 'ok' : 'bad'">{{ form.instrument.optionDetail }}</StatusChip>
      </div>
      <p v-if="selected.equipment_required && !form.instrument?.ready" class="ds-field-error">É necessário acesso a um instrumento disponível. Peça a revisão do plano ou da ficha do equipamento.</p>
    </div>
    <div v-if="!fixed" class="grid gap-4 sm:grid-cols-2">
      <BaseInput id="condition_area" v-model="form.area" label="Área" list="known-areas" autocomplete="off" required maxlength="255" :error="form.errors.area" />
      <BaseInput v-model="form.location" label="Localização" maxlength="255" :error="form.errors.location" />
      <datalist id="known-areas"><option v-for="area in knownAreas" :key="area.area" :value="area.area">{{ area.location }}</option></datalist>
    </div>
    <InstrumentPicker v-if="!record && !selected?.equipment_required && hasPermission('view_iequipments')" v-model="form.instrument"
      :error="form.errors.equipment_id" :disabled="form.processing" @update:model-value="form.clearErrors('equipment_id')" />
    <p v-if="record?.equipment_snapshot" class="text-sm pl-muted">Instrumento · {{ record.equipment_snapshot.name }}</p>
    <BaseInput id="recorded_at" v-model="form.recorded_at" type="datetime-local" label="Data e hora de Luanda"
      :disabled="Boolean(record?.time_locked)" :error="form.errors.recorded_at" required />
    <div class="grid min-w-0 gap-4 sm:grid-cols-2">
      <BaseInput v-for="field in fields" :id="field.value" :key="field.key" v-model="form[field.value]" inputmode="decimal" autocomplete="off"
        :label="field.label + ' (' + field.unit + ')'" :required="configured(form, field)" :error="form.errors[field.value]"
        :hint="hint(field)" />
    </div>
    <div v-if="measured" class="pl-banner items-start" :class="needsAnotherReading ? 'pl-banner-warn' : { critical: 'pl-banner-bad', within_limits: 'pl-banner-ok' }[verdict.status]" role="status">
      <div class="space-y-1 text-sm">
        <p class="font-semibold">{{ needsAnotherReading ? 'Dentro do plano actual, fora dos limites de origem' : labels[verdict.status] }}</p>
        <p v-for="breach in verdict.breaches" :key="breach.label">{{ breach.label }} {{ formatQuantity(breach.distance) }} {{ breach.unit }} {{ breach.where === 'above' ? 'acima do máximo' : 'abaixo do mínimo' }} ({{ formatQuantity(breach.limit) }} {{ breach.unit }}).</p>
        <p v-if="needsAnotherReading">A leitura ficará no registo. O desvio original continuará em aberto até uma medição cumprir ambos os critérios.</p>
        <p v-if="verdict.status === 'pending'">Faltam medições ou limites para concluir a avaliação.</p>
        <p v-if="verdict.status === 'critical'">Ao guardar, o desvio fica em aberto para contenção e avaliação do impacto.</p>
      </div>
    </div>
    <details v-if="!fixed" ref="limits" class="group border-y border-[var(--pl-line)] pb-2">
      <summary class="flex min-h-12 cursor-pointer list-none items-center justify-between gap-2 text-sm font-medium">
        Limites de controlo <ChevronDown class="size-4 group-open:rotate-180" aria-hidden="true" />
      </summary>
      <LimitFields :form="form" />
    </details>
    <BaseTextarea v-model="form.notes" label="Observações" maxlength="5000" :rows="2" :error="form.errors.notes" />
    <BaseTextarea v-if="record" v-model="form.reason" label="Motivo da correcção" required maxlength="1000" :error="form.errors.reason" />
  </FormPanel>
</template>
