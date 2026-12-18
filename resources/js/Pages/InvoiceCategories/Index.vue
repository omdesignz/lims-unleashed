<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from '@/Components/catalogs/ReferenceCatalogManager.vue'
import Layout from '@/Shared/Layouts/Layout.vue'

defineOptions({ layout: Layout })
const props = defineProps(catalogProps)
</script>

<template>
  <ReferenceCatalogManager v-bind="props" route-prefix="invoicecategories" route-parameter="category" permission-key="invoice_categories" title="Tipos de factura" kicker="Configuração comercial" description="Classificação controlada para emissão, séries e reporte de documentos fiscais." entity-label="Tipo de factura" new-entity-label="Novo tipo de factura" code-label="Código" description-label="Aplicabilidade" :supports-name="false" />
</template>
