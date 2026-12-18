<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from '@/Components/catalogs/ReferenceCatalogManager.vue'
import Layout from '@/Shared/Layouts/Layout.vue'

defineOptions({ layout: Layout })
const props = defineProps(catalogProps)
</script>

<template>
  <ReferenceCatalogManager v-bind="props" route-prefix="equipmentcategories" route-parameter="parent" permission-key="equipment_categories" title="Categorias de equipamentos" kicker="Activos laboratoriais" description="Classificação controlada para inventário, manutenção, calibração e leitura de risco dos equipamentos." entity-label="Categoria de equipamento" new-entity-label="Nova categoria" name-label="Nome" code-label="Código" description-label="Âmbito da categoria" :supports-name="true" create-description="Adicione uma categoria reutilizável no registo e nos planos de manutenção." form-description="A designação deve permitir identificar rapidamente o tipo de activo e o seu contexto de controlo." />
</template>
