<script setup>
import { computed, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import Combobox from '@/Components/combobox.vue'
import SlideOver from '@/Components/slide-over.vue'
import DraftGuard from '@/Components/DraftGuard.vue'
import { dismissStepMessage, severities, triageDeadline } from '@/Support/nonConformity.mjs'
import { laboratoryDate, laboratoryInstant, shiftCalendarDay } from '@/Utils/presentation.mjs'

/** Owner, deadline and priority of an open record, without leaving the list or the dossier. */
const props = defineProps({
  record: { type: Object, required: true },
  team: { type: Array, default: () => [] },
})
const emit = defineEmits(['closed'])

dismissStepMessage(props.record.id)
const today = laboratoryDate(new Date())
const people = computed(() => props.team.map(person => ({ value: person.id, label: person.name })))
const owner = ref(people.value.find(person => person.value === props.record.assigned_to_id) ?? null)
const form = useForm({
  workflow_revision: props.record.workflow_revision,
  assigned_to_id: props.record.assigned_to_id ?? '',
  due_date: triageDeadline(props.record, today),
  severity: props.record.severity,
  status: 'in_progress',
})

const overdue = computed(() => {
  const deadline = laboratoryInstant(form.due_date)
  return deadline && deadline < new Date()
})
const originalDeadline = laboratoryDate(props.record.due_date, true)
watch(() => form.severity, (severity, previous) => {
  if (!originalDeadline && form.due_date === triageDeadline({ severity: previous }, today)) {
    form.due_date = triageDeadline({ severity }, today)
  }
})
function selectDeadline(days) {
  form.due_date = shiftCalendarDay(today, days) + 'T' + (form.due_date?.slice(11, 16) || '18:00')
}

function submit() {
  if (form.processing) return
  form.transform(data => ({ ...data, assigned_to_id: owner.value?.value ?? '', due_date: originalDeadline && data.due_date === originalDeadline ? props.record.due_date : data.due_date }))
    .put(route('vap_non_conformities.triage', props.record.id), {
      preserveScroll: true,
      preserveState: true,
      onSuccess: () => emit('closed'),
      onHttpException: response => {
        form.setError('request', response.status === 409
          ? 'O dossier mudou entretanto. Actualize a página antes de atribuir.'
          : 'Não foi possível atribuir. As escolhas foram mantidas.')
        return false
      },
      onNetworkError: () => { form.setError('request', 'Falha de ligação. As escolhas foram mantidas; tente novamente.'); return false },
    })
}
</script>

<template>
  <SlideOver size="narrow" :title="record.assigned_to_id ? 'Alterar atribuição' : 'Atribuir'" :description="`${record.nc_number} · ${record.title}`" :disabled="form.processing" @closed="$emit('closed')">
    <template #content>
      <DraftGuard :dirty="!form.processing && (form.isDirty || (owner?.value ?? null) !== (record.assigned_to_id ?? null))" />
      <form id="triage-form" class="space-y-6 p-6" @submit.prevent="submit">
        <div class="ds-field-group">
          <Combobox v-model="owner" title-label="Responsável" :options="people" :has-error="Boolean(form.errors.assigned_to_id)" placeholder="Pesquisar no laboratório" />
          <p v-if="form.errors.assigned_to_id" class="ds-field-error" role="alert">{{ form.errors.assigned_to_id }}</p>
        </div>
        <BaseSelect v-model="form.severity" label="Severidade" :error="form.errors.severity">
          <option v-for="(item, key) in severities" :key="key" :value="key">{{ item.label }}</option>
        </BaseSelect>
        <div class="space-y-3">
          <BaseInput v-model="form.due_date" type="datetime-local" label="Prazo de resolução" :error="form.errors.due_date" required />
          <p v-if="overdue" class="text-sm text-[var(--pl-bad)]" role="status">Este prazo já passou. Pode mantê-lo ou escolher outra data.</p>
          <div class="flex flex-wrap gap-2" role="group" aria-label="Prazos rápidos">
            <button v-for="days in [2, 7, 15, 30]" :key="days" type="button" class="ds-chip" :aria-pressed="laboratoryDate(form.due_date) === shiftCalendarDay(today, days)" @click="selectDeadline(days)">{{ days }} dias</button>
          </div>
        </div>
        <label class="flex min-h-11 items-center gap-3 text-sm">
          <CheckboxInput :model-value="form.status === 'in_progress'" @update:model-value="form.status = $event ? 'in_progress' : 'opened'" />
          Passar já para “Em tratamento”
        </label>
        <p v-if="form.errors.request || form.errors.status" class="ds-field-error" role="alert">{{ form.errors.request || form.errors.status }}</p>
      </form>
    </template>
    <template #action_buttons>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" class="ds-button ds-button-ghost" :disabled="form.processing" @click="$emit('closed')">Cancelar</button>
        <button type="submit" form="triage-form" class="ds-button ds-button-primary" :disabled="form.processing || !owner">{{ form.processing ? 'A guardar…' : 'Guardar atribuição' }}</button>
      </div>
    </template>
  </SlideOver>
</template>
