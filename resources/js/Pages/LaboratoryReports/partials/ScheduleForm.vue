<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'

/** Sets up, or changes, a report that arrives by e-mail when each period ends. */
const props = defineProps({
  labId: { type: Number, required: true },
  reports: { type: Array, required: true },
  customers: { type: Array, default: () => [] },
  people: { type: Array, required: true },
  frequencies: { type: Array, required: true },
  schedule: { type: Object, default: () => ({}) },
  userId: { type: Number, required: true },
})
const emit = defineEmits(['closed'])
const form = useForm({
  report: props.schedule.report ?? props.reports[0]?.key ?? null,
  customer_id: props.schedule.customer?.id ?? null,
  frequency: props.schedule.frequency ?? 'monthly',
  recipient_ids: props.schedule.recipients?.map(person => person.id) ?? [props.userId],
})
const needsCustomer = computed(() => props.reports.find(report => report.key === form.report)?.needs_customer)

function submit() {
  const options = { preserveScroll: true, onSuccess: () => emit('closed') }
  form.transform(data => ({ ...data, context_lab_id: props.labId }))
  if (props.schedule.id) form.put(route('laboratory-reports.schedules.update', props.schedule.id), options)
  else form.post(route('laboratory-reports.schedules.store'), options)
}
</script>

<template>
  <FormPanel :form="form" title="Receber por e-mail" description="O PDF chega quando o período termina." :save="schedule.id ? 'Guardar' : 'Passar a receber'" :general="['context_lab_id']" @submit="submit" @closed="emit('closed')">
    <BaseSelect v-model="form.report" label="Relatório" :options="reports.map(report => ({ value: report.key, label: report.title }))" :error="form.errors.report" required />
    <RecordSelect v-if="needsCustomer" v-model="form.customer_id" label="Cliente" :records="customers" :error="form.errors.customer_id" />
    <BaseSelect v-model="form.frequency" label="Quando" :options="frequencies" :error="form.errors.frequency" required />
    <div>
      <RecordSelect v-model="form.recipient_ids" label="Quem recebe" multiple :records="people" :error="form.errors.recipient_ids" />
      <p class="mt-2 text-sm text-[var(--pl-muted)]">Só pessoas do laboratório que possam abrir este relatório.</p>
    </div>
  </FormPanel>
</template>
