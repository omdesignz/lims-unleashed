<script setup>
import { catalogProps } from '@/Components/catalogs/catalogProps'
import ReferenceCatalogManager from "@/Components/catalogs/ReferenceCatalogManager.vue";
import Layout from "@/Shared/Layouts/Layout.vue";

defineOptions({ layout: Layout });

const props = defineProps(catalogProps)
</script>

<template>
  <ReferenceCatalogManager
    v-bind="props"
    route-prefix="customercategories"
    route-parameter="category"
    permission-key="customer_categories"
    title="Categorias de clientes"
    kicker="Segmentação da carteira"
    description="Classificação controlada para organizar contas, propostas e leitura comercial da carteira."
    entity-label="Categoria de cliente"
    new-entity-label="Nova categoria de cliente"
    name-label="Nome"
    code-label="Código"
    description-label="Descrição"
    :supports-name="true"

    create-description="Adicione uma classificação reutilizável nas contas e nos relatórios comerciais."
    form-description="Use um nome claro e um código curto que possam ser reconhecidos em pesquisa e relatórios."
  />
</template>
