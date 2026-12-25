<script setup>
import RecordSelect from "@/Components/plano/RecordSelect.vue";
import { computed, ref } from "vue";
import { analysisChoices } from "@/Support/analysisRequest.mjs";
import { Circle, CircleCheck, FlaskConical } from "@lucide/vue";

const props = defineProps({
  form: { type: Object, required: true },
  profiles: { type: Array, required: true },
  profileDetails: { type: [Array, Object], required: true },
  products: { type: Array, required: true },
  matrixes: { type: Array, required: true },
  staff: Boolean,
});

const details = computed(() => props.form.details);
const linkedProducts = computed(() => {
  const available = new Set(props.matrixes.filter(matrix => matrix.profile_ids.length).map(matrix => matrix.id));
  return props.products.filter(product => available.has(product.matrix_id));
});
const custom = ref(!props.staff && !details.value.product_id && Boolean(details.value.product_name || details.value.matrix || !linkedProducts.value.length));
const choices = computed(() => analysisChoices(details.value, props));
const profileOptions = computed(() => choices.value.available.map(profile => ({
  ...profile,
  optionDetail: props.profileDetails[profile.id]?.parameters.map(item => item.name).join(" · ") || "A confirmar pelo laboratório",
})));
const catalogueError = computed(() => props.form.errors["details.product_id"] || props.form.errors["details.matrix_id"]);
const profileError = computed(() => Object.entries(props.form.errors).find(([key]) => key.startsWith("details.requested_profiles"))?.[1]);

function selectProduct(id) {
  const product = props.products.find(item => item.id === id);
  if (props.staff) {
    details.value.product_id = product?.id ?? null;
  } else {
    Object.assign(details.value, {
      product_id: product?.id ?? null,
      product_name: product?.name ?? "",
      matrix_id: product?.matrix_id ?? null,
      matrix: product?.matrix ?? "",
    });
  }
  props.form.clearErrors("details.product_id", "details.matrix_id", "details.requested_profiles");
}

function switchProductMode() {
  custom.value = !custom.value;
  selectProduct(null);
}

function toggleProfile(id) {
  const ids = details.value.requested_profiles;
  details.value.requested_profiles = ids.includes(id) ? ids.filter(item => item !== id) : [...ids, id];
  props.form.clearErrors("details.requested_profiles");
}
</script>

<template>
  <section class="min-w-0 space-y-4">
    <div>
      <h3 class="flex items-center gap-2 font-semibold"><FlaskConical class="size-5 text-[var(--pl-accent-text)]" aria-hidden="true" />Produto e análises</h3>
      <p class="ds-copy mt-1 text-sm">{{ staff ? 'Indique o produto e os perfis a sugerir ao cliente.' : 'Escolha o produto para ver os perfis que o laboratório pode analisar.' }}</p>
    </div>
    <div>
      <p v-if="staff && !linkedProducts.length" class="ds-copy text-sm">Configure um produto com matriz, perfis e parâmetros activos para preparar um pedido.</p>
      <div v-else-if="!custom" class="grid items-start gap-4 sm:grid-cols-2">
        <RecordSelect :model-value="form.details.product_id" :records="linkedProducts" label="Produto"
          placeholder="Pesquisar produtos" :error="catalogueError" @update:model-value="selectProduct" />
        <div class="ds-field-group">
          <span class="ds-field-label">Matriz do produto</span>
          <p class="flex min-h-11 items-center gap-2 text-sm font-medium" aria-live="polite">{{ choices.matrix?.description || 'Definida pelo produto' }}</p>
        </div>
      </div>
      <div v-else class="grid gap-4 sm:grid-cols-2">
        <div class="ds-field-group">
          <label for="portal-request-product-name" class="ds-field-label">Produto a identificar</label>
          <BaseInput id="portal-request-product-name" v-model="form.details.product_name" type="text" class="ds-field" placeholder="Descreva o produto" />
        </div>
        <div class="ds-field-group">
          <label for="portal-request-matrix-name" class="ds-field-label">Matriz, se conhecida</label>
          <BaseInput id="portal-request-matrix-name" v-model="form.details.matrix" type="text" class="ds-field" placeholder="Tipo de material" />
        </div>
        <p class="ds-copy text-sm sm:col-span-2">A equipa confirmará o produto e os perfis antes da recepção.</p>
      </div>
      <p v-if="choices.matrixChanged" class="ds-field-error mt-2" role="alert">
        A matriz anterior ({{ form.details.matrix }}) foi alterada.
        <button type="button" class="underline" @click="selectProduct(choices.product.id)">Usar a matriz actual e rever os perfis</button>
      </p>
      <p v-if="custom && catalogueError" class="ds-field-error mt-2">{{ catalogueError }}</p>
      <button v-if="!staff && linkedProducts.length" type="button" class="ds-link mt-2 min-h-9 text-sm" @click="switchProductMode">
        {{ custom ? 'Escolher no catálogo' : 'Não encontro o meu produto' }}
      </button>
    </div>
    <div v-if="custom || choices.product" class="space-y-3">
      <fieldset v-if="choices.matrix && choices.available.length <= 8" class="min-w-0">
        <legend class="ds-field-label mb-2">Perfis de análise <span class="ds-field-required">*</span></legend>
        <div class="grid gap-2 sm:grid-cols-2">
          <button v-for="profile in choices.available" :key="profile.id" type="button"
            class="flex min-w-0 items-start gap-3 rounded-lg border p-3 text-left text-sm transition-colors"
            :class="form.details.requested_profiles.includes(profile.id) ? 'border-[var(--pl-accent)] bg-[var(--pl-layer)]' : 'border-[var(--pl-line)]'"
            :aria-pressed="form.details.requested_profiles.includes(profile.id)" @click="toggleProfile(profile.id)">
            <CircleCheck v-if="form.details.requested_profiles.includes(profile.id)" aria-hidden="true" class="size-5 shrink-0 text-[var(--pl-accent-text)]" />
            <Circle v-else class="pl-muted size-5 shrink-0" aria-hidden="true" />
            <span class="min-w-0 wrap-anywhere"><strong>{{ profile.name }}</strong>
              <span class="pl-muted mt-1 block text-xs leading-5">{{ profileDetails[profile.id]?.parameters.map(item => item.name).join(' · ') }}</span>
            </span>
          </button>
        </div>
      </fieldset>
      <RecordSelect v-else v-model="form.details.requested_profiles" multiple :records="profileOptions" label="Perfis de análise"
        placeholder="Pesquisar perfil ou parâmetro" :error="profileError" />
      <p v-if="profileError && choices.matrix && choices.available.length <= 8" class="ds-field-error">{{ profileError }}</p>
      <p v-if="choices.mixed" class="ds-field-error" role="alert">Separe os perfis de departamentos diferentes em pedidos distintos.</p>
      <p v-if="choices.staleIds.length" class="ds-field-error" role="alert">
        {{ choices.staleIds.length }} perfil(is) indisponível(is) para esta selecção.
        <button type="button" class="underline" @click="form.details.requested_profiles = choices.selected.map(item => item.id)">Retirar incompatíveis</button>
      </p>
      <div v-if="choices.selected.length" class="border-l-2 border-[var(--pl-accent)] pl-4 text-sm" aria-live="polite">
        <strong>{{ choices.selected.length }} {{ choices.selected.length === 1 ? 'perfil' : 'perfis' }} · {{ choices.parameters.length || 'A confirmar' }} {{ choices.parameters.length === 1 ? 'parâmetro' : 'parâmetros' }}</strong>
        <p v-if="choices.parameters.length" class="ds-copy mt-1 wrap-anywhere">{{ choices.parameters.map(item => item.name).join(' · ') }}</p>
        <p v-if="choices.overlap" class="mt-1 text-xs">Os parâmetros comuns aos perfis contam uma só vez.</p>
      </div>
    </div>
  </section>
</template>
