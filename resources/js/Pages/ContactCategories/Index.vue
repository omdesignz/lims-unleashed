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
    route-prefix="contactcategories"
    route-parameter="category"
    permission-key="contact_categories"
    title="Categorias de contactos"
    kicker="Governação de contactos"
    description="Funcoes controladas para identificar interlocutores técnicos, financeiros e operacionais."
    entity-label="Categoria de contacto"
    new-entity-label="Nova categoria de contacto"
    name-label="Nome"
    code-label="Código"
    description-label="Descrição"
    :supports-name="true"
    :code-required="false"

    create-description="Adicione uma funcao de contacto reutilizável nos clientes e locais operacionais."
    form-description="Identifique a responsabilidade do contacto; o código e opcional e pode apoiar integracoes."
  />
</template>
