<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from '@/Components/catalogs/ReferenceCatalogManager.vue'
import Layout from '@/Shared/Layouts/Layout.vue'

defineOptions({ layout: Layout })
const props = defineProps(catalogProps)
</script>

<template>
  <ReferenceCatalogManager v-bind="props" route-prefix="collectionreasons" route-parameter="reason" permission-key="collection_reasons" title="Motivos de recolha" kicker="Pré-analítica" description="Vocabulário controlado para justificar recolhas, recolhas adicionais e reamostragens." entity-label="Motivo de recolha" new-entity-label="Novo motivo" name-label="Nome" code-label="Código" description-label="Critério de utilização" :supports-name="true" :supports-department="true" />
</template>
