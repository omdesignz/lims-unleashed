<script setup>
import Layout from '@/Shared/Layouts/Layout.vue'
import CommercialDocumentForm from '@/Components/documents/CommercialDocumentForm.vue'
import FinancialObservationForm from '@/Components/documents/FinancialObservationForm.vue'

defineOptions({ layout: Layout })
defineProps({ record: { type: Object, required: true } })
</script>

<template>
  <div>
    <FinancialObservationForm v-if="record.invoice_id || record.converted_to_invoice" kind="quote" :record="record" />
    <CommercialDocumentForm v-else :key="record.id" :record="record" />
  </div>
</template>
