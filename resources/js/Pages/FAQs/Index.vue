<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import KnowledgeRegistry from "@/Pages/FAQs/KnowledgeRegistry.vue";
import Layout from "@/Shared/Layouts/Layout.vue";

defineOptions({ layout: Layout });

const props = defineProps(catalogProps)
</script>

<template>
  <KnowledgeRegistry kind="question" v-bind="props" />
</template>
