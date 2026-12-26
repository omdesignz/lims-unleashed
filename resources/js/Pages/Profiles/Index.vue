<script setup>
import ConfirmDialog from "@/Components/confirm-dialog.vue";
import CatalogueNav from "@/Components/plano/CatalogueNav.vue";
import { catalogueFilters, matrixSelectionIssue } from "@/Support/catalogue.mjs";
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
const selectedRows = computed(() => pageRecords.value.filter(item => item.selected));
const selectionIssue = computed(() => matrixSelectionIssue(selectedRows.value));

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

  router.get(route(`profiles.${selectedAction.value === "delete" ? "destroy" : "restore"}`), { recordIds }, {
    preserveScroll: true,
    onFinish: () => {
      showActionConfirmation.value = false;
      selectedAction.value = null;
    },
  });
}
</script>

<template>
  <div class="pl-page space-y-6">
    <PageHeader :title="$t('gestlab.general.labels.profiles.page_title')" lede="Agrupe os parâmetros de cada análise. Para compor uma matriz, seleccione os perfis na lista.">
      <template #actions>
        <Link v-if="hasPermission('add_profiles')" :href="route('profiles.create')" class="ds-button ds-button-primary">
          <PlusIcon class="h-4 w-4" />
          Novo perfil
        </Link>
      </template>
    </PageHeader>

    <CatalogueNav current="profiles" :context="context">
      <div v-if="selectedRows.length" class="flex flex-wrap items-center gap-3">
        <Link v-if="selectedRows.length === 1 && !selectedRows[0].deleted && hasPermission('add_profiles')"
          :href="route('profiles.create', { from_profile: selectedRows[0].id })" class="ds-button ds-button-secondary">
          Usar como base de outro perfil
        </Link>
        <template v-if="hasPermission('add_matrixes')">
          <p v-if="selectionIssue" class="ds-field-error" role="status">{{ selectionIssue }}</p>
          <Link v-else :href="route('matrixes.create', { profiles: selectedRows.map(row => row.id) })" class="ds-button ds-button-secondary">
            Criar matriz com a selecção ({{ selectedRows.length }})
          </Link>
        </template>
      </div>
    </CatalogueNav>

    <RecordsTable
      :record="props.record"
      :model="props.model"
      :abilities="props.abilities"
      :fields="props.fields"
      :slide-over-edit="props.slideOverEdit"
      :query="props.query"
      :filter-options="catalogueFilters('profiles')"
      :actions="actions"
      :create-action="false"
      @execute-action="requestBulkAction"
      @create-record="router.visit(route('profiles.create'))"
    >
      <template #cell-coverage="{ data }">
        <div class="grid min-w-36 justify-items-start gap-1 text-sm">
          <Link v-if="hasPermission('view_parameters') && !data.deleted" class="ds-link min-h-8 content-center" @click.stop :href="route('parameters.index', { profile: data.id })">
            {{ data.active_parameters_count }} {{ data.active_parameters_count === 1 ? 'parâmetro activo' : 'parâmetros activos' }}
          </Link>
          <span v-else>{{ data.active_parameters_count }} {{ data.active_parameters_count === 1 ? 'parâmetro activo' : 'parâmetros activos' }}</span>
          <Link v-if="hasPermission('view_matrixes') && !data.deleted && data.matrixes_count" class="ds-link min-h-8 content-center" @click.stop :href="route('matrixes.index', { profile: data.id })">
            {{ data.matrixes_count }} {{ data.matrixes_count === 1 ? 'matriz' : 'matrizes' }}
          </Link>
          <span v-else-if="!data.matrixes_count" class="pl-muted text-xs">Sem matrizes</span>
          <span v-if="!data.active_parameters_count || !data.category_id?.department" class="pl-chip pl-chip-wait">Por configurar</span>
        </div>
      </template>
      <template #actions="{ data }">
        <Link :href="route('profiles.show', { profile: data.id })" class="ds-table-action" title="Ver perfil">
          <EyeIcon class="h-4 w-4" />
          <span class="sr-only">Ver perfil</span>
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
