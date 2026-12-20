<script setup>
import { computed, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import Combobox from '@/Components/combobox.vue'
import SlideOver from '@/Components/slide-over.vue'
import { laboratoryDate, shiftCalendarDay } from '@/Utils/presentation.mjs'

/** Books a review, or changes when it happens and who runs it. */
const props = defineProps({
  review: { type: Object, default: null },
  revision: { type: String, default: null },
  team: { type: Array, default: () => [] },
})
const emit = defineEmits(['closed'])

const today = laboratoryDate(new Date())
const people = computed(() => props.team.map(({ id, name }) => ({ value: id, label: name })))
const conductor = ref(people.value.find(({ value }) => value === props.review?.conducted_by_id) ?? null)
const form = useForm({
  review_date: props.review?.review_date ?? shiftCalendarDay(today, 30),
  scope: props.review?.scope ?? '',
})

function submit() {
  if (form.processing) return
  const options = {
    preserveScroll: true,
    onSuccess: () => emit('closed'),
    onHttpException: () => { form.setError('request', 'Não foi possível guardar. Actualize a página e verifique a autorização.'); return false },
    onNetworkError: () => { form.setError('request', 'Falha de ligação. O que escreveu foi mantido; tente novamente.'); return false },
  }
  form.clearErrors()
  if (!props.review) {
    form.transform(data => ({ ...data, conducted_by_id: conductor.value?.value ?? null })).post(route('management-reviews.store'), options)
    return
  }
  const { status, summary, decisions, risks_and_opportunities, improvements, approved_by_id } = props.review
  form.transform(data => ({ status, summary, decisions, risks_and_opportunities, improvements, approved_by_id, ...data, conducted_by_id: conductor.value?.value ?? null, revision: props.revision }))
    .put(route('management-reviews.update', props.review.id), options)
}
</script>

<template>
  <SlideOver size="narrow" :title="review ? 'Alterar agenda' : 'Agendar revisão'" :description="review ? review.reference : 'Quem conduz recebe um aviso.'" :disabled="form.processing" @closed="$emit('closed')">
    <template #content>
      <form id="schedule-review" class="space-y-6 p-6" @submit.prevent="submit">
        <p v-if="form.errors.request || form.errors.revision" role="alert" class="ds-alert ds-alert-danger">{{ form.errors.request || form.errors.revision }}</p>
        <div class="space-y-3">
          <BaseInput v-model="form.review_date" type="date" label="Data" :error="form.errors.review_date" required />
          <div class="flex flex-wrap gap-2" role="group" aria-label="Datas rápidas">
            <button v-for="[label, days, months] in [['Em 2 semanas', 14, 0], ['Em 1 mês', 0, 1], ['Em 6 meses', 0, 6], ['Em 1 ano', 0, 12]]" :key="label" type="button" class="ds-chip" :aria-pressed="form.review_date === shiftCalendarDay(today, days, months)" @click="form.review_date = shiftCalendarDay(today, days, months)">{{ label }}</button>
          </div>
        </div>
        <BaseInput v-model="form.scope" label="Âmbito" placeholder="Revisão anual 2027" :error="form.errors.scope" maxlength="255" />
        <div class="ds-field-group">
          <Combobox v-model="conductor" title-label="Quem conduz" :options="people" :has-error="Boolean(form.errors.conducted_by_id)" placeholder="Pesquisar no laboratório" />
          <p v-if="form.errors.conducted_by_id" class="ds-field-error" role="alert">{{ form.errors.conducted_by_id }}</p>
        </div>
      </form>
    </template>
    <template #action_buttons>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" class="ds-button ds-button-ghost" :disabled="form.processing" @click="$emit('closed')">Cancelar</button>
        <button type="submit" form="schedule-review" class="ds-button ds-button-primary" :disabled="form.processing || !form.review_date">{{ form.processing ? 'A guardar…' : review ? 'Guardar' : 'Agendar' }}</button>
      </div>
    </template>
  </SlideOver>
</template>
