<script setup>
import { useForm } from "@inertiajs/vue3";
import { computed, nextTick, ref } from "vue";
import Combobox from "@/Components/combobox.vue";
import SlideOver from "@/Components/slide-over.vue";
import { loadSelectOptions, optionMappers } from "@/Utils/selectOptions";

const props = defineProps({
  record: { type: Object, required: true },
  showCustomerSelector: Boolean,
});
const emit = defineEmits(["close", "saved"]);
const site = props.record;
const form = useForm({
  name: site.name ?? "",
  code: site.code ?? "",
  description: site.description ?? "",
  email: site.email ?? "",
  invoicing_email: site.invoicing_email ?? "",
  primary_phone: site.primary_phone ?? "",
  alternative_phone: site.alternative_phone ?? "",
  nif: site.nif ?? "",
  address: site.address ?? "",
  municipality: site.municipality ?? "",
  province: site.province ?? "",
  focal_point: site.focal_point ?? "",
  focal_point_email: site.focal_point_email ?? "",
  focal_point_contact: site.focal_point_contact ?? "",
  customer_id: site.customer_id ?? null,
});
const title = computed(() => site.id ? "Editar local operacional" : "Novo local operacional");
const description = [site.customer, site.name || site.code].filter(Boolean).join(" · ");
const discard = ref(false);
const continueButton = ref(null);
const editor = ref(null);
const client = ref(null);
let lastControl;

function beforeClose() {
  if (!form.isDirty) return true;
  if (!discard.value) lastControl = document.activeElement;
  discard.value = !discard.value;
  nextTick(() => {
    if (discard.value) continueButton.value?.focus();
    else if (lastControl?.isConnected && lastControl !== document.body) lastControl.focus();
    else editor.value?.querySelector("input")?.focus();
  });
  return false;
}

function submit() {
  if (form.processing || discard.value) return;
  form.submit(site.id ? "put" : "post", site.id ? route("warehouses.update", site.id) : route("warehouses.store"), {
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => emit("saved"),
    onError: () => nextTick(() => editor.value?.querySelector('[aria-invalid="true"]')?.focus()),
  });
}

function loadCustomers(query, setOptions) {
  return loadSelectOptions(route("customers.getCustomer"), query, setOptions, optionMappers.name);
}
</script>

<template>
  <SlideOver :title="title" :description="description" :before-close="beforeClose" :disabled="form.processing" @close="emit('close')">
    <template #content>
      <form id="warehouse-editor" ref="editor" :inert="discard" class="divide-y divide-[var(--pl-line)]" @submit.prevent="submit">
        <section class="grid gap-4 p-5 sm:grid-cols-2 sm:p-6">
          <h3 class="pl-k col-span-full">Identificação e morada</h3>
          <div v-if="showCustomerSelector && !site.id" class="col-span-full">
            <Combobox title-label="Cliente" :model-value="client" :load-options="loadCustomers"
              placeholder="Pesquisar cliente" :has-error="form.errors.customer_id" aria-required="true"
              @update:model-value="client = $event; form.customer_id = $event?.value ?? null" />
          </div>
          <p v-if="form.errors.customer_id" class="ds-field-error col-span-full" role="alert">{{ form.errors.customer_id }}</p>
          <BaseInput v-model="form.name" label="Nome do local" :error="form.errors.name" maxlength="255" />
          <BaseInput v-model="form.code" label="Código" :error="form.errors.code" class="font-mono" maxlength="255" />
          <div class="col-span-full">
            <BaseInput v-model="form.address" label="Endereço" :error="form.errors.address" autocomplete="street-address" required />
          </div>
          <BaseInput v-model="form.municipality" label="Município" :error="form.errors.municipality" autocomplete="address-level2" />
          <BaseInput v-model="form.province" label="Província" :error="form.errors.province" autocomplete="address-level1" />
          <BaseInput v-model="form.nif" label="NIF" :error="form.errors.nif" class="font-mono" />
          <BaseInput v-model="form.description" label="Descrição" :error="form.errors.description" />
        </section>

        <section class="grid gap-4 p-5 sm:grid-cols-2 sm:p-6">
          <h3 class="pl-k col-span-full">Comunicações e acesso ao portal</h3>
          <BaseInput v-model="form.email" label="Correio electrónico operacional" type="email" :error="form.errors.email" autocomplete="email" required
            :hint="site.id && site.email !== form.email ? 'O novo endereço terá de ser verificado para aceder ao portal.' : ''" />
          <BaseInput v-model="form.invoicing_email" label="Correio electrónico de facturação" type="email" :error="form.errors.invoicing_email" autocomplete="billing email" />
          <BaseInput v-model="form.primary_phone" label="Telefone principal" type="tel" :error="form.errors.primary_phone" autocomplete="tel" />
          <BaseInput v-model="form.alternative_phone" label="Telefone alternativo" type="tel" :error="form.errors.alternative_phone" />
        </section>

        <section class="grid gap-4 p-5 sm:grid-cols-3 sm:p-6">
          <h3 class="pl-k col-span-full">Ponto focal</h3>
          <BaseInput v-model="form.focal_point" label="Nome" :error="form.errors.focal_point" />
          <BaseInput v-model="form.focal_point_email" label="Correio electrónico" type="email" :error="form.errors.focal_point_email" />
          <BaseInput v-model="form.focal_point_contact" label="Telefone" type="tel" :error="form.errors.focal_point_contact" />
        </section>
      </form>
    </template>
    <template #action_buttons>
      <div class="flex flex-wrap items-center justify-end gap-2">
        <template v-if="discard">
          <strong id="discard-site" role="alert" class="mr-auto w-full text-sm sm:w-auto">Descartar alterações?</strong>
          <button ref="continueButton" class="ds-button ds-button-secondary" aria-describedby="discard-site" @click="beforeClose">Continuar a editar</button>
          <button class="ds-button ds-button-danger" @click="emit('close')">Descartar</button>
        </template>
        <template v-else>
          <button class="ds-button ds-button-secondary" :disabled="form.processing" @click="beforeClose() && emit('close')">Cancelar</button>
          <button type="submit" form="warehouse-editor" class="ds-button ds-button-primary" :disabled="form.processing || (site.id && !form.isDirty)">
            {{ form.processing ? "A guardar…" : site.id ? "Guardar local" : "Criar local" }}
          </button>
        </template>
      </div>
    </template>
  </SlideOver>
</template>
