<script setup>
import Layout from '@/Shared/Layouts/Layout.vue'
import CommercialDocumentForm from '@/Components/documents/CommercialDocumentForm.vue'

defineOptions({ layout: Layout })
defineProps({ categories: { type: Array, required: true }, copy: Object })
</script>

<template>
  <CommercialDocumentForm invoice :categories="categories" :copy="copy" />
</template>
