<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from '@/Components/catalogs/ReferenceCatalogManager.vue'
import Layout from '@/Shared/Layouts/Layout.vue'

defineOptions({ layout: Layout })
const props = defineProps(catalogProps)
</script>

<template>
  <ReferenceCatalogManager v-bind="props" route-prefix="transportcategories" route-parameter="category" permission-key="trans_types" title="Tipos de transporte" kicker="Logistica de amostras" description="Modalidades controladas para recolha, expedicao e recepção de amostras." entity-label="Tipo de transporte" new-entity-label="Novo tipo" name-label="Nome" description-label="Condições aplicaveis" :supports-name="true" :supports-code="false" />
</template>
