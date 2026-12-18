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
    route-prefix="units"
    route-parameter="unit"
    permission-key="units"
    :title="$t('gestlab.general.labels.units.page_title')"
    description="Unidades normalizadas para resultados, limites de referência, certificados e relatórios."
    entity-label="Unidade"
    new-entity-label="Nova unidade"
    :code-label="$t('gestlab.general.labels.units.code')"
    :description-label="$t('gestlab.general.labels.units.description')"

  />
</template>
