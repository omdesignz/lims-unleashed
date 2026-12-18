<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from '@/Components/catalogs/ReferenceCatalogManager.vue'
import Layout from '@/Shared/Layouts/Layout.vue'

defineOptions({ layout: Layout })
const props = defineProps(catalogProps)
</script>

<template>
  <ReferenceCatalogManager v-bind="props" route-prefix="paymentcategories" route-parameter="category" permission-key="payment_categories" title="Categorias de pagamento" kicker="Controlo financeiro" description="Meios de liquidação normalizados para pagamentos recebidos e reconciliação comercial." entity-label="Categoria de pagamento" new-entity-label="Nova categoria" name-label="Nome" code-label="Código" description-label="Condições de utilização" :supports-name="true" />
</template>
