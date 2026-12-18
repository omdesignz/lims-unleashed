<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from '@/Components/catalogs/ReferenceCatalogManager.vue'
import Layout from '@/Shared/Layouts/Layout.vue'

defineOptions({ layout: Layout })
const props = defineProps(catalogProps)
</script>

<template>
  <ReferenceCatalogManager v-bind="props" route-prefix="occurrencecategories" route-parameter="category" permission-key="occurrence_categories" title="Categorias de ocorrência" kicker="Sistema de qualidade" description="Classificação controlada para desvios, incidentes, reclamações e não conformidades." entity-label="Categoria de ocorrência" new-entity-label="Nova categoria" name-label="Nome" code-label="Código" description-label="Âmbito da categoria" :supports-name="true" />
</template>
