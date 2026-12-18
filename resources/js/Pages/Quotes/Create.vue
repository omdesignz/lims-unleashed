<script setup>
import Layout from '@/Shared/Layouts/Layout.vue'
import CommercialDocumentForm from '@/Components/documents/CommercialDocumentForm.vue'

defineOptions({ layout: Layout })
defineProps({ copy: Object })
</script>

<template>
  <CommercialDocumentForm :copy="copy" />
</template>
