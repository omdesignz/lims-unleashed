<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from '@/Components/catalogs/ReferenceCatalogManager.vue'
import Layout from '@/Shared/Layouts/Layout.vue'

defineOptions({ layout: Layout })
const props = defineProps(catalogProps)
</script>

<template>
  <ReferenceCatalogManager v-bind="props" route-prefix="collectioncollaborations" route-parameter="collaboration" permission-key="collaboration_categories" title="Colaboracoes de recolha" kicker="Pre-analítica" description="Papeis controlados para equipas e entidades envolvidas na recolha de amostras." entity-label="Colaboracao de recolha" new-entity-label="Nova colaboracao" name-label="Nome" description-label="Responsabilidade" :supports-name="true" :supports-code="false" />
</template>
