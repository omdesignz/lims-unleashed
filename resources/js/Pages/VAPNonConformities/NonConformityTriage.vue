<script setup>
import { computed, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import Combobox from '@/Components/combobox.vue'
import SlideOver from '@/Components/slide-over.vue'
import { severities } from '@/Support/nonConformity.mjs'
import { laboratoryDate, shiftCalendarDay } from '@/Utils/presentation.mjs'

/** Owner, deadline and priority of an open record, without leaving the list or the dossier. */
const props = defineProps({
  record: { type: Object, required: true },
  team: { type: Array, default: () => [] },
})
const emit = defineEmits(['closed'])

const today = laboratoryDate(new Date())
// A critical deviation is answered in days, a minor one in weeks.
const suggested = { critical: 2, high: 7, medium: 15, low: 30 }
const people = computed(() => props.team.map(person => ({ value: person.id, label: person.name })))
const owner = ref(people.value.find(person => person.value === props.record.assigned_to_id) ?? null)
const form = useForm({
  workflow_revision: props.record.workflow_revision,
  assigned_to_id: props.record.assigned_to_id ?? '',
  // An expired deadline is replaced, not kept.
  due_date: laboratoryDate(props.record.due_date) >= today ? laboratoryDate(props.record.due_date) : shiftCalendarDay(today, suggested[props.record.severity]),
  severity: props.record.severity,
  status: 'in_progress',
})

function submit() {
  if (form.processing) return
  form.transform(data => ({ ...data, assigned_to_id: owner.value?.value ?? '', due_date: data.due_date ? `${data.due_date} 18:00:00` : '' }))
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
      <form id="triage-form" class="space-y-6 p-6" @submit.prevent="submit">
        <div class="ds-field-group">
          <Combobox v-model="owner" title-label="Responsável" :options="people" :has-error="Boolean(form.errors.assigned_to_id)" placeholder="Pesquisar no laboratório" />
          <p v-if="form.errors.assigned_to_id" class="ds-field-error" role="alert">{{ form.errors.assigned_to_id }}</p>
        </div>
        <BaseSelect v-model="form.severity" label="Severidade" :error="form.errors.severity">
          <option v-for="(item, key) in severities" :key="key" :value="key">{{ item.label }}</option>
        </BaseSelect>
        <div class="space-y-3">
          <BaseInput v-model="form.due_date" type="date" label="Prazo de resolução" :min="today" :error="form.errors.due_date" required />
          <div class="flex flex-wrap gap-2" role="group" aria-label="Prazos rápidos">
            <button v-for="days in [2, 7, 15, 30]" :key="days" type="button" class="ds-chip" :aria-pressed="form.due_date === shiftCalendarDay(today, days)" @click="form.due_date = shiftCalendarDay(today, days)">{{ days }} dias</button>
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
