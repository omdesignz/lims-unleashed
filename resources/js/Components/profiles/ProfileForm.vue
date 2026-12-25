<script setup>
import { countedPrice, fillMissingClassifications, missingFields, parameterOption, profileWindow, rangeInvalid } from "@/Support/catalogue.mjs";
import RecordSelect from "@/Components/plano/RecordSelect.vue";
import ToggleField from "@/Components/base/ToggleField.vue";
import Combobox from "@/Components/combobox.vue";
import { createEmptyProfileParameter } from "@/Components/profiles/profileFormData";
import { loadSelectOptions, optionMappers } from "@/Utils/selectOptions";
import {
  FlaskConical as BeakerIcon,
  Calculator as CalculatorIcon,
  CircleCheck as CheckCircleIcon,
  Clock as ClockIcon,
  FileCheck as DocumentCheckIcon,
  TriangleAlert as ExclamationTriangleIcon,
  IdCard as IdentificationIcon,
  Plus as PlusIcon,
  Scale as ScaleIcon,
  Trash2 as TrashIcon,
} from "@lucide/vue";
import { computed, nextTick, ref, watch } from "vue";

const props = defineProps({
  form: {
    type: Object,
    required: true,
  },
});

const totalPrice = computed(() => countedPrice(props.form.parameters));
const selectedParameters = computed(() => props.form.parameters.map(row => row.parameter_id).filter(Boolean));
const targetId = ref(null);
const windowed = computed(() => profileWindow(props.form.parameters, targetId.value));
const completeCount = computed(() => props.form.parameters.length - windowed.value.pending);
const canFill = computed(() => {
  const [first, ...others] = props.form.parameters;
  return first?.unit_id?.value && first?.category_id?.value && others.some(row => !row.unit_id?.value || !row.category_id?.value);
});
const removed = new Map();

function setParameters(selection) {
  const current = new Map(props.form.parameters.map(row => [row.parameter_id?.value, row]));
  const added = selection.find(item => !current.has(item.value));
  if (added && selection.length > 5) targetId.value = added.value;
  for (const [id, row] of current) {
    if (!selection.some(item => item.value === id)) removed.set(id, row);
  }
  props.form.parameters = selection.map(item => current.get(item.value) ?? removed.get(item.value) ?? {
    ...createEmptyProfileParameter(),
    parameter_id: item,
    price: Number(item.price || 0),
    optimal_analysis_time: item.optimal_analysis_time || "",
  });
  const errors = Object.keys(props.form.errors).filter(key => key.startsWith("parameters"));
  if (errors.length) props.form.clearErrors(...errors);
}

function rowErrors(index) {
  const inline = ["unit_id", "category_id", "min_ref_value", "max_ref_value"];
  return Object.entries(props.form.errors)
    .filter(([key]) => key.startsWith("parameters." + index + ".") && !inline.includes(key.split(".")[2]))
    .map(([, message]) => message);
}

const duplicateParameterLabels = computed(() => {
  const counts = new Map();

  props.form.parameters.forEach((parameter) => {
    const id = parameter.parameter_id?.value;
    if (id) counts.set(id, (counts.get(id) || 0) + 1);
  });

  return props.form.parameters
    .filter((parameter) => counts.get(parameter.parameter_id?.value) > 1)
    .map((parameter) => parameter.parameter_id?.label)
    .filter((label, index, labels) => label && labels.indexOf(label) === index);
});

function showRow(index) {
  const row = props.form.parameters[index];
  if (!row) return;
  targetId.value = row.parameter_id?.value;
  nextTick(() => {
    const card = document.getElementById("profile-row-" + index);
    const field = !row.unit_id?.value ? "unit-id" : !row.category_id?.value ? "category-id"
      : row.min_ref_value == null || row.min_ref_value === "" ? "min-ref-value" : rangeInvalid(row) ? "max-ref-value" : null;
    const target = card?.querySelector('[aria-invalid="true"], [role=alert]')
      ?? (field ? document.getElementById("profile-" + field + "-" + index) : card);
    target?.focus({ preventScroll: true });
    target?.scrollIntoView({ block: "center" });
  });
}

function findRow(id) {
  if (id != null) showRow(props.form.parameters.findIndex(row => row.parameter_id?.value === id));
}

watch(() => ({ ...props.form.errors }), errors => {
  const first = Object.keys(errors)[0];
  if (!first) return;
  const index = first.match(/^parameters\.(\d+)\./)?.[1];
  if (index != null) showRow(Number(index));
  else nextTick(() => document.getElementById("profile-fields")?.querySelector('[aria-invalid="true"]')?.focus());
});

const invalidRangeLabels = computed(() => props.form.parameters
  .filter(rangeInvalid)
  .map((parameter, index) => parameter.parameter_id?.label || `Parâmetro ${index + 1}`));

const governanceIssues = computed(() => {
  const issues = [];

  if (!props.form.category_id?.department_id) issues.push("Seleccione uma categoria com departamento.");
  if (!props.form.parameters.length) issues.push("Escolha os parâmetros a incluir no perfil.");
  else if (props.form.parameters.some(row => missingFields(row).length)) issues.push("Preencha a unidade, a categoria de resultado e o limite mínimo em cada ensaio.");

  if (duplicateParameterLabels.value.length) {
    issues.push(`Parâmetros repetidos: ${duplicateParameterLabels.value.join(", ")}.`);
  }

  if (invalidRangeLabels.value.length) {
    issues.push(`Faixas de referência inválidas: ${invalidRangeLabels.value.join(", ")}.`);
  }

  return issues;
});

watch(totalPrice, (price) => {
  props.form.price = Number(price.toFixed(2));
}, { immediate: true });

function addDilution(parameter) {
  if (!Array.isArray(parameter.extra_data?.dilutions)) {
    parameter.extra_data = { ...(parameter.extra_data || {}), dilutions: [] };
  }

  parameter.extra_data.dilutions.push({ quantity: "", ratio: "" });
}

function loadCategories(query, setOptions) {
  return loadSelectOptions("/analysiscategories/getAnalysisCategory", query, setOptions, (item) => ({
    value: item.id,
    label: [item.code, item.name].filter(Boolean).join(" · "),
    name: item.name,
    department_id: item.department_id,
    department_name: item.department_name,
  }), { for_profile: 1 });
}

function loadParameters(query, setOptions) {
  return loadSelectOptions("/parameters/getParameter", query, setOptions, parameterOption);
}

const loadUnits = (query, setOptions) => loadSelectOptions("/units/getUnit", query, setOptions, optionMappers.code);
const loadProtocols = (query, setOptions) => loadSelectOptions("/protocols/getProtocol", query, setOptions, optionMappers.code);
const loadStandards = (query, setOptions) => loadSelectOptions("/standards/getStandard", query, setOptions, optionMappers.code);
const loadNwps = (query, setOptions) => loadSelectOptions("/nwps/getNwp", query, setOptions, optionMappers.code);
const loadResultCategories = (query, setOptions) => loadSelectOptions("/resultcategories/getResultCategory", query, setOptions, optionMappers.name);
const loadFormulas = (query, setOptions) => loadSelectOptions("/formulas/getFormula", query, setOptions, (item) => ({
  value: item.id,
  label: [item.code, item.name].filter(Boolean).join(" · "),
  expression: item.expression,
}));
</script>

<template>
  <div id="profile-fields" class="divide-y divide-[var(--ds-border)]">
    <section class="px-5 py-5 sm:px-6">
      <div class="mb-5 flex items-start gap-3">
        <IdentificationIcon class="mt-1 h-5 w-5 shrink-0 text-[rgb(var(--primary-700-rgb))] dark:text-cyan-200" />
        <div>
          <p class="ds-kicker">Identidade e âmbito</p>
          <h2 class="ds-heading mt-1 text-base">Perfil analítico controlado</h2>
          <p class="ds-copy mt-1 text-sm">Agrupe ensaios que partilham uma finalidade, matriz e responsabilidade laboratorial.</p>
        </div>
      </div>

      <div class="grid gap-5 lg:grid-cols-2">
        <div class="ds-field-group">
          <label for="profile-name" class="ds-field-label">{{ $t('gestlab.general.labels.profiles.name') }} <span class="ds-field-required" aria-hidden="true">*</span></label>
          <BaseInput id="profile-name" v-model="form.name" class="ds-field" type="text" :aria-invalid="Boolean(form.errors.name)" placeholder="Nome do pacote analítico" />
          <p v-if="form.errors.name" class="ds-field-error">{{ form.errors.name }}</p>
        </div>

        <div class="ds-field-group">
          <label for="profile-code" class="ds-field-label">{{ $t('gestlab.general.labels.profiles.code') }}</label>
          <BaseInput id="profile-code" v-model="form.code" class="ds-field font-mono" type="text" :aria-invalid="Boolean(form.errors.code)" placeholder="Código controlado" />
          <p v-if="form.errors.code" class="ds-field-error">{{ form.errors.code }}</p>
        </div>

        <div class="ds-field-group lg:col-span-2">
          <label for="profile-description" class="ds-field-label">{{ $t('gestlab.general.labels.profiles.description') }}</label>
          <textarea id="profile-description" v-model="form.description" rows="2" class="ds-field resize-y" :aria-invalid="Boolean(form.errors.description)" placeholder="Finalidade, matriz e critério de utilização" />
          <p v-if="form.errors.description" class="ds-field-error">{{ form.errors.description }}</p>
        </div>

        <div class="ds-field-group lg:col-span-2">
          <label id="profile-label-category" for="profile-category" class="ds-field-label">{{ $t('gestlab.general.labels.profiles.category_id_1') }} <span class="ds-field-required" aria-hidden="true">*</span></label>
          <Combobox id="profile-category" aria-labelledby="profile-label-category" v-model="form.category_id" :load-options="loadCategories" :has-error="Boolean(form.errors.category_id)" placeholder="Pesquisar categoria analítica" />
          <p v-if="form.errors.category_id" class="ds-field-error">{{ form.errors.category_id }}</p>
          <p v-else-if="form.category_id?.department_name" class="ds-field-hint">Departamento responsável: {{ form.category_id.department_name }}</p>
        </div>
      </div>

      <div class="mt-5 grid gap-3 sm:grid-cols-3">
        <div class="rounded-lg border border-[var(--ds-border)] bg-[var(--ds-panel-subtle)] px-4 py-3">
          <p class="ds-kicker">Ensaios preenchidos</p>
          <p class="ds-heading mt-1 text-lg">{{ completeCount }} / {{ form.parameters.length }}</p>
        </div>
        <div class="rounded-lg border border-[var(--ds-border)] bg-[var(--ds-panel-subtle)] px-4 py-3">
          <p class="ds-kicker">Preço composto</p>
          <p class="ds-heading mt-1 text-lg">{{ totalPrice.toLocaleString('pt-PT', { minimumFractionDigits: 2 }) }} AOA</p>
        </div>
        <div class="rounded-lg border border-[var(--ds-border)] bg-[var(--ds-panel-subtle)] px-4 py-3">
          <p class="ds-kicker">Configuração</p>
          <p class="mt-1 flex items-center gap-2 text-sm font-bold" :class="governanceIssues.length ? 'text-amber-700 dark:text-amber-300' : 'text-emerald-700 dark:text-emerald-300'">
            <ExclamationTriangleIcon v-if="governanceIssues.length" class="h-4 w-4" />
            <CheckCircleIcon v-else class="h-4 w-4" />
            {{ governanceIssues.length ? governanceIssues.length + (governanceIssues.length === 1 ? ' pendência' : ' pendências') : 'Âmbito coerente' }}
          </p>
        </div>
      </div>

      <div v-if="governanceIssues.length" class="mt-4 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100">
        <p v-for="issue in governanceIssues" :key="issue">{{ issue }}</p>
      </div>
    </section>

    <section class="px-5 py-5 sm:px-6">
      <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div class="flex items-start gap-3">
          <BeakerIcon class="mt-1 h-5 w-5 shrink-0 text-[rgb(var(--primary-700-rgb))] dark:text-cyan-200" />
          <div>
            <p class="ds-kicker">Composição do perfil</p>
            <h2 class="ds-heading mt-1 text-base">Ensaios, método e critérios</h2>
            <p class="ds-copy mt-1 text-sm">Defina a unidade, a categoria de resultado e os limites de cada parâmetro. Pode excluir o preço sem retirar o ensaio.</p>
          </div>
        </div>
      </div>
      <div class="mt-4">
        <Combobox multiple :preview-count="3" :model-value="selectedParameters" :load-options="loadParameters" title-label="Parâmetros activos"
          placeholder="Pesquisar e adicionar parâmetros" :has-error="Boolean(form.errors.parameters)" @update:model-value="setParameters" />
        <p v-if="form.errors.parameters" class="ds-field-error mt-2" role="alert">{{ form.errors.parameters }}</p>
      </div>
      <div v-if="form.parameters.length > 1" class="mt-4 flex flex-wrap items-center gap-3">
        <button type="button" class="ds-button ds-button-secondary" :disabled="!canFill" @click="fillMissingClassifications(form.parameters)">
          Reutilizar unidade e categoria do primeiro ensaio
        </button>
        <p class="ds-field-hint">Preenche apenas campos vazios. Os limites e métodos continuam individuais.</p>
      </div>
      <div v-if="form.parameters.length > 5" class="mt-4 grid items-end gap-3 lg:grid-cols-[minmax(0,1fr)_auto]">
        <RecordSelect label="Ir para um ensaio" placeholder="Pesquisar na selecção" :records="windowed.options" @update:model-value="findRow" />
        <nav class="flex flex-wrap items-center gap-x-3 text-sm" aria-label="Ensaios do perfil">
          <button type="button" class="ds-link min-h-10 disabled:opacity-50" :disabled="!windowed.previous" @click="showRow(windowed.previous.index)">Anteriores</button>
          <span class="pl-num" aria-live="polite">{{ windowed.first }}–{{ windowed.last }} de {{ form.parameters.length }}</span>
          <button type="button" class="ds-link min-h-10 disabled:opacity-50" :disabled="!windowed.next" @click="showRow(windowed.next.index)">Seguintes</button>
          <button v-if="windowed.nextPending" type="button" class="ds-button ds-button-secondary" @click="showRow(windowed.nextPending.index)">
            Próximo pendente ({{ windowed.pending }})
          </button>
        </nav>
      </div>
      <div v-if="form.parameters.length" class="mt-5 space-y-4">
        <article v-for="{ parameter, index } in windowed.rows" :key="parameter.parameter_id?.value || index" :id="'profile-row-' + index" tabindex="-1" class="overflow-hidden rounded-lg border border-[var(--ds-border)] bg-[var(--ds-panel-raised)]">
          <header class="flex items-start justify-between gap-4 border-b border-[var(--ds-border)] bg-[var(--ds-panel-subtle)] px-4 py-3 sm:px-5">
            <div class="flex min-w-0 items-start gap-3">
              <span class="grid h-7 w-7 shrink-0 place-items-center rounded-md bg-[rgb(var(--primary-700-rgb))] text-xs font-bold text-white">{{ index + 1 }}</span>
              <div class="min-w-0">
                <h3 class="ds-heading wrap-anywhere text-sm">{{ parameter.parameter_id?.label || 'Ensaio por configurar' }}</h3>
                <p class="ds-copy mt-1 text-xs">
                  {{ parameter.unit_id?.label || 'Sem unidade' }}
                  <span aria-hidden="true"> · </span>
                  {{ parameter.count ? Number(parameter.price || 0).toLocaleString('pt-PT', { minimumFractionDigits: 2 }) + ' AOA' : 'Sem custo no perfil' }}
                  <span v-if="parameter.optimal_analysis_time"> · {{ parameter.optimal_analysis_time }}</span>
                </p>
              </div>
            </div>
            <button type="button" class="ds-table-action ds-table-action-danger shrink-0" title="Remover ensaio" :aria-label="'Remover ensaio ' + (index + 1)" @click="setParameters(selectedParameters.filter((item, position) => position !== index))">
              <TrashIcon class="h-4 w-4" />
              <span class="sr-only">Remover ensaio</span>
            </button>
          </header>

          <div class="grid gap-3 px-4 pt-3 sm:grid-cols-2 sm:px-5 lg:grid-cols-[minmax(0,1.3fr)_minmax(0,1.6fr)_minmax(0,1fr)_minmax(0,1fr)]">
            <div class="ds-field-group min-w-0">
              <label :id="`profile-label-unit-id-${index}`" :for="`profile-unit-id-${index}`" class="ds-field-label">{{ $t('gestlab.general.labels.profiles.unit_id') }} <span class="ds-field-required" aria-hidden="true">*</span></label>
              <Combobox :id="`profile-unit-id-${index}`" :aria-labelledby="`profile-label-unit-id-${index}`" v-model="parameter.unit_id" :load-options="loadUnits" :has-error="Boolean(form.errors[`parameters.${index}.unit_id`])" placeholder="Unidade" />
              <p v-if="form.errors[`parameters.${index}.unit_id`]" class="ds-field-error">{{ form.errors[`parameters.${index}.unit_id`] }}</p>
            </div>
            <div class="ds-field-group min-w-0">
              <label :id="`profile-label-category-id-${index}`" :for="`profile-category-id-${index}`" class="ds-field-label">Categoria do resultado <span class="ds-field-required" aria-hidden="true">*</span></label>
              <Combobox :id="`profile-category-id-${index}`" :aria-labelledby="`profile-label-category-id-${index}`" v-model="parameter.category_id" :load-options="loadResultCategories" :has-error="Boolean(form.errors[`parameters.${index}.category_id`])" placeholder="Categoria" />
              <p v-if="form.errors[`parameters.${index}.category_id`]" class="ds-field-error">{{ form.errors[`parameters.${index}.category_id`] }}</p>
            </div>
            <div class="ds-field-group min-w-0">
              <label :for="`profile-min-ref-value-${index}`" class="ds-field-label">Limite mínimo <span class="ds-field-required" aria-hidden="true">*</span></label>
              <BaseInput :id="`profile-min-ref-value-${index}`" v-model="parameter.min_ref_value" class="ds-field" type="number" step="any" :aria-invalid="Boolean(form.errors[`parameters.${index}.min_ref_value`])" />
              <p v-if="form.errors[`parameters.${index}.min_ref_value`]" class="ds-field-error">{{ form.errors[`parameters.${index}.min_ref_value`] }}</p>
            </div>
            <div class="ds-field-group min-w-0">
              <label :for="`profile-max-ref-value-${index}`" class="ds-field-label">Limite máximo</label>
              <BaseInput :id="`profile-max-ref-value-${index}`" v-model="parameter.max_ref_value" class="ds-field" type="number" step="any" :aria-invalid="Boolean(form.errors[`parameters.${index}.max_ref_value`])" />
              <p v-if="form.errors[`parameters.${index}.max_ref_value`]" class="ds-field-error">{{ form.errors[`parameters.${index}.max_ref_value`] }}</p>
            </div>
          </div>
          <div class="flex flex-wrap items-center justify-between gap-x-3 px-4 py-1 sm:px-5">
            <div class="text-xs" role="status">
              <p v-if="missingFields(parameter).length" class="pl-muted">Falta preencher · {{ missingFields(parameter).join(', ') }}</p>
              <p v-else-if="rangeInvalid(parameter)" class="ds-field-error">Verifique os limites.</p>
              <p v-else class="inline-flex items-center gap-1 text-[var(--pl-ok)]"><CheckCircleIcon class="size-4" aria-hidden="true" />Campos obrigatórios preenchidos</p>
            </div>
            <ToggleField v-model="parameter.count" :id="`profile-parameter-count-${index}`" class="px-0" label="Incluir no preço do perfil" />
          </div>
          <details class="px-4 pb-2 sm:px-5" :open="Boolean(rowErrors(index).length)">
            <summary class="ds-link cursor-pointer py-2 text-sm">Métodos, referências e acreditação</summary>
            <div v-if="rowErrors(index).length" role="alert" tabindex="-1">
              <p v-for="message in rowErrors(index)" :key="message" class="ds-field-error">{{ message }}</p>
            </div>
            <div class="mt-3 grid gap-5 pb-3 lg:grid-cols-6">
              <div class="ds-field-group min-w-0 lg:col-span-2">
                <label :for="`profile-optimal-analysis-time-${index}`" class="ds-field-label"><ClockIcon class="inline h-4 w-4" /> Prazo óptimo</label>
                <BaseInput :id="`profile-optimal-analysis-time-${index}`" v-model="parameter.optimal_analysis_time" class="ds-field" type="text" readonly placeholder="Definido no parâmetro" />
              </div>
              <div class="ds-field-group min-w-0 lg:col-span-4">
                <label :for="`profile-ref-val-origin-${index}`" class="ds-field-label"><ScaleIcon class="inline h-4 w-4" /> Origem da referência</label>
                <BaseInput :id="`profile-ref-val-origin-${index}`" v-model="parameter.ref_val_origin" class="ds-field" type="text" placeholder="Norma, método ou população" />
                <p v-if="form.errors[`parameters.${index}.ref_val_origin`]" class="ds-field-error">{{ form.errors[`parameters.${index}.ref_val_origin`] }}</p>
              </div>
              <div class="ds-field-group lg:col-span-6">
                <label :id="`profile-label-formula-id-${index}`" :for="`profile-formula-id-${index}`" class="ds-field-label"><CalculatorIcon class="inline h-4 w-4" /> Fórmula</label>
                <Combobox :id="`profile-formula-id-${index}`" :aria-labelledby="`profile-label-formula-id-${index}`" v-model="parameter.formula_id" :load-options="loadFormulas" :has-error="Boolean(form.errors[`parameters.${index}.formula_id`])" placeholder="Opcional" />
                <p v-if="form.errors[`parameters.${index}.formula_id`]" class="ds-field-error">{{ form.errors[`parameters.${index}.formula_id`] }}</p>
              </div>

              <div class="ds-field-group lg:col-span-2">
                <label :id="`profile-label-protocol-id-${index}`" :for="`profile-protocol-id-${index}`" class="ds-field-label">Protocolo / método</label>
                <Combobox :id="`profile-protocol-id-${index}`" :aria-labelledby="`profile-label-protocol-id-${index}`" v-model="parameter.protocol_id" :load-options="loadProtocols" placeholder="Opcional" />
              </div>
              <div class="ds-field-group lg:col-span-2">
                <label :id="`profile-label-standard-id-${index}`" :for="`profile-standard-id-${index}`" class="ds-field-label"><DocumentCheckIcon class="inline h-4 w-4" /> Norma</label>
                <Combobox :id="`profile-standard-id-${index}`" :aria-labelledby="`profile-label-standard-id-${index}`" v-model="parameter.standard_id" :load-options="loadStandards" placeholder="Opcional" />
              </div>
              <div class="ds-field-group lg:col-span-2">
                <label :id="`profile-label-nwp-id-${index}`" :for="`profile-nwp-id-${index}`" class="ds-field-label">Procedimento interno</label>
                <Combobox :id="`profile-nwp-id-${index}`" :aria-labelledby="`profile-label-nwp-id-${index}`" v-model="parameter.nwp_id" :load-options="loadNwps" placeholder="Opcional" />
              </div>

              <div class="ds-field-group lg:col-span-6">
                <label :for="`profile-dilutions-${index}`" class="ds-field-label">{{ form.category_id?.value === 1 ? 'Analitos' : $t('gestlab.general.labels.profiles.dilutions') }}</label>
                <BaseInput :id="`profile-dilutions-${index}`" v-model="parameter.dilutions" class="ds-field" type="text" :placeholder="form.category_id?.value === 1 ? 'Lista de analitos' : 'Plano geral de diluição'" />
              </div>

              <div v-if="form.category_id?.value === 2" class="lg:col-span-6">
                <div class="flex items-center justify-between gap-3">
                  <div>
                    <p class="ds-field-label">Etapas de diluição</p>
                    <p class="ds-field-hint">Registe quantidade e proporção para execução consistente na bancada.</p>
                  </div>
                  <button type="button" class="ds-button ds-button-secondary" @click="addDilution(parameter)">
                    <PlusIcon class="h-4 w-4" />
                    Etapa
                  </button>
                </div>
                <div v-if="parameter.extra_data?.dilutions?.length" class="mt-3 overflow-hidden rounded-lg border border-[var(--ds-border)]">
                  <div v-for="(dilution, dilutionIndex) in parameter.extra_data.dilutions" :key="dilutionIndex" class="grid gap-3 border-b border-[var(--ds-border)] p-3 last:border-b-0 sm:grid-cols-[1fr_1fr_auto]">
                    <BaseInput label="Quantidade" v-model="dilution.quantity" class="ds-field" type="text" placeholder="Quantidade" />
                    <BaseInput label="Proporção" v-model="dilution.ratio" class="ds-field" type="text" placeholder="Proporção" />
                    <button type="button" class="ds-table-action ds-table-action-danger" title="Remover etapa" :aria-label="'Remover etapa ' + (dilutionIndex + 1)" @click="parameter.extra_data.dilutions.splice(dilutionIndex, 1)">
                      <TrashIcon class="h-4 w-4" />
                      <span class="sr-only">Remover etapa</span>
                    </button>
                  </div>
                </div>
              </div>

              <div class="lg:col-span-6 overflow-hidden rounded-lg border border-[var(--ds-border)] bg-[var(--ds-panel-subtle)]">
                <ToggleField v-model="parameter.accredited" :id="`profile-parameter-accredited-${index}`" label="Ensaio acreditado" description="Incluído no âmbito de acreditação do laboratório. Não se aplica a ensaios subcontratados. O relatório de ensaio assinala os ensaios fora do âmbito." />
              </div>
              <div class="ds-field-group lg:col-span-3">
                <label class="ds-field-label" :for="`profile-parameter-subcontractor-${index}`">Laboratório subcontratado</label>
                <BaseInput :id="`profile-parameter-subcontractor-${index}`" v-model="parameter.subcontractor" class="ds-field" type="text" maxlength="255" placeholder="Vazio quando o ensaio é feito pelo laboratório" />
                <p v-if="form.errors[`parameters.${index}.subcontractor`]" class="ds-field-error">{{ form.errors[`parameters.${index}.subcontractor`] }}</p>
              </div>
              <div class="ds-field-group lg:col-span-3">
                <label class="ds-field-label" :for="`profile-parameter-coverage-${index}`">Factor de expansão da incerteza (k)</label>
                <BaseInput :id="`profile-parameter-coverage-${index}`" v-model="parameter.uncertainty_coverage_factor" class="ds-field" type="number" step="0.01" min="1" max="10" placeholder="Ex.: 2" />
                <p v-if="form.errors[`parameters.${index}.uncertainty_coverage_factor`]" class="ds-field-error">{{ form.errors[`parameters.${index}.uncertainty_coverage_factor`] }}</p>
              </div>
            </div>
          </details>
        </article>
        <div v-if="form.parameters.length > 5" class="flex flex-wrap items-center justify-between gap-3 text-sm">
          <span class="pl-muted">{{ completeCount }} de {{ form.parameters.length }} preenchidos</span>
          <button v-if="windowed.next" type="button" class="ds-link min-h-10" @click="showRow(windowed.next.index)">Ver ensaios seguintes</button>
          <button v-else-if="windowed.nextPending" type="button" class="ds-link min-h-10" @click="showRow(windowed.nextPending.index)">Rever pendências</button>
        </div>
      </div>
    </section>
  </div>
</template>
