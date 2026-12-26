<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from '@/Components/catalogs/ReferenceCatalogManager.vue'
import Layout from '@/Shared/Layouts/Layout.vue'

defineOptions({ layout: Layout })
const props = defineProps(catalogProps)

const extraFields = [
  { key: 'percent', label: 'Percentagem', type: 'number', required: true, min: 0, max: 100, step: 0.01, placeholder: 'Ex.: 14' },
  { key: 'compound_tax', label: 'Imposto composto', type: 'toggle', defaultValue: false, help: 'Calculado sobre outros impostos aplicáveis.' },
  { key: 'collective_tax', label: 'Imposto colectivo', type: 'toggle', defaultValue: false, help: 'Agrupa a incidência fiscal no documento.' },
]
</script>

<template>
  <ReferenceCatalogManager v-bind="props" route-prefix="taxtypes" route-parameter="taxtype" permission-key="tax_types" title="Tipos de imposto" kicker="Governação fiscal" description="Taxas e regras de incidência controladas para os documentos comerciais." entity-label="Tipo de imposto" new-entity-label="Novo imposto" name-label="Nome" description-label="Notas de aplicação" :supports-name="true" :supports-code="false" :extra-fields="extraFields" create-description="Registe uma taxa fiscal reutilizável na emissão comercial." form-description="Defina a taxa e as regras de composição segundo o enquadramento fiscal aplicável." />
</template>
