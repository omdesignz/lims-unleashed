<script setup>
import ProposalEditor from '@/Components/documents/ProposalEditor.vue'

defineProps(['proposalDate', 'templates', 'units', 'standards', 'customers', 'departments', 'selectedTemplateId', 'source'])
</script>

<template>
  <ProposalEditor v-bind="$props" />
</template>
