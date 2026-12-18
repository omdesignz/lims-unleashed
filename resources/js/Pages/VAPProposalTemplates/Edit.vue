<script setup>
import Layout from '@/Shared/Layouts/Layout.vue'
import StudioWorkbench from '@/Components/proposal-template/studio-workbench.vue'

defineOptions({ layout: Layout })
const props = defineProps({
  template: { type: Object, required: true },
  variables: Object,
  preview: Object,
  presets: Array,
  studioUpload: Object,
  studioAssets: Array,
})
</script>

<template>
  <StudioWorkbench v-bind="props" />
</template>
