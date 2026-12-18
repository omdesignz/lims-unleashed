<script setup>
import ProposalEditor from '@/Components/documents/ProposalEditor.vue'

defineProps(['proposalDate', 'templates', 'units', 'standards', 'customers', 'departments', 'selectedTemplateId'])
</script>

<template>
  <ProposalEditor v-bind="$props" />
</template>
