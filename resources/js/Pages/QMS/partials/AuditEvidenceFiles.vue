<script setup>
import { computed, watch } from 'vue'
import { Paperclip, X } from '@lucide/vue'
import { auditEvidenceError } from '@/Support/audits.mjs'

const props = defineProps({
  form: { type: Object, required: true },
  existing: { type: Array, default: () => [] },
  disabled: Boolean,
})
const files = defineModel({ type: Array, required: true })
const errorKeys = computed(() => Object.keys(props.form.errors).filter(key => key.startsWith('attachment_files')))
watch(files, () => {
  if (errorKeys.value.length) props.form.clearErrors(...errorKeys.value)
})
const messages = computed(() => {
  const local = auditEvidenceError(files.value)
  return local ? [local] : errorKeys.value.map(key => props.form.errors[key])
})
function add(event) {
  files.value = [...files.value, ...Array.from(event.target.files || [])]
  event.target.value = ''
}
</script>

<template>
  <div class="grid gap-2 text-sm">
    <label class="ds-field-group">
      <span class="ds-field-label">Documentos de suporte</span>
      <FileInput type="file" multiple accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.csv,.txt" class="ds-field" :disabled="disabled" @change="add" />
      <span class="ds-field-hint">Até 10 ficheiros por envio, com 10 MB cada. Os documentos ficam associados ao registo.</span>
    </label>
    <p v-for="(message, index) in messages" :key="index" class="ds-field-error" role="alert">{{ message }}</p>
    <ul v-if="existing.length || files.length" class="grid gap-1">
      <li v-for="file in existing" :key="file.id"><a :href="file.url" class="ds-link wrap-anywhere">{{ file.name }}</a></li>
      <li v-for="(file, index) in files" :key="'file-' + index" class="flex items-center gap-2">
        <Paperclip aria-hidden="true" class="size-4 shrink-0" />
        <span class="min-w-0 flex-1 wrap-anywhere">{{ file.name }}</span>
        <button type="button" class="ds-icon-button" :aria-label="'Remover ' + file.name" :disabled="disabled" @click="files = files.filter((_, n) => n !== index)"><X aria-hidden="true" /></button>
      </li>
    </ul>
  </div>
</template>
