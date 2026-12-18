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
    route-prefix="customerrequestcategories"
    route-parameter="category"
    permission-key="request_categories"
    title="Categorias de pedidos"
    kicker="Triagem do portal"
    description="Taxonomia usada para classificar, encaminhar e acompanhar pedidos dos clientes."
    entity-label="Categoria de pedido"
    new-entity-label="Nova categoria de pedido"
    name-label="Nome"
    description-label="Descrição"
    :supports-name="true"
    :supports-code="false"

    create-description="Adicione um tipo de pedido que possa ser seleccionado e encaminhado no portal."
    form-description="Use nomes orientados a serviço para facilitar a triagem e a leitura pelo cliente."
  />
</template>
