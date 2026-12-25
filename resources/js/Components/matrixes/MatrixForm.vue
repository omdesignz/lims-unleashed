<script setup>
import ToggleField from "@/Components/base/ToggleField.vue";
import Combobox from "@/Components/combobox.vue";
import { createMatrixProfileFromRecord } from "@/Components/matrixes/matrixFormData";
import { parameterCoverage } from "@/Support/analysisRequest.mjs";
import { loadSelectOptions, optionMappers } from "@/Utils/selectOptions";
import {
  Banknote as BanknotesIcon,
  ClipboardList as ClipboardDocumentListIcon,
  IdCard as IdentificationIcon,
} from "@lucide/vue";
import { computed, watch } from "vue";

const props = defineProps({
  form: { type: Object, required: true },
});

const selectedProfiles = computed(() => props.form.profiles.map(row => row.profile_id).filter(Boolean));
const departmentId = computed(() => selectedProfiles.value.find(item => item.department_id)?.department_id);
const coverage = computed(() => parameterCoverage(selectedProfiles.value));

const totalPrice = computed(() => props.form.profiles.reduce((total, profile) => {
  return total + Number(profile.profile_id?.parameters_price ?? profile.profile_id?.price ?? profile.price ?? 0);
}, 0));

const duplicateProfileLabels = computed(() => {
  const counts = new Map();

  props.form.profiles.forEach((profile) => {
    const id = profile.profile_id?.value;
    if (id) counts.set(id, (counts.get(id) || 0) + 1);
  });

  return props.form.profiles
    .filter((profile) => profile.profile_id?.value && counts.get(profile.profile_id.value) > 1)
    .map((profile) => profile.profile_id?.label)
    .filter((label, index, labels) => label && labels.indexOf(label) === index);
});

const departmentNames = computed(() => [...new Set(props.form.profiles
  .map((profile) => profile.profile_id?.department_name)
  .filter(Boolean))]);

const profilesWithoutActiveParameters = computed(() => props.form.profiles
  .filter((profile) => profile.profile_id && Number(profile.profile_id.active_parameter_count || 0) === 0)
  .map((profile) => profile.profile_id?.label)
  .filter(Boolean));

const governanceIssues = computed(() => {
  const issues = [];

  if (duplicateProfileLabels.value.length) {
    issues.push(`Perfis repetidos: ${duplicateProfileLabels.value.join(", ")}.`);
  }

  if (new Set(selectedProfiles.value.map(item => item.department_id).filter(Boolean)).size > 1) {
    issues.push(`Departamentos misturados: ${departmentNames.value.join(", ")}.`);
  }

  if (profilesWithoutActiveParameters.value.length) {
    issues.push(`Perfis sem parâmetros activos: ${profilesWithoutActiveParameters.value.join(", ")}.`);
  }

  if (props.form.profiles.some((profile) => profile.profile_id && !profile.profile_id.department_id)) {
    issues.push("Todos os perfis devem estar ligados a uma categoria com departamento definido.");
  }

  if (!props.form.profiles.length) {
    issues.push("Adicione pelo menos um perfil para definir o âmbito da matriz.");
  }

  return issues;
});

const commercialVariance = computed(() => Number(props.form.fixed_price || 0) - totalPrice.value);

watch(totalPrice, (price) => {
  props.form.price = price;
}, { immediate: true });

watch(() => props.form.charge_tax, (chargeTax) => {
  if (chargeTax) {
    props.form.exemption_id = null;
    props.form.exemption_code = null;
    return;
  }

  props.form.tax_id = null;
  props.form.tax_percentage = 0;
});

function profileOption(item) {
  return {
    ...item,
    value: item.id,
    optionDetail: item.parameters?.map(parameter => parameter.name).join(" · "),
    label: [item.code, item.name].filter(Boolean).join(" - ") || `Perfil #${item.id}`,
    price: Number(item.parameters_price ?? item.price ?? 0),
    parameters_price: Number(item.parameters_price ?? item.price ?? 0),
    active_parameter_count: Number(item.active_parameter_count || 0),
    total_parameter_count: Number(item.total_parameter_count || 0),
  };
}

function loadProfiles(query, setOptions) {
  return loadSelectOptions("/profiles/getProfile", query, setOptions, profileOption, {
    for_matrix: 1, department_id: departmentId.value,
  });
}

function loadExemptions(query, setOptions) {
  return loadSelectOptions("/taxexemptions/getExemption", query, setOptions, optionMappers.code);
}

function loadTaxTypes(query, setOptions) {
  return loadSelectOptions(
    "/taxtypes/getTaxType",
    query,
    setOptions,
    (item) => ({ value: item.id, label: item.name, percent: Number(item.percent || 0) }),
  );
}

function setProfiles(selected) {
  props.form.profiles = selected.map(profile_id => createMatrixProfileFromRecord({ profile_id }));
  const keys = Object.keys(props.form.errors).filter(key => key.startsWith("profiles"));
  if (keys.length) props.form.clearErrors(...keys);
}

function selectTaxType(taxType) {
  props.form.tax_id = taxType;
  props.form.tax_percentage = Number(taxType?.percent || 0);
}

function formatCurrency(value) {
  return new Intl.NumberFormat("pt-PT", {
    style: "currency",
    currency: "AOA",
    minimumFractionDigits: 2,
  }).format(Number(value || 0));
}
</script>

<template>
  <div class="divide-y divide-[var(--ds-border)]">
    <section class="px-5 py-5 sm:px-6">
      <div class="mb-5 flex items-start gap-3">
        <IdentificationIcon class="mt-1 h-5 w-5 shrink-0 text-[rgb(var(--primary-700-rgb))] dark:text-cyan-200" />
        <div>
          <p class="ds-kicker">Identidade e catálogo</p>
          <h2 class="ds-heading mt-1 text-base">Matriz de serviço</h2>
          <p class="ds-copy mt-1 text-sm">Defina a matriz comercial usada para agrupar perfis compatíveis no registo de produtos e amostras.</p>
        </div>
      </div>

      <div class="grid gap-5 lg:grid-cols-2">
        <div class="ds-field-group">
          <label for="matrix-code" class="ds-field-label">Código <span class="ds-field-required">*</span></label>
          <BaseInput id="matrix-code" v-model="form.code" type="text" class="ds-field font-mono" :aria-invalid="Boolean(form.errors.code)" placeholder="Ex.: MAT-AGUA" />
          <p v-if="form.errors.code" class="ds-field-error">{{ form.errors.code }}</p>
        </div>
        <div class="ds-field-group">
          <label for="matrix-fixed-price" class="ds-field-label">Preço fixo <span class="ds-field-required">*</span></label>
          <BaseInput id="matrix-fixed-price" v-model.number="form.fixed_price" type="number" min="0" step="0.01" class="ds-field" :aria-invalid="Boolean(form.errors.fixed_price)" />
          <p v-if="form.errors.fixed_price" class="ds-field-error">{{ form.errors.fixed_price }}</p>
        </div>
        <div class="ds-field-group lg:col-span-2">
          <label for="matrix-description" class="ds-field-label">Descrição operacional</label>
          <textarea id="matrix-description" v-model="form.description" rows="2" class="ds-field resize-y" :aria-invalid="Boolean(form.errors.description)" placeholder="Tipo de amostra, aplicação ou restrições de utilização" />
          <p v-if="form.errors.description" class="ds-field-error">{{ form.errors.description }}</p>
        </div>
      </div>

      <dl class="mt-5 grid overflow-hidden rounded-lg border border-[var(--ds-border)] bg-[var(--ds-panel-subtle)] sm:grid-cols-3">
        <div class="border-b border-[var(--ds-border)] p-4 sm:border-b-0 sm:border-r">
          <dt class="text-xs font-bold uppercase text-[var(--ds-text-soft)]">Preço composto</dt>
          <dd class="mt-2 text-lg font-bold text-[var(--ds-text)]">{{ formatCurrency(totalPrice) }}</dd>
        </div>
        <div class="border-b border-[var(--ds-border)] p-4 sm:border-b-0 sm:border-r">
          <dt class="text-xs font-bold uppercase text-[var(--ds-text-soft)]">Preço fixo</dt>
          <dd class="mt-2 text-lg font-bold text-[var(--ds-text)]">{{ formatCurrency(form.fixed_price) }}</dd>
        </div>
        <div class="p-4">
          <dt class="text-xs font-bold uppercase text-[var(--ds-text-soft)]">Diferença comercial</dt>
          <dd :class="['mt-2 text-lg font-bold', commercialVariance < 0 ? 'text-rose-700 dark:text-rose-200' : 'text-[var(--ds-text)]']">{{ formatCurrency(commercialVariance) }}</dd>
        </div>
      </dl>
    </section>

    <section class="space-y-4 px-5 py-5 sm:px-6">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 class="ds-heading flex gap-2 text-base"><ClipboardDocumentListIcon class="size-5" aria-hidden="true" />Perfis da matriz</h2>
          <p class="ds-copy mt-1 text-sm">O primeiro perfil define o departamento. A pesquisa mostra os perfis compatíveis com parâmetros activos.</p>
        </div>
        <span v-if="departmentNames.length" class="ds-chip">{{ departmentNames.join(' · ') }}</span>
      </div>
      <Combobox :key="departmentId || 'all'" multiple :preview-count="3" :model-value="selectedProfiles" :load-options="loadProfiles"
        title-label="Seleccionar perfis" placeholder="Pesquisar por nome, código ou parâmetro"
        no-results-label="Sem outros perfis compatíveis" :has-error="Boolean(form.errors.profiles)" @update:model-value="setProfiles" />
      <p v-if="form.errors.profiles" class="ds-field-error" role="alert">{{ form.errors.profiles }}</p>
      <p v-for="issue in governanceIssues" :key="issue" class="text-sm" :class="form.profiles.length ? 'ds-field-error' : 'pl-muted'">{{ issue }}</p>
      <div v-if="form.profiles.length" class="space-y-2 border-l-2 border-[var(--pl-accent)] pl-4" aria-live="polite">
        <p class="text-sm font-bold">{{ selectedProfiles.length }} {{ selectedProfiles.length === 1 ? 'perfil' : 'perfis' }} · {{ coverage.parameters.length }} {{ coverage.parameters.length === 1 ? 'parâmetro' : 'parâmetros distintos' }}</p>
        <p class="ds-copy text-sm wrap-anywhere">{{ coverage.parameters.map(item => item.name).join(' · ') }}</p>
        <p v-if="coverage.overlap" class="pl-muted text-xs">Há parâmetros comuns a vários perfis. A cobertura conta cada parâmetro uma vez e o preço soma os perfis seleccionados.</p>
      </div>
      <ul class="divide-y divide-[var(--pl-line)]">
        <li v-for="(row, index) in form.profiles" :key="row.profile_id?.value ?? index" class="flex items-start justify-between gap-3 py-3 text-sm">
          <div class="min-w-0 wrap-anywhere">
            <strong>{{ row.profile_id?.label }}</strong>
            <p class="pl-muted mt-1">{{ [row.profile_id?.category_name, row.profile_id?.parameters?.map(parameter => parameter.name).join(', ')].filter(Boolean).join(' · ') }}</p>
            <p v-if="form.errors[`profiles.${index}.profile_id`]" class="ds-field-error">{{ form.errors[`profiles.${index}.profile_id`] }}</p>
          </div>
          <span class="pl-num shrink-0 font-semibold">{{ formatCurrency(row.price) }}</span>
        </li>
      </ul>
      <button v-if="form.profiles.length && commercialVariance !== 0" type="button" class="ds-button ds-button-secondary" @click="form.fixed_price = totalPrice">
        Usar {{ formatCurrency(totalPrice) }} como preço fixo
      </button>
    </section>

    <section class="px-5 py-5 sm:px-6">
      <div class="mb-5 flex items-start gap-3">
        <BanknotesIcon class="mt-1 h-5 w-5 shrink-0 text-[rgb(var(--primary-700-rgb))] dark:text-cyan-200" />
        <div>
          <p class="ds-kicker">Fiscalidade</p>
          <h2 class="ds-heading mt-1 text-base">Imposto e isenção</h2>
          <p class="ds-copy mt-1 text-sm">Mantenha a regra fiscal explícita para propostas, cotações e facturação.</p>
        </div>
      </div>

      <div class="overflow-hidden rounded-lg border border-[var(--ds-border)] bg-[var(--ds-panel-subtle)] divide-y divide-[var(--ds-border)]">
        <ToggleField v-model="form.charge_tax" id="matrix-charge-tax" label="Aplicar imposto" description="Usa uma categoria fiscal e a respectiva percentagem na comercialização desta matriz." />
        <ToggleField v-model="form.withhold_tax" id="matrix-withhold-tax" label="Sujeito a retenção" description="Indica que a matriz participa no cálculo de retenção aplicável ao documento comercial." />
      </div>

      <div class="mt-5 grid gap-5 lg:grid-cols-2">
        <div v-if="form.charge_tax" class="ds-field-group">
          <label for="matrix-tax" class="ds-field-label">Categoria fiscal <span class="ds-field-required">*</span></label>
          <Combobox id="matrix-tax" :model-value="form.tax_id" :load-options="loadTaxTypes" :has-error="Boolean(form.errors.tax_id)" placeholder="Seleccione o imposto" @update:model-value="selectTaxType" />
          <p v-if="form.errors.tax_id" class="ds-field-error">{{ form.errors.tax_id }}</p>
        </div>
        <div v-if="form.charge_tax" class="ds-field-group">
          <label for="matrix-tax-percentage" class="ds-field-label">Percentagem</label>
          <BaseInput id="matrix-tax-percentage" :value="form.tax_percentage" type="text" class="ds-field" readonly />
        </div>
        <div v-else class="ds-field-group lg:col-span-2">
          <label for="matrix-exemption" class="ds-field-label">Motivo de isenção <span class="ds-field-required">*</span></label>
          <Combobox id="matrix-exemption" v-model="form.exemption_id" :load-options="loadExemptions" :has-error="Boolean(form.errors.exemption_id)" placeholder="Seleccione a isenção" />
          <p v-if="form.errors.exemption_id" class="ds-field-error">{{ form.errors.exemption_id }}</p>
        </div>
      </div>
    </section>

  </div>
</template>
