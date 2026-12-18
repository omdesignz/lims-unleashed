<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from '@/Components/catalogs/ReferenceCatalogManager.vue'
import Layout from '@/Shared/Layouts/Layout.vue'

defineOptions({ layout: Layout })
const props = defineProps(catalogProps)
</script>

<template>
  <ReferenceCatalogManager v-bind="props" route-prefix="collectionendresults" route-parameter="endresult" permission-key="collection_end_results" title="Resultados de recolha" kicker="Pre-analítica" description="Desfechos controlados para documentar a conclusão de cada recolha." entity-label="Resultado de recolha" new-entity-label="Novo resultado" name-label="Nome" description-label="Critério de aplicação" :supports-name="true" :supports-code="false" />
</template>
