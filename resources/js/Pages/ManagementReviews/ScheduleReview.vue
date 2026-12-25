<script setup>
import { useForm } from '@inertiajs/vue3'
import { computed } from 'vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import { reviewErrors } from '@/Support/managementReviews.mjs'
import { laboratoryDate, shiftCalendarDay } from '@/Utils/presentation.mjs'

const props = defineProps({
  review: { type: Object, default: null },
  revision: { type: String, default: null },
  team: { type: Array, default: () => [] },
  labId: { type: Number, required: true },
  source: { type: Object, default: null },
  nextFrom: { type: Object, default: null },
})
const emit = defineEmits(['closed'])
const today = laboratoryDate(new Date())
const plan = props.review || props.nextFrom || {}
const form = useForm({
  review_date: props.review?.review_date ?? shiftCalendarDay(today, 30),
  scope: plan.scope || '', agenda: plan.agenda || '', conducted_by_id: plan.conducted_by_id ?? null,
  participant_ids: (plan.participant_ids || []).filter(id => props.team.some(person => person.id === id)),
  custom: !!props.review?.period_from, period_from: props.review?.period_from || '', period_to: props.review?.period_to || '',
})
const teamError = computed(() => Object.entries(form.errors).find(([key]) => key.startsWith('participant_ids'))?.[1])
function submit() {
  form.clearErrors()
  form.transform(({ custom, period_to, period_from, ...data }) => ({
    ...data, participant_ids: data.participant_ids.filter(id => id !== data.conducted_by_id), context_lab_id: props.labId, period_from: custom ? period_from : null, period_to: custom ? period_to : null,
    ...(props.review ? { status: props.review.status, revision: props.revision } : {}),
  }))
  const options = { preserveScroll: !!props.review, onSuccess: () => emit('closed'), ...reviewErrors(form) }
  if (props.review) form.put(route('management-reviews.update', props.review.id), options)
  else form.post(route('management-reviews.store', props.source ? { source_type: props.source.type, source_id: props.source.id } : {}), options)
}
</script>

<template>
  <FormPanel :form="form" :title="review ? 'Alterar agenda' : 'Agendar revisão'" :description="nextFrom ? 'Nova reunião com a equipa e a agenda anteriores.' : 'As pessoas da equipa com acesso às revisões recebem um aviso.'"
    :save="review ? 'Guardar' : 'Agendar'" size="wide" :general="['revision', 'context_lab_id', 'status', 'request', 'history']" @submit="submit" @closed="emit('closed')">
    <section class="pl-form-section">
      <header><h3>Reunião</h3></header>
      <div class="pl-form-grid">
        <BaseInput v-model="form.scope" label="Âmbito" placeholder="Revisão semestral" :error="form.errors.scope" maxlength="255" />
        <BaseInput v-model="form.review_date" type="date" label="Data da reunião" :error="form.errors.review_date" required />
        <div class="pl-span-2 flex flex-wrap gap-2" role="group" aria-label="Datas rápidas">
          <button v-for="[label, days, months] in [['Hoje', 0, 0], ['Em 2 semanas', 14, 0], ['Em 1 mês', 0, 1], ['Em 6 meses', 0, 6], ['Em 1 ano', 0, 12]]" :key="label" type="button" class="ds-chip" :aria-pressed="form.review_date === shiftCalendarDay(today, days, months)" @click="form.review_date = shiftCalendarDay(today, days, months)">{{ label }}</button>
        </div>
        <RecordSelect v-model="form.conducted_by_id" label="Quem conduz" :records="team.filter(person => person.view)" :error="form.errors.conducted_by_id" />
        <RecordSelect v-model="form.participant_ids" label="Participantes" multiple :records="team.filter(person => person.id !== form.conducted_by_id)" :error="teamError" />
        <BaseTextarea v-model="form.agenda" class="pl-span-2" label="Ordem de trabalhos" :error="form.errors.agenda" :rows="3" maxlength="5000" placeholder="Assuntos que a direcção vai analisar" />
      </div>
    </section>
    <section class="pl-form-section">
      <header><h3>Período de análise</h3></header>
      <div class="grid min-w-0 gap-4">
        <p class="text-sm text-[var(--pl-muted)]">O período começa após a última revisão concluída e termina na data da reunião, até hoje. Na primeira revisão abrange doze meses.</p>
        <label class="flex items-center gap-2 text-sm"><CheckboxInput v-model="form.custom" class="ds-checkbox" /> Definir outro período</label>
        <div v-if="form.custom" class="pl-form-grid">
          <BaseInput v-model="form.period_from" label="Início" type="date" required :error="form.errors.period_from" />
          <BaseInput v-model="form.period_to" label="Fim" type="date" :max="form.review_date" required :error="form.errors.period_to" />
        </div>
      </div>
    </section>
  </FormPanel>
</template>
