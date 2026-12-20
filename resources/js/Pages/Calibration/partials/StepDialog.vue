<script setup>
import { useForm } from '@inertiajs/vue3'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import SlideOver from '@/Components/slide-over.vue'

/** A step that has to say why, or who. */
const props = defineProps({
  title: { type: String, required: true },
  description: { type: String, default: '' },
  field: { type: String, default: 'reason' },
  label: { type: String, required: true },
  action: { type: String, required: true },
  danger: Boolean,
  url: { type: String, required: true },
  revision: { type: Number, required: true },
})
const emit = defineEmits(['close'])
const form = useForm({ [props.field]: '', revision: props.revision })
const submit = () => form.post(props.url, { preserveScroll: true, onSuccess: () => emit('close') })
</script>

<template>
  <SlideOver size="narrow" :title="title" :description="description" :disabled="form.processing" @closed="$emit('close')">
    <template #content>
      <form id="calibration-step" class="grid gap-5 px-6 py-5" @submit.prevent="submit">
        <p v-for="message in Object.entries(form.errors).filter(([key]) => key !== field).map(([, value]) => value)" :key="message" role="alert" class="ds-alert ds-alert-danger">{{ message }}</p>
        <BaseInput v-if="field === 'receiver'" v-model="form[field]" :label="label" :error="form.errors[field]" maxlength="255" required />
        <BaseTextarea v-else v-model="form[field]" :label="label" :rows="5" :error="form.errors[field]" maxlength="1000" required />
      </form>
    </template>
    <template #action_buttons>
      <div class="flex justify-end gap-2">
        <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="$emit('close')">Voltar</button>
        <button type="submit" form="calibration-step" class="ds-button" :class="danger ? 'ds-button-danger' : 'ds-button-primary'" :disabled="form.processing">{{ action }}</button>
      </div>
    </template>
  </SlideOver>
</template>
