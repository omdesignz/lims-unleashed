<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from '@/Components/catalogs/ReferenceCatalogManager.vue'
import Layout from '@/Shared/Layouts/Layout.vue'

defineOptions({ layout: Layout })
const props = defineProps(catalogProps)
</script>

<template>
  <ReferenceCatalogManager v-bind="props" route-prefix="iunits" route-parameter="iunit" permission-key="iunits" title="Unidades de inventário" kicker="Metrologia de existências" description="Unidades padronizadas para recepção, armazenamento, consumo e reconciliação." entity-label="Unidade de inventário" new-entity-label="Nova unidade" code-label="Código" description-label="Definição" :supports-name="false" />
</template>
