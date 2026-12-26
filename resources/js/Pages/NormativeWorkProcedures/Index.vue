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
    route-prefix="nwps"
    route-parameter="nwp"
    permission-key="nwps"
    :title="$t('lims.general.labels.nwps.page_title')"
    description="Procedimentos normativos de trabalho usados para demonstrar execução consistente e rastreável."
    entity-label="PNT"
    new-entity-label="Novo PNT"
    :code-label="$t('lims.general.labels.nwps.code')"
    :description-label="$t('lims.general.labels.nwps.description')"

  />
</template>
