<script setup>
import Combobox from "@/Components/combobox.vue";
import FinancialObservationForm from "@/Components/documents/FinancialObservationForm.vue";
import PageHeader from "@/Components/plano/PageHeader.vue";
import NextStepBar from "@/Components/plano/NextStepBar.vue";
import { Link, useForm } from "@inertiajs/vue3";
import {
  Banknote as BanknotesIcon,
  Building as BuildingOfficeIcon,
  BadgeCheck as CheckBadgeIcon,
  Box as CubeIcon,
  FileCheck as DocumentCheckIcon,
  MapPin as MapPinIcon,
  Plus as PlusIcon,
  Trash2 as TrashIcon,
  Truck as TruckIcon,
} from "@lucide/vue";
import { computed, nextTick, ref, watch } from "vue";
import { loadSelectOptions, optionMappers } from "@/Utils/selectOptions";
import { useCustomerSiteOptions } from "@/Composables/useCustomerSiteOptions";

const props = defineProps({
  kind: { type: String, required: true, validator: (value) => ["import", "export"].includes(value) },
  record: { type: Object, default: null },
});

const source = props.record?.data || props.record || {};
const isImport = computed(() => props.kind === "import");
const isEditing = computed(() => Boolean(source.id));
const observationsOnly = computed(() => isEditing.value && Boolean(source.invoice_id || source.invoiced));
const config = computed(() => isImport.value
  ? {
      title: "Certificado de importação",
      routePrefix: "importcertificates",
      routeParameter: "importcertificate",
    }
  : {
      title: "Certificado de exportação",
      routePrefix: "exportcertificates",
      routeParameter: "exportcertificate",
    });

function option(value, label, fallback) {
  return value ? { value, label: label || `${fallback} #${value}` } : null;
}

function emptyItem() {
  return isImport.value
    ? { product_id: null, qty: 0, origin: "", validity: "", lot: "", bl_no: "" }
    : { product_id: null, qty: 0 };
}

const existingItems = (source.items || []).map((item) => ({
  ...(isImport.value && { origin: item.origin, validity: item.validity, lot: item.lot, bl_no: item.bl_no }),
  qty: item.qty,
  product_id: option(item.product_id, item.product, "Produto"),
}));

const form = useForm(isImport.value
  ? {
      date: source.date || "",
      trans_type_id: option(source.trans_type_id, source.trans_type, "Transporte"),
      port_exit: source.port_exit || "",
      port_entry: source.port_entry || "",
      destination_country_id: option(source.destination_country_id, source.destination_country, "País"),
      importer_id: option(source.importer_id, source.importer, "Importador"),
      importer_warehouse_id: option(source.importer_warehouse_id, source.importer_warehouse, "Armazém"),
      exporter_id: option(source.exporter_id, source.exporter, "Exportador"),
      exporter_warehouse_id: option(source.exporter_warehouse_id, source.exporter_warehouse, "Armazém"),
      currency_id: option(source.currency_id, source.currency, "Moeda"),
      cost_freight: source.cost_freight ?? 0,
      cost_insurance: source.cost_insurance ?? 0,
      cost_final: source.cost_final ?? 0,
      vat: source.vat ?? 0,
      vat_cost: source.vat_cost ?? 0,
      authorized_personnel: source.authorized_personnel || "",
      obs: source.obs || "",
      items: existingItems.length ? existingItems : [emptyItem()],
    }
  : {
      date: source.date || "",
      expedition_date: source.expedition_date || "",
      exporter_id: option(source.exporter_id, source.exporter, "Exportador"),
      exporter_warehouse_id: option(source.exporter_warehouse_id, source.exporter_warehouse, "Armazém"),
      trans_type_id: option(source.trans_type_id, source.trans_type, "Transporte"),
      country_origin_id: option(source.country_origin_id, source.country_origin, "País"),
      origin_city: source.origin_city || "",
      country_destination_id: option(source.country_destination_id, source.country_destination, "País"),
      destination_city: source.destination_city || "",
      expedition_location: source.expedition_location || "",
      authorized_personnel: source.authorized_personnel || "",
      obs: source.obs || "",
      items: existingItems.length ? existingItems : [emptyItem()],
    });

const { loadWarehouses: loadImporterWarehouses, loadingWarehouses: loadingImporterWarehouses } =
  useCustomerSiteOptions(form, "importer_id", "importer_warehouse_id");
const { loadWarehouses: loadExporterWarehouses, loadingWarehouses: loadingExporterWarehouses } =
  useCustomerSiteOptions(form, "exporter_id", "exporter_warehouse_id");
let nextLineKey = 0;
const lineKeys = ref(form.items.map(() => nextLineKey++));
const productsTitle = computed(() => {
  const count = form.items.filter(item => item.product_id?.value).length;
  return count === 1 ? "1 produto" : `${count} produtos`;
});
const number = new Intl.NumberFormat("pt-AO", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const totalQuantity = computed(() => form.items.reduce((sum, item) => sum + Number(item.qty), 0));
const totalCost = computed(() => [form.cost_freight, form.cost_insurance, form.cost_final, form.vat_cost]
  .reduce((sum, value) => sum + Math.round(Number(value) * 100), 0) / 100);

if (isImport.value) {
  watch(() => [form.cost_final, form.vat], ([cost, vat]) => {
    const cents = Math.round(Number(cost) * 100);
    const rate = Math.round(Number(vat) * 100);
    form.vat_cost = (Math.round(cents * rate / 10000) / 100).toFixed(2);
  });
}

const loadImporters = (query, set) => loadSelectOptions(route("customers.getCustomer"), query, set, optionMappers.name, { type: "importer" });
const loadExporters = (query, set) => loadSelectOptions(route("customers.getCustomer"), query, set, optionMappers.name, { type: "exporter" });
const loadTransportTypes = (query, set) => loadSelectOptions(route("transportcategories.getTransportCategory"), query, set);
const loadCountries = (query, set) => loadSelectOptions(route("countries.getCountry"), query, set);
const loadCurrencies = (query, set) => loadSelectOptions(route("currencies.getCurrency"), query, set, row => ({
  value: row.id, label: [row.code, row.name].filter(Boolean).join(" · "),
}));
const loadProducts = (query, set) => loadSelectOptions(route("phytosanitary_products.getPhytosanitaryProduct"), query, set);

async function addItem() {
  if (form.items.length >= 100) return;
  form.items.push(emptyItem());
  lineKeys.value.push(nextLineKey++);
  form.clearErrors("items");
  await nextTick();
  document.getElementById(`certificate-product-${lineKeys.value.at(-1)}`)?.focus();
}

async function removeItem(index) {
  form.items.splice(index, 1);
  lineKeys.value.splice(index, 1);
  const affected = Object.keys(form.errors).filter(key => key.startsWith("items.") && Number(key.split(".")[1]) >= index);
  if (affected.length) form.clearErrors(...affected);
  await nextTick();
  const remaining = Math.min(index, form.items.length - 1);
  document.getElementById(remaining < 0 ? "certificate-add-product" : `certificate-product-${lineKeys.value[remaining]}`)?.focus();
}

function submit() {
  if (form.processing || observationsOnly.value) return;
  const options = {
    preserveScroll: true,
    preserveState: true,
    onError: () => nextTick(() => document.querySelector("#trade-certificate [aria-invalid=true]")?.focus()),
    onSuccess: () => {
      if (!isEditing.value) {
        form.reset();
        lineKeys.value = [nextLineKey++];
      } else {
        form.defaults();
      }
    },
    onNetworkError: () => form.setError('request', 'Ligação interrompida. Os dados foram preservados. Tente novamente.'),
    onHttpException: () => form.setError('request', 'Não foi possível guardar. Os dados foram preservados. Tente novamente.'),
  };

  try {
    if (isEditing.value) {
      form.put(route(`${config.value.routePrefix}.update`, {
        [config.value.routeParameter]: source.id,
      }), options);
      return;
    }

    form.post(route(`${config.value.routePrefix}.store`), options);
  } catch {
    form.setError('request', 'Não foi possível iniciar o pedido. Os dados foram preservados. Tente novamente.');
  }
}
</script>

<template>
  <div :class="{ 'pl-page': !observationsOnly }" :data-template="observationsOnly ? undefined : 'form'">
  <FinancialObservationForm v-if="observationsOnly" :kind="`${kind}_certificate`" :record="record" />
  <form v-else id="trade-certificate" class="min-w-0 space-y-6 overflow-x-clip" @submit.prevent="submit">
    <p v-if="form.errors.request" role="alert" class="ds-field-error">{{ form.errors.request }}</p>
    <PageHeader
      :trail="[{ title: isImport ? 'Certificados de importação' : 'Certificados de exportação', url: route(`${config.routePrefix}.index`) }, { title: isEditing ? 'Editar' : 'Novo' }]"
      :title="isEditing ? `Editar ${config.title.toLowerCase()}` : `Novo ${config.title.toLowerCase()}`"
      :lede="source.cert_no ? `Referência ${source.cert_no}` : 'Identifique as partes, o percurso e os produtos.'"
    />

    <section class="ds-panel overflow-hidden">
      <header class="border-b border-[var(--ds-border)] bg-[var(--ds-panel-subtle)] px-5 py-4 sm:px-6">
        <div class="flex items-center gap-3">
          <DocumentCheckIcon class="h-5 w-5 text-[rgb(var(--primary-700-rgb))] dark:text-cyan-200" />
          <div>
            <h2 class="text-sm font-bold text-[var(--ds-text)]">Identificação e responsabilidade</h2>
            <p class="ds-copy mt-1 text-xs">Datas de emissão, transporte e responsável autorizado.</p>
          </div>
        </div>
      </header>
      <div class="grid gap-4 px-5 py-5 sm:grid-cols-2 sm:px-6 xl:grid-cols-4">
        <div class="ds-field-group">
          <label for="certificate-date" class="ds-field-label">Data do certificado <span class="ds-field-required" aria-hidden="true">*</span></label>
          <DateTimePicker id="certificate-date" v-model="form.date" type="date" class="ds-field" :aria-invalid="Boolean(form.errors.date)" required />
          <p v-if="form.errors.date" class="ds-field-error">{{ form.errors.date }}</p>
        </div>
        <div v-if="!isImport" class="ds-field-group">
          <label for="certificate-expedition-date" class="ds-field-label">Data de expedição <span class="ds-field-required" aria-hidden="true">*</span></label>
          <DateTimePicker id="certificate-expedition-date" v-model="form.expedition_date" type="date" class="ds-field" :aria-invalid="Boolean(form.errors.expedition_date)" required />
          <p v-if="form.errors.expedition_date" class="ds-field-error">{{ form.errors.expedition_date }}</p>
        </div>
        <div class="ds-field-group">
          <label for="certificate-trans_type_id" class="ds-field-label">Tipo de transporte <span class="ds-field-required" aria-hidden="true">*</span></label>
          <Combobox id="certificate-trans_type_id" v-model="form.trans_type_id" :has-error="form.errors.trans_type_id" :load-options="loadTransportTypes" placeholder="Seleccionar transporte" />
          <p v-if="form.errors.trans_type_id" class="ds-field-error">{{ form.errors.trans_type_id }}</p>
        </div>
        <div class="ds-field-group">
          <label for="certificate-authorized-person" class="ds-field-label">Responsável autorizado <span class="ds-field-required" aria-hidden="true">*</span></label>
          <BaseInput id="certificate-authorized-person" v-model="form.authorized_personnel" type="text" class="ds-field" :aria-invalid="Boolean(form.errors.authorized_personnel)" required />
          <p v-if="form.errors.authorized_personnel" class="ds-field-error">{{ form.errors.authorized_personnel }}</p>
        </div>
      </div>
    </section>

    <section class="ds-panel overflow-hidden">
      <header class="border-b border-[var(--ds-border)] bg-[var(--ds-panel-subtle)] px-5 py-4 sm:px-6">
        <div class="flex items-center gap-3">
          <BuildingOfficeIcon class="h-5 w-5 text-[rgb(var(--primary-700-rgb))] dark:text-cyan-200" />
          <div>
            <h2 class="text-sm font-bold text-[var(--ds-text)]">Partes comerciais</h2>
            <p class="ds-copy mt-1 text-xs">Entidades e instalações associadas ao movimento.</p>
          </div>
        </div>
      </header>
      <div class="grid gap-5 px-5 py-5 sm:px-6 lg:grid-cols-2">
        <div v-if="isImport" class="grid gap-4 sm:grid-cols-2">
          <div class="ds-field-group">
            <label for="certificate-importer_id" class="ds-field-label">Importador <span class="ds-field-required" aria-hidden="true">*</span></label>
            <Combobox id="certificate-importer_id" v-model="form.importer_id" :has-error="form.errors.importer_id" :load-options="loadImporters" placeholder="Seleccionar importador" />
            <p v-if="form.errors.importer_id" class="ds-field-error">{{ form.errors.importer_id }}</p>
          </div>
          <div class="ds-field-group">
            <label for="certificate-importer_warehouse_id" class="ds-field-label">Armazém do importador <span class="ds-field-required" aria-hidden="true">*</span></label>
            <Combobox id="certificate-importer_warehouse_id" :key="form.importer_id?.value" v-model="form.importer_warehouse_id" input-label="Armazém do importador" :disable-input="!form.importer_id" :loading="loadingImporterWarehouses" :has-error="form.errors.importer_warehouse_id" :load-options="loadImporterWarehouses" placeholder="Seleccionar armazém" />
            <p v-if="form.errors.importer_warehouse_id" class="ds-field-error">{{ form.errors.importer_warehouse_id }}</p>
          </div>
        </div>
        <div class="grid gap-4 sm:grid-cols-2" :class="!isImport ? 'lg:col-span-2' : ''">
          <div class="ds-field-group">
            <label for="certificate-exporter_id" class="ds-field-label">Exportador <span class="ds-field-required" aria-hidden="true">*</span></label>
            <Combobox id="certificate-exporter_id" v-model="form.exporter_id" :has-error="form.errors.exporter_id" :load-options="loadExporters" placeholder="Seleccionar exportador" />
            <p v-if="form.errors.exporter_id" class="ds-field-error">{{ form.errors.exporter_id }}</p>
          </div>
          <div class="ds-field-group">
            <label for="certificate-exporter_warehouse_id" class="ds-field-label">Armazém do exportador <span class="ds-field-required" aria-hidden="true">*</span></label>
            <Combobox id="certificate-exporter_warehouse_id" :key="form.exporter_id?.value" v-model="form.exporter_warehouse_id" input-label="Armazém do exportador" :disable-input="!form.exporter_id" :loading="loadingExporterWarehouses" :has-error="form.errors.exporter_warehouse_id" :load-options="loadExporterWarehouses" placeholder="Seleccionar armazém" />
            <p v-if="form.errors.exporter_warehouse_id" class="ds-field-error">{{ form.errors.exporter_warehouse_id }}</p>
          </div>
        </div>
      </div>
    </section>

    <section class="ds-panel overflow-hidden">
      <header class="border-b border-[var(--ds-border)] bg-[var(--ds-panel-subtle)] px-5 py-4 sm:px-6">
        <div class="flex items-center gap-3">
          <TruckIcon class="h-5 w-5 text-[rgb(var(--primary-700-rgb))] dark:text-cyan-200" />
          <div>
            <h2 class="text-sm font-bold text-[var(--ds-text)]">Percurso logístico</h2>
            <p class="ds-copy mt-1 text-xs">Origem, destino e pontos de passagem declarados.</p>
          </div>
        </div>
      </header>

      <div v-if="isImport" class="grid gap-4 px-5 py-5 sm:grid-cols-2 sm:px-6 xl:grid-cols-3">
        <div class="ds-field-group">
          <label for="certificate-port-exit" class="ds-field-label">Porto de saída <span class="ds-field-required" aria-hidden="true">*</span></label>
          <BaseInput id="certificate-port-exit" v-model="form.port_exit" type="text" class="ds-field" :aria-invalid="Boolean(form.errors.port_exit)" required />
          <p v-if="form.errors.port_exit" class="ds-field-error">{{ form.errors.port_exit }}</p>
        </div>
        <div class="ds-field-group">
          <label for="certificate-port-entry" class="ds-field-label">Porto de entrada <span class="ds-field-required" aria-hidden="true">*</span></label>
          <BaseInput id="certificate-port-entry" v-model="form.port_entry" type="text" class="ds-field" :aria-invalid="Boolean(form.errors.port_entry)" required />
          <p v-if="form.errors.port_entry" class="ds-field-error">{{ form.errors.port_entry }}</p>
        </div>
        <div class="ds-field-group">
          <label for="certificate-destination_country_id" class="ds-field-label">País de destino <span class="ds-field-required" aria-hidden="true">*</span></label>
          <Combobox id="certificate-destination_country_id" v-model="form.destination_country_id" :has-error="form.errors.destination_country_id" :load-options="loadCountries" placeholder="Seleccionar país" />
          <p v-if="form.errors.destination_country_id" class="ds-field-error">{{ form.errors.destination_country_id }}</p>
        </div>
      </div>

      <div v-else class="grid gap-4 px-5 py-5 sm:grid-cols-2 sm:px-6 xl:grid-cols-4">
        <div class="ds-field-group">
          <label for="certificate-country_origin_id" class="ds-field-label">País de origem <span class="ds-field-required" aria-hidden="true">*</span></label>
          <Combobox id="certificate-country_origin_id" v-model="form.country_origin_id" :has-error="form.errors.country_origin_id" :load-options="loadCountries" placeholder="Seleccionar país" />
          <p v-if="form.errors.country_origin_id" class="ds-field-error">{{ form.errors.country_origin_id }}</p>
        </div>
        <div class="ds-field-group">
          <label for="certificate-origin-city" class="ds-field-label">Cidade de origem <span class="ds-field-required" aria-hidden="true">*</span></label>
          <BaseInput id="certificate-origin-city" v-model="form.origin_city" type="text" class="ds-field" :aria-invalid="Boolean(form.errors.origin_city)" required />
          <p v-if="form.errors.origin_city" class="ds-field-error">{{ form.errors.origin_city }}</p>
        </div>
        <div class="ds-field-group">
          <label for="certificate-country_destination_id" class="ds-field-label">País de destino <span class="ds-field-required" aria-hidden="true">*</span></label>
          <Combobox id="certificate-country_destination_id" v-model="form.country_destination_id" :has-error="form.errors.country_destination_id" :load-options="loadCountries" placeholder="Seleccionar país" />
          <p v-if="form.errors.country_destination_id" class="ds-field-error">{{ form.errors.country_destination_id }}</p>
        </div>
        <div class="ds-field-group">
          <label for="certificate-destination-city" class="ds-field-label">Cidade de destino <span class="ds-field-required" aria-hidden="true">*</span></label>
          <BaseInput id="certificate-destination-city" v-model="form.destination_city" type="text" class="ds-field" :aria-invalid="Boolean(form.errors.destination_city)" required />
          <p v-if="form.errors.destination_city" class="ds-field-error">{{ form.errors.destination_city }}</p>
        </div>
        <div class="ds-field-group sm:col-span-2 xl:col-span-4">
          <label for="certificate-expedition-location" class="ds-field-label">Local de expedição <span class="ds-field-required" aria-hidden="true">*</span></label>
          <BaseInput id="certificate-expedition-location" v-model="form.expedition_location" type="text" class="ds-field" :aria-invalid="Boolean(form.errors.expedition_location)" required />
          <p v-if="form.errors.expedition_location" class="ds-field-error">{{ form.errors.expedition_location }}</p>
        </div>
      </div>
    </section>

    <section v-if="isImport" class="ds-panel overflow-hidden">
      <header class="border-b border-[var(--ds-border)] bg-[var(--ds-panel-subtle)] px-5 py-4 sm:px-6">
        <div class="flex items-center gap-3">
          <BanknotesIcon class="h-5 w-5 text-[rgb(var(--primary-700-rgb))] dark:text-cyan-200" />
          <div>
            <h2 class="text-sm font-bold text-[var(--ds-text)]">Valor declarado</h2>
            <p class="ds-copy mt-1 text-xs">Moeda, custos logísticos, mercadoria e imposto.</p>
          </div>
        </div>
      </header>
      <div class="grid gap-4 px-5 py-5 sm:grid-cols-2 sm:px-6 xl:grid-cols-3">
        <div class="ds-field-group">
          <label for="certificate-currency_id" class="ds-field-label">Moeda (opcional)</label>
          <Combobox id="certificate-currency_id" v-model="form.currency_id" :has-error="form.errors.currency_id" :load-options="loadCurrencies" placeholder="Seleccionar moeda" />
          <p v-if="form.errors.currency_id" class="ds-field-error">{{ form.errors.currency_id }}</p>
        </div>
        <div v-for="field in [
          { key: 'cost_freight', label: 'Frete' },
          { key: 'cost_insurance', label: 'Seguro' },
          { key: 'cost_final', label: 'Valor da mercadoria' },
          { key: 'vat', label: 'IVA (%)' },
        ]" :key="field.key" class="ds-field-group">
          <label :for="`certificate-${field.key}`" class="ds-field-label">{{ field.label }} <span class="ds-field-required" aria-hidden="true">*</span></label>
          <BaseInput :id="`certificate-${field.key}`" v-model.number="form[field.key]" type="number" min="0" :max="field.key === 'vat' ? 100 : 99999999.99" step="0.01" class="ds-field text-right tabular-nums" :aria-invalid="Boolean(form.errors[field.key])" required />
          <p v-if="form.errors[field.key]" class="ds-field-error">{{ form.errors[field.key] }}</p>
        </div>
        <div class="ds-field-group">
          <label for="certificate-vat-cost" class="ds-field-label">Valor do IVA</label>
          <BaseInput id="certificate-vat-cost" :value="number.format(form.vat_cost)" type="text" class="ds-field text-right tabular-nums" readonly />
          <p v-if="form.errors.vat_cost" class="ds-field-error">{{ form.errors.vat_cost }}</p>
        </div>
      </div>
      <div class="flex items-center justify-between gap-4 border-t border-[var(--ds-border-strong)] bg-[var(--ds-panel-subtle)] px-5 py-4 sm:px-6">
        <span class="text-sm font-bold text-[var(--ds-text)]">Total declarado</span>
        <span class="text-base font-bold tabular-nums text-[var(--ds-text)]">{{ number.format(totalCost) }}</span>
      </div>
    </section>

    <section class="ds-panel min-w-0 overflow-hidden">
      <header class="flex flex-col gap-3 border-b border-[var(--ds-border)] bg-[var(--ds-panel-subtle)] px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6">
        <div class="flex items-center gap-3">
          <CubeIcon class="h-5 w-5 text-[rgb(var(--primary-700-rgb))] dark:text-cyan-200" />
          <div>
            <h2 class="text-sm font-bold text-[var(--ds-text)]">Produtos certificados</h2>
            <p class="ds-copy mt-1 text-xs">Indique o produto e a quantidade de cada linha.</p>
          </div>
        </div>
      </header>

      <p v-if="form.errors.items" class="ds-field-error px-5 pt-4 sm:px-6" role="alert">{{ form.errors.items }}</p>
      <fieldset v-for="(item, index) in form.items" :key="lineKeys[index]" class="min-w-0 border-b border-[var(--ds-border)] p-5 sm:p-6">
        <legend class="sr-only">Produto {{ index + 1 }}</legend>
        <div class="mb-3 flex items-center justify-between gap-3">
          <h3 class="text-sm font-semibold">Produto {{ index + 1 }}</h3>
          <button type="button" class="ds-button ds-button-ghost" :aria-label="`Remover produto ${index + 1}`" @click="removeItem(index)">
            <TrashIcon class="size-4" aria-hidden="true" />
            Remover
          </button>
        </div>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          <div class="ds-field-group" :class="{ 'lg:col-span-2': !isImport }">
            <label :for="`certificate-product-${lineKeys[index]}`" class="ds-field-label">Produto <span class="ds-field-required" aria-hidden="true">*</span></label>
            <Combobox :id="`certificate-product-${lineKeys[index]}`" v-model="item.product_id" :aria-label="`Produto ${index + 1}`"
              :has-error="form.errors[`items.${index}.product_id`]" :load-options="loadProducts" placeholder="Seleccionar produto"
              :aria-describedby="form.errors[`items.${index}.product_id`] && `certificate-product-error-${index}`" />
            <p v-if="form.errors[`items.${index}.product_id`]" :id="`certificate-product-error-${index}`" class="ds-field-error">{{ form.errors[`items.${index}.product_id`] }}</p>
          </div>
          <BaseInput v-model.number="item.qty" label="Quantidade" type="number" min="0.01" max="99999999.99" step="0.01"
            class="text-right tabular-nums" :error="form.errors[`items.${index}.qty`]" required />
          <template v-if="isImport">
            <BaseInput v-model="item.origin" label="Origem" maxlength="255" :error="form.errors[`items.${index}.origin`]" />
            <DateTimePicker v-model="item.validity" label="Validade" type="date" :error="form.errors[`items.${index}.validity`]" />
            <BaseInput v-model="item.lot" label="Lote" maxlength="255" :error="form.errors[`items.${index}.lot`]" />
            <BaseInput v-model="item.bl_no" label="Conhecimento de embarque (BL)" maxlength="255" :error="form.errors[`items.${index}.bl_no`]" />
          </template>
        </div>
      </fieldset>
      <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-4 sm:px-6">
        <p class="text-sm tabular-nums" aria-live="polite">{{ productsTitle }} · {{ number.format(totalQuantity) }} un.</p>
        <button id="certificate-add-product" type="button" class="ds-button ds-button-secondary" @click="addItem" :disabled="form.items.length >= 100">
          <PlusIcon class="size-4" aria-hidden="true" />
          {{ form.items.length >= 100 ? "Limite de 100 produtos" : "Adicionar produto" }}
        </button>
      </div>
    </section>

    <section class="ds-panel overflow-hidden">
      <header class="border-b border-[var(--ds-border)] bg-[var(--ds-panel-subtle)] px-5 py-4 sm:px-6">
        <div class="flex items-center gap-3">
          <CheckBadgeIcon class="h-5 w-5 text-[rgb(var(--primary-700-rgb))] dark:text-cyan-200" />
          <div>
            <h2 class="text-sm font-bold text-[var(--ds-text)]">Facturação e observações</h2>
            <p class="ds-copy mt-1 text-xs">Vínculo financeiro e contexto complementar do certificado.</p>
          </div>
        </div>
      </header>
      <div class="grid gap-5 px-5 py-5 sm:px-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.5fr)]">
        <div class="space-y-4">
          <div>
            <p class="ds-field-label">Estado de facturação</p>
            <p class="mt-2 text-sm font-semibold text-[var(--ds-text)]">
              {{ source.invoice_id ? `Factura associada #${source.invoice_id}` : source.invoiced ? "Facturado · vínculo histórico indisponível" : "Ainda não facturado" }}
            </p>
            <p class="ds-copy mt-2 text-xs">
              {{ source.invoice_id || source.invoiced ? "O vínculo financeiro existente é preservado ao guardar." : "A factura é criada pela acção Emitir factura, após guardar o certificado." }}
            </p>
          </div>
        </div>
        <div class="ds-field-group">
          <label for="certificate-observations" class="ds-field-label">Observações</label>
          <textarea id="certificate-observations" v-model="form.obs" rows="5" class="ds-field min-h-32 resize-y" :aria-invalid="Boolean(form.errors.obs)"></textarea>
          <p v-if="form.errors.obs" class="ds-field-error">{{ form.errors.obs }}</p>
        </div>
      </div>
    </section>

    <NextStepBar>
      {{ form.processing ? "A guardar…" : form.isDirty ? "Alterações por guardar" : productsTitle }}
      <template #actions>
        <Link :href="route(`${config.routePrefix}.index`)" class="ds-button ds-button-secondary">Cancelar</Link>
        <button type="submit" class="ds-button ds-button-primary" :disabled="form.processing || (isEditing && !form.isDirty)">
          {{ form.processing ? "A guardar..." : isEditing ? "Guardar alterações" : "Emitir certificado" }}
        </button>
      </template>
    </NextStepBar>
  </form>
  </div>
</template>
