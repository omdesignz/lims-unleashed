<script setup>
import TradeCertificateRegister from "@/Components/certificates/TradeCertificateRegister.vue";
import Layout from "@/Shared/Layouts/Layout.vue";

defineOptions({ layout: Layout });

const props = defineProps({
  record: { type: Object, default: () => ({ data: [], meta: {} }) },
  fields: { type: Array, default: () => [] },
  model: String,
  query: { type: [Object, Array], default: () => ({}) },
});
</script>

<template>
  <TradeCertificateRegister v-bind="props" kind="import" />
</template>
