<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from '@/Components/catalogs/ReferenceCatalogManager.vue'
import Layout from '@/Shared/Layouts/Layout.vue'

defineOptions({ layout: Layout })
const props = defineProps(catalogProps)
</script>

<template>
  <ReferenceCatalogManager v-bind="props" route-prefix="itransactiontypes" route-parameter="type" permission-key="itransaction_types" title="Tipos de movimento de inventário" kicker="Rastreabilidade de existências" description="Motivos controlados para entradas, saídas, ajustes e transferências de materiais." entity-label="Tipo de movimento" new-entity-label="Novo tipo de movimento" name-label="Nome" code-label="Código" description-label="Critério de utilização" :supports-name="true" create-description="Adicione um motivo reutilizável ao diário de movimentos de existências." form-description="Use um código estável e descreva quando o movimento deve ser seleccionado." />
</template>
