<script setup>
import { defineAsyncComponent, ref } from 'vue'
import { NodeViewWrapper, nodeViewProps } from '@tiptap/vue-3'

const ImageCropperModal = defineAsyncComponent(() => import('@/Components/image-cropper-modal.vue'))
const props = defineProps(nodeViewProps)
const cropping = ref(false)

function applyCrop(src) {
  props.updateAttributes({ src, height: null })
  cropping.value = false
}
</script>

<template>
  <NodeViewWrapper as="span" contenteditable="false" class="inline-block max-w-full align-middle">
    <button
      type="button"
      class="block max-w-full cursor-zoom-in"
      :disabled="!props.editor.isEditable"
      :aria-label="'Recortar ' + (props.node.attrs.alt || props.node.attrs.title || 'imagem')"
      aria-haspopup="dialog"
      @click="cropping = true"
    >
      <img
        :src="props.node.attrs.src"
        :alt="props.node.attrs.alt || ''"
        :title="props.node.attrs.title"
        :width="props.node.attrs.width"
        :height="props.node.attrs.height"
        class="max-w-full"
      />
    </button>
    <ImageCropperModal
      v-if="cropping"
      :image-src="props.node.attrs.src"
      :image-label="props.node.attrs.alt || props.node.attrs.title || 'Imagem do documento'"
      @crop="applyCrop"
      @close="cropping = false"
    />
  </NodeViewWrapper>
</template>
