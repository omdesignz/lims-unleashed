<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from '@/Components/catalogs/ReferenceCatalogManager.vue'
import Layout from '@/Shared/Layouts/Layout.vue'

defineOptions({ layout: Layout })
const props = defineProps(catalogProps)
</script>

<template>
  <ReferenceCatalogManager v-bind="props" route-prefix="packagingcategories" route-parameter="category" permission-key="packaging_types" title="Tipos de embalagem" kicker="Cadeia de custódia" description="Recipientes e embalagens controlados para recolha, transporte e preservação." entity-label="Tipo de embalagem" new-entity-label="Novo tipo" name-label="Nome" description-label="Condições de utilização" :supports-name="true" :supports-code="false" />
</template>
