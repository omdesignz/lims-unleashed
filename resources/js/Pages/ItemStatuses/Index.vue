<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from '@/Components/catalogs/ReferenceCatalogManager.vue'
import Layout from '@/Shared/Layouts/Layout.vue'

defineOptions({ layout: Layout })
const props = defineProps(catalogProps)
</script>

<template>
  <ReferenceCatalogManager v-bind="props" route-prefix="itemstatuses" route-parameter="status" permission-key="item_statuses" title="Estados de inventário" kicker="Controlo de existências" description="Estados normalizados para disponibilidade, quarentena e utilização de itens." entity-label="Estado de inventário" new-entity-label="Novo estado" name-label="Nome" description-label="Significado operacional" :supports-name="true" :supports-code="false" />
</template>
