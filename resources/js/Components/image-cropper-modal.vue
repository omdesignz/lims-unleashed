<script setup>
import { ref } from 'vue'
import { Cropper } from 'vue-advanced-cropper'
import 'vue-advanced-cropper/dist/style.css'
import DialogModal from '@/Components/dialog-modal.vue'

defineProps({
  imageSrc: { type: String, required: true },
  imageLabel: { type: String, required: true },
})
const emit = defineEmits(['crop', 'close'])
const cropper = ref(null)
const coordinates = ref(null)
const failed = ref(false)
const fields = { left: 'Esquerda', top: 'Topo', width: 'Largura', height: 'Altura' }

function adjust(key, event) {
  const value = event.target.valueAsNumber
  if (event.target.validity.valid && Number.isFinite(value)) {
    cropper.value.setCoordinates({ [key]: value })
  }
  event.target.value = cropper.value.getResult().coordinates[key]
}

function applyCrop() {
  let src
  // Canvas export can fail when the source server does not allow cross-origin access.
  try {
    src = cropper.value.getResult().canvas?.toDataURL('image/png')
  } catch {
    src = null
  }
  if (src?.startsWith('data:image/png;')) emit('crop', src)
  else failed.value = true
}
</script>

<template>
  <DialogModal show @close="emit('close')">
    <template #title>Recortar imagem</template>
    <template #content>
      <p v-if="failed" role="alert" class="text-[var(--pl-bad)]">
        Não foi possível recortar a imagem. Insira um ficheiro PNG ou JPEG guardado no dispositivo.
      </p>
      <div v-else class="grid grid-cols-1 gap-4">
        <p>Arraste a moldura ou indique a posição e o tamanho em píxeis.</p>
        <div role="img" :aria-label="`Pré-visualização do recorte · ${imageLabel}`">
          <Cropper
            ref="cropper"
            aria-hidden="true"
            :src="imageSrc"
            :debounce="0"
            :transitions="false"
            class="document-crop h-[min(40dvh,24rem)] w-full min-w-0"
            @change="coordinates = $event.coordinates"
            @error="failed = true"
          />
        </div>
        <div v-if="coordinates" class="grid grid-cols-2 gap-3 sm:grid-cols-4">
          <BaseInput
            v-for="(label, key) in fields"
            :key="key"
            :label="label"
            type="number"
            :min="key === 'width' || key === 'height' ? 1 : 0"
            :value="coordinates[key]"
            @change="adjust(key, $event)"
          />
        </div>
        <p v-else role="status">A preparar a imagem…</p>
      </div>
    </template>
    <template #footer>
      <button type="button" class="ds-button ds-button-secondary" @click="emit('close')">Cancelar</button>
      <button type="button" class="ds-button ds-button-primary" :disabled="failed || !coordinates" @click="applyCrop">Aplicar recorte</button>
    </template>
  </DialogModal>
</template>

<style scoped>
.document-crop,
.document-crop :deep(.vue-advanced-cropper__background),
.document-crop :deep(.vue-advanced-cropper__foreground) { background: var(--ink); }
.document-crop :deep(.vue-simple-handler) { background: var(--paper); }
.document-crop :deep(.vue-simple-line) { border-color: var(--paper); transition: none; }
</style>
