<script setup>
import ConfirmDialog from "@/Components/confirm-dialog.vue";
import CatalogueNav from "@/Components/plano/CatalogueNav.vue";
import { catalogueFilters } from "@/Support/catalogue.mjs";
import PageHeader from "@/Components/plano/PageHeader.vue";
import RecordsTable from "@/Components/records-table.vue";
import { usePermission } from "@/Composables/usePermissions";
import Layout from "@/Shared/Layouts/Layout.vue";
import { Link, router } from "@inertiajs/vue3";
import {
  Eye as EyeIcon,
  Plus as PlusIcon,
} from "@lucide/vue";
import { computed, ref } from "vue";
import { trans } from "laravel-vue-i18n";
import { counted } from "@/Utils/presentation.mjs";

defineOptions({ layout: Layout });

const props = defineProps({
  context: String,
  record: { type: Object, default: () => ({ data: [], meta: {} }) },
  fields: { type: Array, default: () => [] },
  model: String,
  abilities: { type: Array, default: () => [] },
  query: { type: Object, default: () => ({}) },
  slideOverEdit: { type: Boolean, default: false },
});

const { hasPermission } = usePermission();
const selectedAction = ref(null);
const showActionConfirmation = ref(false);
const pageRecords = computed(() => props.record?.data || []);

const actions = [
  { id: null, label: "gestlab.actions.bulk_actions_text" },
  { id: "delete", label: "gestlab.actions.delete" },
  { id: "restore", label: "gestlab.actions.restore" },
];

const confirmationDialogTitle = computed(() => trans(`gestlab.actions.confirmation_dialog_title.${selectedAction.value}`));
const confirmationDialogDescription = computed(() => trans(`gestlab.actions.confirmation_dialog_description.${selectedAction.value}`));

function requestBulkAction(action) {
  selectedAction.value = action;
  showActionConfirmation.value = true;
}

function executeBulkAction() {
  const recordIds = pageRecords.value.filter((record) => record.selected).map((record) => record.id);

  if (!recordIds.length || !["delete", "restore"].includes(selectedAction.value)) {
    showActionConfirmation.value = false;
    return;
  }

  router.get(route(`matrixes.${selectedAction.value === "delete" ? "destroy" : "restore"}`), { recordIds }, {
    preserveScroll: true,
    onFinish: () => {
      showActionConfirmation.value = false;
      selectedAction.value = null;
    },
  });
}

function formatCurrency(value) {
  return new Intl.NumberFormat("pt-PT", { style: "currency", currency: "AOA" }).format(Number(value || 0));
}
</script>

<template>
  <div class="pl-page space-y-6">
    <PageHeader title="Matrizes" lede="Seleccione perfis do mesmo departamento e confira os parâmetros incluídos em cada matriz.">
      <template #actions>
        <Link v-if="hasPermission('add_matrixes')" :href="route('matrixes.create')" class="ds-button ds-button-primary">
          <PlusIcon class="h-4 w-4" />
          Nova matriz
        </Link>
      </template>
    </PageHeader>

    <CatalogueNav current="matrixes" :context="context"></CatalogueNav>

    <RecordsTable
      :record="props.record"
      :model="props.model"
      :abilities="props.abilities"
      :fields="props.fields"
      :slide-over-edit="props.slideOverEdit"
      :query="props.query"
      :filter-options="catalogueFilters('matrixes')"
      :actions="actions"
      :create-action="false"
      @execute-action="requestBulkAction"
      @create-record="router.visit(route('matrixes.create'))"
    >
      <template #cell-coverage="{ data }">
        <div class="grid min-w-32 justify-items-start gap-1">
          <Link v-if="hasPermission('view_profiles') && !data.deleted" class="ds-link min-h-8 content-center" @click.stop :href="route('profiles.index', { matrix: data.id })">
            {{ data.profiles.length }} {{ data.profiles.length === 1 ? 'perfil' : 'perfis' }}
          </Link>
          <span v-else>{{ counted(data.profiles.length, 'perfil', 'perfis') }}</span>
          <span class="pl-muted text-xs">{{ data.products_count }} {{ data.products_count === 1 ? 'produto' : 'produtos' }}</span>
          <span v-if="!data.profiles.length || data.profiles.some(item => !item.category_id?.department || !item.active_parameters_count)"
            class="pl-chip pl-chip-wait">Rever perfis</span>
        </div>
      </template>
      <template #actions="{ data }">
        <Link :href="route('matrixes.show', { matrix: data.id })" class="ds-table-action" title="Ver matriz">
          <EyeIcon class="h-4 w-4" />
          <span class="sr-only">Ver matriz</span>
        </Link>
      </template>
    </RecordsTable>

    <ConfirmDialog
      v-if="showActionConfirmation"
      :title="confirmationDialogTitle"
      :description="confirmationDialogDescription"
      :variant="selectedAction === 'restore' ? 'question' : 'danger'"
      confirm="Sim"
      cancel="Não"
      @canceled="showActionConfirmation = false"
      @confirmed="executeBulkAction"
    />
  </div>
</template>
