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
    route-prefix="itypes"
    route-parameter="itype"
    permission-key="itypes"
    title="Tipos de inventário"
    kicker="Classificação de existências"
    description="Tipos controlados usados para distinguir famílias de materiais nos fluxos de recepção, conservação e consumo."
    entity-label="Tipo de inventário"
    new-entity-label="Novo tipo de inventário"
    name-label="Designação"
    description-label="Definição operacional"
    :supports-name="true"
    :supports-code="false"

  />
</template>
