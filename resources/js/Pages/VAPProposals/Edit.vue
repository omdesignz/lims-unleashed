<script setup>
import ProposalEditor from '@/Components/documents/ProposalEditor.vue'

defineProps(['proposalDate', 'templates', 'units', 'standards', 'proposal', 'revision'])
</script>

<template>
  <ProposalEditor v-bind="$props" />
</template>
