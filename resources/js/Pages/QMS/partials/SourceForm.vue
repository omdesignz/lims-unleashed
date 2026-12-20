<script setup>
import { computed, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { evaluateBudget, figure, plain, replicates, statement } from '@/Support/uncertainty.mjs'

/**
 * One source and its figure. Inside a budget, what the source does to the expanded
 * uncertainty is shown while it is being written.
 */
const props = defineProps({
  source: { type: Object, required: true },
  labId: { type: Number, required: true },
  types: { type: Object, required: true },
  distributions: { type: Object, required: true },
  items: { type: Array, default: () => [] },
  parameters: { type: Array, default: () => [] },
  departments: { type: Array, default: () => [] },
  budgets: { type: Array, default: null },
  budget: { type: Object, default: null },
  siblings: { type: Array, default: () => [] },
})
const emit = defineEmits(['closed'])
const given = props.source
const form = useForm({
  title: given.title ?? '', source_type: given.source_type ?? 'method', budget_id: given.budget_id ?? props.budget?.id ?? null,
  parameter_id: given.parameter_id ?? props.budget?.parameter_id ?? null, inventory_item_id: given.inventory_item_id ?? null, department_id: given.department_id ?? null,
  value: plain(given.value), is_relative: given.is_relative ?? false, distribution: given.distribution ?? 'standard', coverage_factor: plain(given.coverage_factor),
  sensitivity: plain(given.sensitivity), degrees_of_freedom: plain(given.degrees_of_freedom), replicates: given.replicates ?? null, evidence: given.evidence ?? '',
  description: given.description ?? '', estimation_method: given.estimation_method ?? '', control_strategy: given.control_strategy ?? '', is_active: given.is_active ?? true,
})

const readings = ref((given.replicates ?? []).map(value => plain(value)).join(' '))
const averaged = ref('1')
const counting = ref(Boolean(given.replicates?.length))
const spread = computed(() => replicates(readings.value, averaged.value))
function useReadings() {
  const found = spread.value
  Object.assign(form, { value: plain(Number(found.standard.toPrecision(6))), distribution: 'standard', is_relative: false, degrees_of_freedom: String(found.degrees), replicates: found.values })
}

const item = computed(() => props.items.find(entry => entry.id === form.inventory_item_id))
const offered = computed(() => item.value?.uncertainty !== null && item.value?.uncertainty !== undefined)
function useCertificate() {
  Object.assign(form, { value: plain(item.value.uncertainty), distribution: 'normal', coverage_factor: '2', is_relative: item.value.unit === '%', source_type: 'equipment', evidence: form.evidence || item.value.certificate || '' })
}

const preview = computed(() => {
  if (!props.budget) return null
  const others = props.siblings.filter(sibling => sibling.id !== given.id && sibling.is_active)
  const before = evaluateBudget(props.budget, others)
  const after = form.is_active ? evaluateBudget(props.budget, [...others, { ...form.data(), id: 'this' }]) : before
  const own = after.components.find(component => component.id === 'this')
  return { before, after, own }
})
const unit = computed(() => props.budget?.unit || props.budgets?.find(budget => budget.id === form.budget_id)?.unit || 'unidade do resultado')

function submit() {
  form.transform(data => ({ ...data, context_lab_id: props.labId, ...(given.id && { revision: given.revision }) }))
  const options = { preserveScroll: true, onSuccess: () => emit('closed') }
  if (given.id) form.put(route('uncertainty-sources.update', given.id), options)
  else form.post(route('uncertainty-sources.store'), options)
}
</script>

<template>
  <FormPanel :form="form" :title="source.id ? 'Editar fonte' : 'Nova fonte'" @submit="submit" @closed="$emit('closed')">
    <div class="pl-form-grid">
      <BaseInput v-model="form.title" class="pl-span-2" label="Fonte" placeholder="Ex.: Pipeta volumétrica de 10 mL" :error="form.errors.title" maxlength="255" required />
      <BaseSelect v-model="form.source_type" label="Tipo de fonte" :error="form.errors.source_type"><option v-for="(label, value) in types" :key="value" :value="value">{{ label }}</option></BaseSelect>
      <RecordSelect v-if="budgets" v-model="form.budget_id" :records="budgets.map(entry => ({ id: entry.id, name: entry.title, code: entry.reference }))" label="Orçamento" :error="form.errors.budget_id" />
      <RecordSelect v-model="form.inventory_item_id" :class="{ 'pl-span-2': budgets }" :records="items" label="Equipamento ou material" :error="form.errors.inventory_item_id" />
      <p v-if="offered" class="pl-span-2 sf-offer"><span>Certificado{{ item.certificate ? ` ${item.certificate}` : '' }}: <b class="pl-num">U = {{ plain(item.uncertainty) }} {{ item.unit }}</b></span><button type="button" class="ds-link" @click="useCertificate">Usar este valor</button></p>
    </div>

    <fieldset class="grid gap-5 border-t border-[var(--pl-line)] pt-5">
      <legend class="pl-k">Valor</legend>
      <div class="pl-form-grid">
        <BaseInput v-model="form.value" label="Valor" inputmode="decimal" :error="form.errors.value" />
        <BaseSelect :model-value="form.is_relative ? 'relative' : 'absolute'" label="Expresso em" @update:model-value="form.is_relative = $event === 'relative'"><option value="absolute">{{ unit }}</option><option value="relative">% do resultado</option></BaseSelect>
        <BaseSelect v-model="form.distribution" label="O que o valor é" :error="form.errors.distribution"><option v-for="(label, value) in distributions" :key="value" :value="value">{{ label }}</option></BaseSelect>
        <BaseInput v-if="form.distribution === 'normal'" v-model="form.coverage_factor" label="Factor k do certificado" inputmode="decimal" placeholder="2" :error="form.errors.coverage_factor" />
        <BaseInput v-model="form.degrees_of_freedom" label="Graus de liberdade" inputmode="numeric" placeholder="Infinitos" :error="form.errors.degrees_of_freedom" />
        <BaseInput v-model="form.sensitivity" label="Coeficiente de sensibilidade" inputmode="decimal" placeholder="1" :error="form.errors.sensitivity" />
      </div>
      <button v-if="!counting" type="button" class="ds-link justify-self-start" @click="counting = true">Calcular a partir de leituras repetidas</button>
      <div v-else class="sf-readings">
        <BaseTextarea v-model="readings" label="Leituras repetidas" :rows="2" hint="Separadas por espaços, linhas ou ponto e vírgula." />
        <BaseInput v-model="averaged" label="Leituras por resultado" inputmode="numeric" />
        <p v-if="spread" class="pl-num text-sm">n = {{ spread.count }}, média {{ plain(Number(spread.mean.toPrecision(6))) }}, s = {{ figure(spread.deviation) }}, u = {{ figure(spread.standard) }}</p>
        <button type="button" class="ds-button ds-button-secondary justify-self-start" :disabled="!spread" @click="useReadings">Usar como valor</button>
      </div>
    </fieldset>

    <p v-if="preview" class="sf-preview" aria-live="polite">
      <template v-if="preview.after.reported !== null"><span>Com esta fonte</span><strong class="pl-num">{{ statement(preview.after, budget.unit, budget.expression) }}</strong><small v-if="preview.own?.share != null">Pesa {{ Math.round(preview.own.share * 100) }} % no total<template v-if="preview.before.reported !== null">; sem ela, {{ statement(preview.before, budget.unit, budget.expression) }}</template>.</small><small v-else-if="preview.own?.issue === 'no_value'">Escreva o valor para ver o efeito desta fonte.</small></template>
      <template v-else><span>{{ preview.own?.issue === 'needs_level' ? 'Um valor em percentagem precisa do nível do orçamento.' : 'Escreva o valor para ver o efeito desta fonte.' }}</span></template>
    </p>

    <div class="grid gap-5">
      <BaseInput v-model="form.evidence" label="De onde vem o valor" placeholder="Ex.: Certificado CC-1182/26" :error="form.errors.evidence" maxlength="255" />
      <BaseTextarea v-model="form.estimation_method" label="Como foi estimado" :rows="2" maxlength="5000" :error="form.errors.estimation_method" />
      <BaseTextarea v-model="form.control_strategy" label="Como se mantém sob controlo" :rows="2" maxlength="5000" :error="form.errors.control_strategy" />
      <BaseTextarea v-model="form.description" label="Descrição" :rows="2" maxlength="5000" :error="form.errors.description" />
      <div class="pl-form-grid">
        <RecordSelect v-if="!budget" v-model="form.parameter_id" :records="parameters" label="Parâmetro" :error="form.errors.parameter_id" />
        <RecordSelect v-model="form.department_id" :records="departments" label="Departamento" :error="form.errors.department_id" />
      </div>
      <label class="inline-flex items-center gap-3 text-sm font-semibold"><CheckboxInput v-model="form.is_active" class="ds-checkbox" /> Conta para o orçamento</label>
    </div>
    <template #extra><slot name="archive" /></template>
  </FormPanel>
</template>

<style scoped>
.sf-offer { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 16px; border: 1px solid var(--pl-line); background: var(--pl-layer); padding: 10px 14px; font-size: var(--type-body); }
.sf-readings { display: grid; grid-template-columns: minmax(0, 1fr) 170px; gap: 12px 16px; border-left: 2px solid var(--pl-line-strong); padding-left: 16px; }
.sf-readings > p { grid-column: 1 / -1; }
.sf-preview { position: sticky; bottom: -20px; z-index: 2; display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 12px; border: 1px solid var(--pl-accent); background: var(--pl-bg); padding: 12px 14px; font-size: var(--type-body); }
.sf-preview strong { font-size: var(--type-section); font-weight: 500; }
.sf-preview small { color: var(--pl-muted); font-size: var(--type-caption); }
@media (max-width: 639px) { .sf-readings { grid-template-columns: minmax(0, 1fr); } }
</style>
