<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from '@/Components/catalogs/ReferenceCatalogManager.vue'
import Layout from '@/Shared/Layouts/Layout.vue'

defineOptions({ layout: Layout })
const props = defineProps(catalogProps)

const extraFields = [
  { key: 'phone_code', label: 'Indicativo telefónico', required: true, monospace: true, placeholder: 'Ex.: +244' },
]
</script>

<template>
  <ReferenceCatalogManager v-bind="props" route-prefix="countries" route-parameter="country" permission-key="countries" title="Países" kicker="Dados mestres" description="Referencial geográfico para clientes, fornecedores, contactos e documentos." entity-label="País" new-entity-label="Novo país" name-label="Nome" code-label="Código ISO" description-label="Notas" :supports-name="true" :extra-fields="extraFields" />
</template>
