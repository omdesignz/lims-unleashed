<script setup>
import { computed, nextTick, ref, useId, watch } from 'vue'
import SlideOver from '@/Components/slide-over.vue'

/**
 * A form in a side panel. Closing it with changes in hand asks first, in the footer, where
 * the answer is one key away; what the server says about the record as a whole is read out
 * above the fields.
 */
const props = defineProps({
  form: { type: Object, required: true },
  title: { type: String, required: true },
  description: { type: String, default: '' },
  size: { type: String, default: 'narrow' },
  save: { type: String, default: 'Guardar' },
  // Errors that belong to no field on the form.
  general: { type: Array, default: () => ['revision', 'context_lab_id', 'history'] },
})
const emit = defineEmits(['submit', 'closed'])

const id = useId()
const asking = ref(false)
const keep = ref(null)
const cancel = ref(null)
const alert = ref(null)
const messages = computed(() => props.general.map(key => props.form.errors[key]).filter(Boolean))

function beforeClose() {
  if (props.form.processing) return false
  if (!props.form.isDirty || asking.value) return true
  asking.value = true
  nextTick(() => keep.value?.focus())
  return false
}
function resume() {
  asking.value = false
  nextTick(() => cancel.value?.focus())
}
function submit() {
  if (!props.form.processing && !asking.value) emit('submit')
}
watch(messages, found => found.length && nextTick(() => alert.value?.focus()))
</script>

<template>
  <SlideOver :title="title" :description="description" :size="size" :disabled="form.processing" :before-close="beforeClose" @closed="$emit('closed')">
    <template #content>
      <form :id="id" :inert="asking" class="grid gap-6 px-6 py-5" @submit.prevent="submit">
        <div v-if="messages.length" ref="alert" role="alert" tabindex="-1" class="pl-banner pl-banner-bad text-sm"><p v-for="message in messages" :key="message">{{ message }}</p></div>
        <slot />
      </form>
    </template>
    <template #action_buttons>
      <div v-if="asking" class="flex flex-wrap items-center justify-end gap-2">
        <strong :id="`${id}-question`" role="alert" class="mr-auto text-sm">Descartar as alterações?</strong>
        <button ref="keep" type="button" class="ds-button ds-button-secondary" :aria-describedby="`${id}-question`" @click="resume">Continuar a editar</button>
        <button type="button" class="ds-button ds-button-danger" @click="$emit('closed')">Descartar</button>
      </div>
      <div v-else class="flex flex-wrap items-center gap-2">
        <slot name="extra" />
        <span class="ml-auto flex flex-wrap gap-2">
          <button ref="cancel" type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="beforeClose() && $emit('closed')">Cancelar</button>
          <button type="submit" :form="id" class="ds-button ds-button-primary" :disabled="form.processing">{{ form.processing ? 'A guardar…' : save }}</button>
        </span>
      </div>
    </template>
  </SlideOver>
</template>
