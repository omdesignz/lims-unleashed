<script setup>
import { computed } from 'vue'
import { Download, Paperclip, X } from '@lucide/vue'
import { useComplaintFiles } from '@/Composables/useComplaintFiles'

const props = defineProps({
  form: { type: Object, default: null }, files: { type: Array, default: () => [] },
  label: { type: String, default: 'Juntar documentos' }, hint: { type: String, default: '' },
})
const selected = computed(() => props.form?.attachment_files || [])
const errors = computed(() => Object.keys(props.form?.errors || {}).filter(field => field.startsWith('attachment_files')))
const { fileError, fileHint } = useComplaintFiles(props.form)
const issue = computed(() => fileError.value || props.form?.errors[errors.value[0]])

function change(list) {
  props.form.attachment_files = list
  if (errors.value.length) props.form.clearErrors(...errors.value)
}
function add(event) {
  change([...selected.value, ...event.target.files])
  event.target.value = ''
}
</script>

<template>
  <div v-if="form || files.length" class="grid min-w-0 gap-2 text-sm">
    <ul v-if="files.length" class="grid gap-1">
      <li v-for="file in files" :key="file.url">
        <a :href="file.url" class="ds-link inline-flex min-h-9 max-w-full items-center gap-2 text-sm wrap-anywhere"><Download class="size-4 shrink-0" aria-hidden="true" />{{ file.name }}</a>
      </li>
    </ul>
    <template v-if="form">
      <label class="ds-field-group min-w-0">
        <span class="ds-field-label">{{ label }}</span>
        <span class="ds-button ds-button-secondary relative min-w-0 cursor-pointer justify-self-start focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-[var(--pl-accent)]" :class="{ 'opacity-60': form.processing }">
          <Paperclip aria-hidden="true" />{{ selected.length ? 'Juntar mais ficheiros' : 'Escolher ficheiros' }}
          <FileInput type="file" class="sr-only" multiple accept=".pdf,.jpeg,.jpg,.png,.webp,.txt,.csv" :disabled="form.processing" @change="add" />
        </span>
        <span class="ds-field-hint">{{ fileHint }} · PDF, JPG, PNG, WebP, TXT ou CSV. {{ hint }}</span>
      </label>
      <p v-if="issue" class="ds-field-error" role="alert">{{ issue }}</p>
      <ul v-if="selected.length" class="grid gap-1">
        <li v-for="(file, index) in selected" :key="index" class="flex items-center gap-2">
          <Paperclip class="size-4 shrink-0" aria-hidden="true" />
          <span class="min-w-0 flex-1 wrap-anywhere">{{ file.name }}</span>
          <button type="button" class="ds-icon-button" :aria-label="'Remover ' + file.name" :disabled="form.processing" @click="change(selected.filter((_, n) => n !== index))"><X aria-hidden="true" /></button>
        </li>
      </ul>
    </template>
  </div>
</template>
