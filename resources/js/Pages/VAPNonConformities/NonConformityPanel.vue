<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { Paperclip, X } from '@lucide/vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import DraftGuard from '@/Components/DraftGuard.vue'
import SlideOver from '@/Components/slide-over.vue'
import { useConfirmation } from '@/Composables/useConfirmation'

const props = defineProps({
  title: { type: String, required: true },
  description: String,
  submitLabel: { type: String, required: true },
  processing: Boolean,
  busy: Boolean,
  dirty: Boolean,
  disabled: Boolean,
  danger: Boolean,
  wide: Boolean,
  errors: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['close', 'submit'])
const files = defineModel('files', { type: Array, required: true })
const { decision, confirm } = useConfirmation()
const errorsPanel = ref(null)
const locked = computed(() => props.processing || props.busy)
const fileError = computed(() => {
  if (files.value.length > 10) return 'Anexe até 10 ficheiros por registo.'
  if (files.value.some(file => file.size > 10485760)) return 'Retire os ficheiros com mais de 10 MB.'
  return ''
})
watch(() => Object.values(props.errors).join(), async value => {
  if (value) {
    await nextTick()
    errorsPanel.value?.focus()
  }
})
function close() {
  if (locked.value) return false
  if (!props.dirty) emit('close')
  else confirm({
    title: 'Descartar o rascunho?', description: 'Os dados e ficheiros desta etapa ainda não foram guardados.',
    confirm: 'Descartar', cancel: 'Continuar a editar', variant: 'warning',
  }).then(discard => { if (discard) emit('close') })
  return false
}
function addFiles(event) {
  files.value = [...files.value, ...Array.from(event.target.files || [])]
  event.target.value = ''
}
</script>

<template>
  <SlideOver :title="title" :description="description" :size="wide ? 'wide' : 'narrow'" :disabled="locked" :before-close="close">
    <template #content>
      <ConfirmDialog v-if="decision" v-bind="decision" />
      <DraftGuard :dirty="dirty && !locked" />
      <form id="nc-work-form" class="space-y-5 p-4 sm:p-6" :aria-busy="locked" @submit.prevent="!locked && !disabled && !fileError && emit('submit')">
        <div v-if="Object.keys(errors).length" id="transition-errors" ref="errorsPanel" tabindex="-1" role="alert" class="ds-alert ds-alert-danger">
          <div class="space-y-1">
            <p v-for="error in [...new Set(Object.values(errors))]" :key="error">{{ error }}</p>
          </div>
        </div>
        <div v-else id="transition-errors" class="sr-only"></div>
        <fieldset :disabled="locked" class="min-w-0 space-y-5">
          <slot />
          <div class="space-y-2 border-t border-[var(--pl-line)] pt-4">
            <label class="ds-field-group">
              <span class="ds-field-label">Anexar evidências (opcional)</span>
              <FileInput type="file" multiple :disabled="locked" class="ds-field" @change="addFiles" />
              <span class="ds-field-hint">Até 10 ficheiros de 10 MB cada. Acesso restrito ao dossier.</span>
            </label>
            <p v-if="fileError" class="ds-field-error" role="alert">{{ fileError }}</p>
            <ul v-if="files.length" class="divide-y divide-[var(--pl-line)]">
              <li v-for="(file, i) in files" :key="i" class="flex items-center gap-2 text-sm">
                <Paperclip class="size-4 shrink-0" aria-hidden="true" />
                <span class="min-w-0 flex-1 wrap-anywhere">{{ file.name }}</span>
                <button type="button" class="ds-table-action" :aria-label="'Remover ' + file.name" @click="files = files.filter((_, n) => n !== i)"><X class="size-4" aria-hidden="true" /></button>
              </li>
            </ul>
          </div>
        </fieldset>
        <slot name="result" />
      </form>
    </template>
    <template #action_buttons>
      <div class="flex w-full flex-wrap justify-end gap-2">
        <slot name="progress" />
        <button type="button" class="ds-button ds-button-ghost" :disabled="locked" @click="close">Cancelar</button>
        <button type="submit" form="nc-work-form" class="ds-button" :class="danger ? 'ds-button-danger' : 'ds-button-primary'" :disabled="locked || disabled || !!fileError">
          {{ processing ? 'A guardar…' : submitLabel }}
        </button>
      </div>
    </template>
  </SlideOver>
</template>
