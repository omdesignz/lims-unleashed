<script setup>
import { X } from '@lucide/vue'

const source = defineModel({ type: String, default: '' })
defineProps({ label: { type: String, required: true } })
const emit = defineEmits(['change'])
</script>

<template>
  <span class="mt-2 block">
    <span v-if="source?.startsWith('data:image/')" class="flex items-center gap-2 border border-[var(--pl-line)] p-2">
      <img class="size-10 shrink-0 object-contain" :src="source" alt="" />
      <span class="flex-1 text-sm">Imagem incorporada</span>
      <button type="button" :aria-label="`Remover imagem · ${label}`" class="ds-icon-button"
        @click="source = ''; emit('change')"><X aria-hidden="true" /></button>
    </span>
    <BaseInput v-else v-model="source" :aria-label="label" placeholder="Ligação da imagem" autocomplete="off" @change="emit('change')" />
  </span>
</template>
