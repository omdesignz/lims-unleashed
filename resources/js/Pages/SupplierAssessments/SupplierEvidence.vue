<script setup>
import { computed } from 'vue'

const files = defineModel({ type: Array, required: true })
const props = defineProps({ errors: { type: Object, required: true } })
const error = computed(() => Object.entries(props.errors).find(([key]) => key === 'attachments' || key.startsWith('attachments.'))?.[1])
</script>

<template>
  <div class="ds-field-group min-w-0">
    <label class="ds-field-label block">
      Anexar evidências
      <FileInput multiple accept=".pdf,.png,.jpg,.jpeg" class="mt-2 block w-full min-w-0 text-sm font-normal file:mr-3 file:cursor-pointer file:rounded-md file:border file:border-[var(--pl-line)] file:px-3 file:py-2" @change="files = Array.from($event.target.files)" />
    </label>
    <p class="ds-field-hint">Até cinco documentos privados em PDF, JPG ou PNG, com 10 MB por ficheiro.</p>
    <p v-if="error" class="ds-field-error" role="alert">{{ error }}</p>
  </div>
</template>
