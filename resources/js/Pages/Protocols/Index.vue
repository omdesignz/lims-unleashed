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
    route-prefix="protocols"
    route-parameter="protocol"
    permission-key="protocols"
    :title="$t('gestlab.general.labels.protocols.page_title')"
    description="Catálogo controlado das metodologias aplicadas aos ensaios e associadas aos perfis analíticos."
    entity-label="Metodologia"
    new-entity-label="Nova metodologia"
    :code-label="$t('gestlab.general.labels.protocols.code')"
    :description-label="$t('gestlab.general.labels.protocols.description')"

  />
</template>
