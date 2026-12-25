<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import CheckboxInput from '@/Components/base/CheckboxInput.vue'
import ToggleField from '@/Components/base/ToggleField.vue'
import DraftGuard from '@/Components/DraftGuard.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import SlideOver from '@/Components/slide-over.vue'
import { byDepartment, materialCategories, planDraft, samplesNeeded } from '@/Support/rawMaterialControl.mjs'

const props = defineProps({
  item: { type: Object, required: true },
  plan: { type: Object, default: null },
  options: { type: Object, required: true },
})
const emit = defineEmits(['close'])
const form = useForm(planDraft(props.plan, props.options, props.item))
const products = computed(() => props.options.products.map(({ id, name, matrix }) => ({ id, name, optionDetail: matrix !== name ? matrix : undefined })))
const groups = computed(() => byDepartment(props.options.products.find(product => product.id === form.product_id)?.profiles))
const chosen = computed(() => groups.value.filter(group => group.profiles.some(profile => form.profile_ids.includes(profile.id))).length)
const places = computed(() => props.options.warehouses.filter(place => place.customer_id === form.customer_id))
const dropped = computed(() => (props.plan?.product_id === form.product_id ? props.plan.profile_ids : [])
  .filter(id => !groups.value.some(group => group.profiles.some(profile => profile.id === id))).length)
const profileError = computed(() => form.errors.profile_ids || Object.entries(form.errors).find(([key]) => key.startsWith('profile_ids.'))?.[1])
const categories = Object.entries(materialCategories).map(([value, label]) => ({ value, label }))

function chooseProduct(id) {
  if (id === form.product_id) return
  form.product_id = id
  form.profile_ids = []
  form.clearErrors('product_id', 'profile_ids')
}
function chooseCustomer(id) {
  if (id === form.customer_id) return
  form.customer_id = id
  form.warehouse_id = places.value.length === 1 ? places.value[0].id : null
}
function toggle(id, on) {
  form.profile_ids = on ? [...form.profile_ids, id] : form.profile_ids.filter(profile => profile !== id)
  form.clearErrors('profile_ids')
}
function submit() {
  if (form.processing) return
  form.put(route('vap-inventory.items.raw-material-control', props.item.id), { preserveScroll: true, onSuccess: () => emit('close') })
}
</script>

<template>
  <SlideOver size="narrow" title="Controlo interno de lotes" :description="item.name" :disabled="form.processing" @closed="emit('close')">
    <template #content>
      <form id="material-control" class="grid gap-6 p-6" @submit.prevent="submit">
        <p class="pl-banner text-sm">Cada lote recebido ou preparado fica em quarentena até o laboratório decidir. O saldo que já está em armazém mantém o estado actual.</p>
        <ToggleField id="material-control-active" v-model="form.active" class="pl-panel" label="Exigir controlo antes de usar"
          description="Se suspender, os lotes já em controlo mantêm a decisão pendente." />

        <fieldset class="grid gap-4">
          <legend class="pl-k mb-3">O que analisar</legend>
          <RecordSelect :model-value="form.product_id" :records="products" label="Produto a analisar" placeholder="Procurar produto" :error="form.errors.product_id" @update:model-value="chooseProduct" />
          <div v-if="form.product_id" class="grid gap-3" role="group" aria-labelledby="material-profiles">
            <p id="material-profiles" class="ds-field-label">Perfis analíticos</p>
            <p v-if="dropped" class="pl-banner pl-banner-warn text-sm">{{ dropped === 1 ? 'Um perfil do plano já não pertence' : dropped + ' perfis do plano já não pertencem' }} à matriz deste produto.</p>
            <div v-for="group in groups" :key="group.department" class="pl-panel">
              <p class="pl-panel-head pl-k">{{ group.department }}</p>
              <label v-for="profile in group.profiles" :key="profile.id" class="grid min-h-11 cursor-pointer grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-3 border-b border-[var(--pl-line)] px-4 py-2.5 text-sm last:border-b-0">
                <CheckboxInput :model-value="form.profile_ids.includes(profile.id)" class="ds-checkbox" @update:model-value="on => toggle(profile.id, on)" />
                <span class="wrap-anywhere">{{ profile.name }}</span>
                <span class="pl-num text-xs text-[var(--pl-muted)]">{{ profile.parameters }} {{ profile.parameters === 1 ? 'parâmetro' : 'parâmetros' }}</span>
              </label>
            </div>
            <p v-if="profileError" class="ds-field-error" role="alert">{{ profileError }}</p>
            <p class="ds-field-hint" aria-live="polite">{{ samplesNeeded(chosen) }}</p>
          </div>
          <p v-else class="ds-field-hint">Os perfis disponíveis dependem da matriz do produto.</p>
        </fieldset>

        <fieldset class="grid gap-4">
          <legend class="pl-k mb-3">Registo das amostras</legend>
          <RecordSelect :model-value="form.customer_id" :records="options.customers" label="Entidade" placeholder="Procurar entidade" :error="form.errors.customer_id" @update:model-value="chooseCustomer" />
          <RecordSelect v-model="form.warehouse_id" :records="places" label="Local" :placeholder="form.customer_id ? 'Escolher local' : 'Escolha primeiro a entidade'" :disabled="!form.customer_id" :error="form.errors.warehouse_id" />
          <BaseSelect v-model="form.material_category" label="Categoria" :options="categories" :error="form.errors.material_category" required />
          <BaseTextarea v-model="form.sampling_notes" label="Instruções de colheita" :rows="3" maxlength="1000" placeholder="Quantidade, número de embalagens e cuidados na colheita" :error="form.errors.sampling_notes" />
        </fieldset>
        <p v-if="form.errors.active" class="ds-field-error" role="alert">{{ form.errors.active }}</p>
      </form>
      <DraftGuard :dirty="form.isDirty && !form.processing" />
    </template>
    <template #action_buttons>
      <button type="button" class="ds-button ds-button-quiet" :disabled="form.processing" @click="emit('close')">Cancelar</button>
      <button form="material-control" type="submit" class="ds-button ds-button-primary" :disabled="form.processing">{{ form.processing ? 'A guardar…' : 'Guardar plano' }}</button>
    </template>
  </SlideOver>
</template>
