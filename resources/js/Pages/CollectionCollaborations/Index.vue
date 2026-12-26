<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from '@/Components/catalogs/ReferenceCatalogManager.vue'
import Layout from '@/Shared/Layouts/Layout.vue'

defineOptions({ layout: Layout })
const props = defineProps(catalogProps)
</script>

<template>
  <ReferenceCatalogManager v-bind="props" route-prefix="collectioncollaborations" route-parameter="collaboration" permission-key="collaboration_categories" title="Colaborações de recolha" kicker="Pré-analítica" description="Papéis controlados para equipas e entidades envolvidas na recolha de amostras." entity-label="Colaboração de recolha" new-entity-label="Nova colaboração" name-label="Nome" description-label="Responsabilidade" :supports-name="true" :supports-code="false" />
</template>
