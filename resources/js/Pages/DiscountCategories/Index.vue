<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from '@/Components/catalogs/ReferenceCatalogManager.vue'
import Layout from '@/Shared/Layouts/Layout.vue'

defineOptions({ layout: Layout })
const props = defineProps(catalogProps)

const extraFields = [
  { key: 'symbol', label: 'Símbolo', required: true, monospace: true, placeholder: 'Ex.: %' },
]
</script>

<template>
  <ReferenceCatalogManager v-bind="props" route-prefix="discountcategories" route-parameter="category" permission-key="discount_categories" title="Categorias de desconto" kicker="Configuração comercial" description="Descontos reutilizáveis para propostas, facturas e restantes documentos comerciais." entity-label="Categoria de desconto" new-entity-label="Nova categoria" name-label="Nome" description-label="Critério de aplicação" :supports-name="true" :supports-code="false" :extra-fields="extraFields" create-description="Adicione uma classificação reutilizável nos documentos comerciais." form-description="Use um nome reconhecível, um símbolo curto e descreva o critério autorizado de aplicação." />
</template>
