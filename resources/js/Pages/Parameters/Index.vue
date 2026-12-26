<script setup>
import ConfirmDialog from "@/Components/confirm-dialog.vue";
import CatalogueNav from "@/Components/plano/CatalogueNav.vue";
import { catalogueFilters } from "@/Support/catalogue.mjs";
import PageHeader from "@/Components/plano/PageHeader.vue";
import ParameterForm from "@/Components/parameters/ParameterForm.vue";
import { createEmptyParameterData, createParameterDataFromRecord } from "@/Components/parameters/parameterFormData";
import RecordsTable from "@/Components/records-table.vue";
import SlideOver from "@/Components/slide-over.vue";
import { usePermission } from "@/Composables/usePermissions";
import Layout from "@/Shared/Layouts/Layout.vue";
import { Link, router, useForm } from "@inertiajs/vue3";
import {
  Plus as PlusIcon,
} from "@lucide/vue";
import { computed, ref } from "vue";
import { trans } from "laravel-vue-i18n";

defineOptions({
  layout: Layout,
});

const props = defineProps({
  context: String,
  record: {
    type: Object,
    default: () => ({ data: [], meta: {} }),
  },
  fields: {
    type: Array,
    default: () => [],
  },
  model: String,
  abilities: {
    type: Array,
    default: () => [],
  },
  query: {
    type: Object,
    default: () => ({}),
  },
  slideOverEdit: {
    type: Boolean,
    default: false,
  },
  formulas: {
    type: Array,
    default: () => [],
  },
});

const { hasPermission } = usePermission();
const isPanelOpen = ref(false);
const showActionConfirmation = ref(false);
const selectedAction = ref(null);
const form = useForm(createEmptyParameterData());

const panelTitle = computed(() => form.id ? `Editar parâmetro ${form.code || form.name}` : "Novo parâmetro analítico");
const panelDescription = computed(() => form.id
  ? "Actualize a definição técnica, comercial e de cálculo deste parâmetro."
  : "Configure um parâmetro reutilizável em perfis, worksheets e resultados.");

const confirmationDialogTitle = computed(() => trans(`gestlab.actions.confirmation_dialog_title.${selectedAction.value}`));
const confirmationDialogDescription = computed(() => trans(`gestlab.actions.confirmation_dialog_description.${selectedAction.value}`));

const pageRecords = computed(() => props.record?.data || []);
const selectedRows = computed(() => pageRecords.value.filter(item => item.selected));

const actions = [
  { id: null, label: "gestlab.actions.bulk_actions_text" },
  { id: "delete", label: "gestlab.actions.delete" },
  { id: "restore", label: "gestlab.actions.restore" },
];

function openCreatePanel() {
  form.defaults(createEmptyParameterData());
  form.reset();
  form.clearErrors();
  isPanelOpen.value = true;
}

function openEditPanel(record) {
  form.defaults(createParameterDataFromRecord(record));
  form.reset();
  form.clearErrors();
  isPanelOpen.value = true;
}

function closePanel() {
  isPanelOpen.value = false;
  form.clearErrors();
}

function submit() {
  const options = {
    preserveScroll: true,
    onSuccess: () => {
      closePanel();
      form.defaults(createEmptyParameterData());
      form.reset();
    },
  };

  if (form.id) {
    form.put(route("parameters.update", { parameter: form.id }), options);
    return;
  }

  form.post(route("parameters.store"), options);
}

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

  router.get(
    route(`parameters.${selectedAction.value === "delete" ? "destroy" : "restore"}`),
    { recordIds },
    {
      preserveScroll: true,
      onFinish: () => {
        showActionConfirmation.value = false;
        selectedAction.value = null;
      },
    },
  );
}
</script>

<template>
  <div class="pl-page space-y-6">
    <PageHeader :title="$t('gestlab.general.labels.parameters.page_title')" lede="Consulte onde cada parâmetro é usado ou seleccione vários para criar um perfil.">
      <template #actions>
        <button v-if="hasPermission('add_parameters')" type="button" class="ds-button ds-button-primary" @click="openCreatePanel">
          <PlusIcon class="h-4 w-4" /> Novo parâmetro </button>
      </template>
    </PageHeader>

    <CatalogueNav current="parameters" :context="context">
      <template v-if="selectedRows.length">
      <div v-if="hasPermission('add_profiles')" class="flex flex-wrap items-center gap-3">
        <p v-if="selectedRows.some(row => row.deleted || !row.active)" class="ds-field-error" role="status">Seleccione apenas parâmetros activos.</p>
        <Link v-else :href="route('profiles.create', { parameters: selectedRows.map(row => row.id) })" class="ds-button ds-button-secondary">
          Criar perfil com a selecção ({{ selectedRows.length }})
        </Link>
      </div>
      </template>
    </CatalogueNav>

    <RecordsTable
      :record="props.record"
      :model="props.model"
      :abilities="props.abilities"
      :fields="props.fields"
      :slide-over-edit="props.slideOverEdit"
      :query="props.query"
      :filter-options="catalogueFilters('parameters')"
      :actions="actions"
      :create-action="false"
      @execute-action="requestBulkAction"
      @create-record="openCreatePanel"
      @slideover-on="openEditPanel"
    >
      <template #cell-coverage="{ data }">
        <div class="grid min-w-32 justify-items-start gap-1">
          <span class="pl-muted text-xs">{{ data.result_is_qualitative ? 'Qualitativo' : data.requires_calculation ? 'Calculado' : 'Quantitativo' }}</span>
          <Link v-if="data.profiles_count && !data.deleted && hasPermission('view_profiles')" :href="route('profiles.index', { parameter: data.id })" class="ds-link min-h-8 content-center" @click.stop>
            {{ data.profiles_count }} {{ data.profiles_count === 1 ? 'perfil' : 'perfis' }}
          </Link>
          <span v-else-if="!data.profiles_count" class="pl-muted text-xs">Sem perfis</span>
          <span v-if="!data.active" class="pl-chip pl-chip-wait">Inactivo</span>
        </div>
      </template>
    </RecordsTable>

    <SlideOver v-if="isPanelOpen" size="wide" :title="panelTitle" :description="panelDescription" @close="closePanel">
      <template #content>
        <form id="parameter-form" @submit.prevent="submit">
          <ParameterForm :form="form" :formulas="props.formulas" />
        </form>
      </template>

      <template #action_buttons>
        <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" class="ds-button ds-button-secondary" @click="closePanel">{{ $t('gestlab.general.buttons.cancel') }}</button>
          <button type="submit" form="parameter-form" class="ds-button ds-button-primary" :disabled="form.processing || !form.isDirty">
            {{ form.processing ? "A guardar..." : form.id ? "Guardar alterações" : "Adicionar parâmetro" }}
          </button>
        </div>
      </template>
    </SlideOver>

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
