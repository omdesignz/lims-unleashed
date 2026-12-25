<script setup>
import ConfirmDialog from "@/Components/confirm-dialog.vue";
import PageHeader from "@/Components/plano/PageHeader.vue";
import RecordsTable from "@/Components/records-table.vue";
import SlideOver from "@/Components/slide-over.vue";
import Layout from "@/Shared/Layouts/Layout.vue";
import {
  Check as CheckIcon,
  ClipboardCheck as ClipboardDocumentCheckIcon,
} from "@lucide/vue";
import { Link, router, useForm } from "@inertiajs/vue3";
import { trans } from "laravel-vue-i18n";
import { computed, ref } from "vue";

defineOptions({ layout: Layout });

const props = defineProps({
  openCreate: Boolean,
  initialRecord: Object,
  record: { type: Object, default: () => ({ data: [], meta: {} }) },
  fields: { type: Array, default: () => [] },
  model: String,
  abilities: { type: Array, default: () => [] },
  query: { type: Object, default: () => ({}) },
  slideOverEdit: { type: Boolean, default: false },
});

const actionId = ref(null);
const isDrawerOpen = ref(false);
const showActionConfirmation = ref(false);
const totalRecords = computed(() => props.record.meta?.total ?? props.record.data.length);
const drawerTitle = computed(() => form.id ? "Editar fornecedor" : "Novo fornecedor");
const drawerDescription = computed(() => form.id
  ? "Actualize os dados de registo utilizados na qualificação e na rastreabilidade de compras."
  : "Registe um fornecedor antes de o associar a itens, encomendas ou avaliações de risco.");
const confirmationDialogTitle = computed(() => trans(`gestlab.actions.confirmation_dialog_title.${actionId.value}`));
const confirmationDialogDescription = computed(() => trans(`gestlab.actions.confirmation_dialog_description.${actionId.value}`));

const actions = [
  { id: null, label: "gestlab.actions.bulk_actions_text" },
  { id: "delete", label: "gestlab.actions.delete" },
  { id: "restore", label: "gestlab.actions.restore" },
];

function initialFormData() {
  return { id: null, name: "", address: "" };
}

const form = useForm(initialFormData());

function resetForm() {
  form.defaults(initialFormData());
  form.reset();
  form.clearErrors();
}

function openCreateDrawer() {
  resetForm();
  isDrawerOpen.value = true;
}

function openEditDrawer(record) {
  form.defaults({
    id: record.id,
    name: record.name ?? "",
    address: record.address ?? "",
  });
  form.reset();
  form.clearErrors();
  isDrawerOpen.value = true;
}

function closeDrawer() {
  isDrawerOpen.value = false;
  resetForm();
}

function submit(qualify = false) {
  const options = {
    preserveScroll: true,
    onSuccess: closeDrawer,
  };

  if (form.id) {
    form.transform(data => data).put(route("isuppliers.update", { isupplier: form.id }), options);
    return;
  }

  form.transform(data => ({ ...data, qualify: qualify === true })).post(route("isuppliers.store"), options);
}

function requestBulkAction(selectedActionId) {
  actionId.value = selectedActionId;
  showActionConfirmation.value = true;
}

function confirmAction() {
  const recordIds = props.record.data.filter((record) => record.selected).map((record) => record.id);

  if (!recordIds.length || !actionId.value) {
    showActionConfirmation.value = false;
    return;
  }

  const routeName = actionId.value === "restore" ? "isuppliers.restore" : "isuppliers.destroy";

  router.visit(route(routeName), {
    method: actionId.value === "restore" ? "post" : "delete",
    data: { recordIds },
    preserveState: false,
    preserveScroll: true,
    onFinish: () => {
      showActionConfirmation.value = false;
      actionId.value = null;
    },
  });
}

if (props.openCreate) openCreateDrawer()
if (props.initialRecord) openEditDrawer(props.initialRecord.data ?? props.initialRecord)
</script>

<template>
  <div class="pl-page space-y-6">
    <PageHeader title="Fornecedores de inventário" lede="Diretório controlado de entidades que fornecem reagentes, consumíveis, equipamentos e serviços críticos.">
      <template #actions>
        <span class="inline-flex items-center rounded-full border border-[var(--ds-border)] bg-[var(--ds-panel-subtle)] px-3 py-2 text-xs font-bold text-[var(--ds-text-muted)]">
          {{ totalRecords }} fornecedores
        </span>
        <Link :href="route('supplier-assessments.index')" class="ds-button ds-button-secondary">
          <ClipboardDocumentCheckIcon class="h-4 w-4" aria-hidden="true" />
          Avaliações
        </Link>
      </template>
    </PageHeader>

    <p v-if="$page.props.errors?.recordIds" role="alert" class="ds-field-error">{{ $page.props.errors.recordIds }}</p>
    <RecordsTable
      :action-methods="{ delete: 'delete', restore: 'post' }"
      :record="record"
      :model="model"
      :abilities="abilities"
      :fields="fields"
      :slide-over-edit="slideOverEdit"
      :query="query"
      :actions="actions"
      @execute-action="requestBulkAction"
      @create-record="openCreateDrawer"
      @slideover-on="openEditDrawer"
    >
      <template #cell-name="{ data }">
        <Link v-if="data.qualification?.url && !data.deleted" :href="data.qualification.url" class="ds-link">{{ data.name }}</Link>
        <span v-else>{{ data.name }}</span>
        <p v-if="!data.deleted" class="mt-1 text-xs font-normal pl-muted">
          {{ data.qualification?.reason || (data.qualification?.pending ? 'Avaliação em curso' : data.qualification?.current?.reference || 'Sem avaliação') }}
        </p>
      </template>
    </RecordsTable>

    <SlideOver v-if="isDrawerOpen" :title="drawerTitle" :description="drawerDescription" @close="closeDrawer">
      <template #content>
        <div class="space-y-6 px-6 py-6">
          <div>
            <p class="ds-kicker">Identificação legal</p>
            <h2 class="ds-heading mt-1 text-base">Dados cadastrais</h2>
          </div>

          <div>
            <label for="supplier-name" class="ds-field-label mb-2 block">Nome do fornecedor</label>
            <BaseInput id="supplier-name" v-model="form.name" type="text" class="ds-field" autocomplete="organization" autofocus />
            <p v-if="form.errors.name" class="ds-field-error mt-2">{{ form.errors.name }}</p>
          </div>

          <div>
            <label for="supplier-address" class="ds-field-label mb-2 block">Morada</label>
            <textarea id="supplier-address" v-model="form.address" rows="4" class="ds-field min-h-28 resize-y" autocomplete="street-address"></textarea>
            <p v-if="form.errors.address" class="ds-field-error mt-2">{{ form.errors.address }}</p>
          </div>

          <div class="rounded-lg border border-[var(--ds-border)] bg-[var(--ds-panel-subtle)] px-4 py-3 text-sm leading-6 text-[var(--ds-text-muted)]">
            Este directório é partilhado pelos laboratórios. Cada laboratório decide o âmbito e as condições de fornecimento.
            <p v-if="form.id" class="mt-1">Uma alteração de nome exige nova avaliação antes de contratar.</p>
            <Link v-if="form.id" :href="route('supplier-assessments.show', form.id)" class="ds-link mt-2 block">Consultar qualificação e desempenho</Link>
          </div>
        </div>
      </template>

      <template #action_buttons>
        <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
          <button type="button" class="ds-button ds-button-secondary" @click="closeDrawer">Cancelar</button>
          <button v-if="!form.id" type="button" class="ds-button ds-button-secondary" :disabled="form.processing || !form.isDirty" @click="submit(true)">Guardar e qualificar</button>
          <button type="button" class="ds-button ds-button-primary" :disabled="form.processing || !form.isDirty" @click="submit()">
            <CheckIcon class="h-4 w-4" aria-hidden="true" />
            {{ form.processing ? "A guardar..." : (form.id ? "Actualizar fornecedor" : "Guardar fornecedor") }}
          </button>
        </div>
      </template>
    </SlideOver>

    <ConfirmDialog
      v-if="showActionConfirmation"
      :title="confirmationDialogTitle"
      :description="confirmationDialogDescription"
      confirm="Confirmar"
      cancel="Cancelar"
      @canceled="showActionConfirmation = false"
      @close="showActionConfirmation = false"
      @confirmed="confirmAction"
    />
  </div>
</template>
