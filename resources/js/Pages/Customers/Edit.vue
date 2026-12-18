<script setup>
import ConfirmDialog from "@/Components/confirm-dialog.vue";
import { usePermission } from "@/Composables/usePermissions";
import CustomerForm from "@/Components/customers/CustomerForm.vue";
import PageHeader from "@/Components/plano/PageHeader.vue";
import Layout from "@/Shared/Layouts/Layout.vue";
import WarehouseComponent from "@/Pages/Warehouses/warehouse-component.vue";
import { Link, useForm } from "@inertiajs/vue3";
import {
  Eye as EyeIcon,
  MapPin as MapPinIcon,
  Plus as PlusIcon,
} from "@lucide/vue";
import { computed, ref } from "vue";

defineOptions({ layout: Layout });

const props = defineProps({
  record: { type: Object, required: true },
});

const form = useForm({
  name: props.record?.name ?? "",
  code: props.record?.code ?? "",
  description: props.record?.description ?? "",
  category_id: props.record?.category_id ?? null,
});

const { hasPermission } = usePermission();
const sites = computed(() => props.record.warehouses);
const focalPointCount = computed(() => sites.value.filter(site => site.focal_point).length);
const primarySite = computed(() => sites.value.find(site => site.is_primary));
const selectedSite = ref(null);
const archive = ref(null);
const change = useForm({});

function makePrimary(site) {
  if (change.processing) return;
  change.transform(() => ({ warehouse_id: site.id })).put(route("customers.changePrimaryWarehouse", props.record.id), {
    preserveScroll: true,
  });
}

function archiveSite() {
  if (change.processing) return;
  change.transform(() => ({ recordIds: [archive.value.id] })).delete(route("warehouses.destroy"), {
    preserveScroll: true,
    onSuccess: () => { archive.value = null },
  });
}

function submit() {
  form.put(route("customers.update", { customer: props.record.id }), {
    preserveScroll: true,
    preserveState: false,
  });
}
</script>

<template>
  <div class="pl-page space-y-6">
    <PageHeader :trail="[{ title: 'Clientes', url: route('customers.index') }, { title: `Editar ${form.name}` }]" :title="`Editar ${form.name}`" lede="Mantenha a identidade da conta e os locais operacionais usados na cadeia de amostras e facturação.">
      <template #badges>
        <span v-if="form.code" class="ds-chip font-mono">{{ form.code }}</span>
        <span class="ds-chip">{{ form.category_id?.label || "Sem categoria" }}</span>
      </template>
      <template #actions>
        <Link :href="route('customers.show', { customer: record.id })" class="ds-button ds-button-secondary">
          <EyeIcon class="h-4 w-4" />
          Ver dossier
        </Link>
        <button type="button" class="ds-button ds-button-primary" :disabled="form.processing || !form.isDirty" @click="submit">
          {{ form.processing ? "A guardar..." : "Guardar cliente" }}
        </button>
      </template>
    </PageHeader>

    <dl class="pl-cells">
      <div class="pl-cell">
        <dt class="pl-k pl-muted">Locais</dt>
        <dd class="pl-cell-value">{{ sites.length }}</dd>
      </div>
      <div class="pl-cell">
        <dt class="pl-k pl-muted">Local principal</dt>
        <dd class="pl-cell-text">{{ primarySite?.name || primarySite?.code || "Por definir" }}</dd>
      </div>
      <div class="pl-cell">
        <dt class="pl-k pl-muted">Pontos focais</dt>
        <dd class="pl-cell-value">{{ focalPointCount }}</dd>
      </div>
    </dl>

    <form class="ds-card overflow-hidden" @submit.prevent="submit">
      <CustomerForm :form="form" editing />
      <footer class="flex flex-col-reverse gap-2 border-t border-[var(--ds-border)] bg-[var(--ds-panel-subtle)] px-5 py-4 sm:flex-row sm:justify-end sm:px-6">
        <Link :href="route('customers.show', { customer: record.id })" class="ds-button ds-button-secondary">Cancelar</Link>
        <button type="submit" class="ds-button ds-button-primary" :disabled="form.processing || !form.isDirty">
          {{ form.processing ? "A guardar..." : "Guardar cliente" }}
        </button>
      </footer>
    </form>

    <section>
      <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <p class="ds-kicker">Rede operacional</p>
          <h2 class="ds-heading mt-1 text-xl">Locais e contactos</h2>
          <p class="ds-copy mt-1 max-w-3xl text-sm">Cada local mantém a morada, canais de comunicação, NIF e ponto focal usados nos fluxos do laboratório.</p>
        </div>
        <button v-if="hasPermission('add_warehouses')" type="button" class="ds-button ds-button-secondary"
          @click="selectedSite = { customer_id: record.id, customer: record.name }">
          <PlusIcon class="size-4" aria-hidden="true" />Adicionar local
        </button>
      </div>

      <p v-if="change.hasErrors && !archive" role="alert" class="ds-field-error">{{ Object.values(change.errors).join(' ') }}</p>
      <ul v-if="sites.length" class="ds-card divide-y divide-[var(--pl-line)]">
        <li v-for="site in sites" :key="site.id" class="flex flex-wrap items-center justify-between gap-4 p-5">
          <div class="min-w-0 space-y-1 text-sm wrap-anywhere">
            <h3 class="flex flex-wrap items-baseline gap-2 font-semibold">
              {{ site.name || site.code || site.address }}
              <span v-if="site.is_primary" class="ds-badge ds-badge-success">Principal</span>
            </h3>
            <p v-if="site.name || site.code" class="text-[var(--pl-muted)]">{{ site.address }}</p>
            <p>{{ [site.focal_point, site.email, site.primary_phone].filter(Boolean).join(' · ') }}</p>
          </div>
          <div class="flex flex-wrap gap-2">
            <button v-if="hasPermission('edit_warehouses')" class="ds-button ds-button-secondary" :aria-label="'Editar local ' + (site.name || site.address)" @click="selectedSite = site">Editar</button>
            <button v-if="!site.is_primary" class="ds-button ds-button-ghost" :disabled="change.processing" @click="makePrimary(site)">Tornar principal</button>
            <button v-if="hasPermission('delete_warehouses')" class="ds-button ds-button-ghost" :disabled="change.processing" @click="change.clearErrors(); archive = site">Arquivar</button>
          </div>
        </li>
      </ul>
      <div v-else class="ds-empty-state py-12 text-center">
        <MapPinIcon class="mx-auto size-8 text-[var(--pl-muted)]" aria-hidden="true" />
        <p class="mt-3 text-sm font-bold">Nenhum local registado</p>
        <p v-if="hasPermission('add_warehouses')" class="ds-copy mx-auto mt-1 max-w-md text-sm">Adicione o primeiro endereço operacional para completar a conta.</p>
      </div>
    </section>

    <WarehouseComponent v-if="selectedSite" :record="selectedSite" @saved="selectedSite = null" @close="selectedSite = null" />
    <ConfirmDialog v-if="archive" :title="'Arquivar ' + (archive.name || archive.code || 'local') + '?'"
      :description="archive.is_primary ? 'A conta ficará sem local principal. Pode escolher outro local após o arquivo.' : 'O local ficará indisponível para novas operações.'"
      confirm="Arquivar" :disabled="change.processing" keep-open-on-confirm
      @canceled="archive = null; change.clearErrors()" @confirmed="archiveSite">
      <p v-if="change.hasErrors" role="alert" class="ds-field-error">{{ Object.values(change.errors).join(' ') }}</p>
    </ConfirmDialog>
  </div>
</template>
