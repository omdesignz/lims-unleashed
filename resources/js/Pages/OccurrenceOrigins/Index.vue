<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from '@/Components/catalogs/ReferenceCatalogManager.vue'
import Layout from '@/Shared/Layouts/Layout.vue'

defineOptions({ layout: Layout })
const props = defineProps(catalogProps)
</script>

<template>
  <ReferenceCatalogManager v-bind="props" route-prefix="occurrenceorigins" route-parameter="category" permission-key="occurrence_origins" title="Origens de ocorrência" kicker="Sistema de qualidade" description="Pontos de origem controlados para análise de causa, tendência e responsabilidade." entity-label="Origem de ocorrência" new-entity-label="Nova origem" name-label="Nome" code-label="Código" description-label="Contexto de origem" :supports-name="true" />
</template>
