<script setup>
import { computed } from 'vue'
import { useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { evaluateBudget, figure, plain, readingSeries, sameUnit, statement } from '@/Support/uncertainty.mjs'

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
const imported = !!(given.method_study_id || given.control_key || given.chart_id)
const form = useForm({
  title: given.title ?? '', source_type: given.source_type ?? 'method', budget_id: given.budget_id ?? props.budget?.id ?? null,
  parameter_id: given.parameter_id ?? props.budget?.parameter_id ?? null, inventory_item_id: given.inventory_item_id ?? null, department_id: given.department_id ?? null,
  input_unit: given.input_unit ?? '', value: plain(given.value), is_relative: given.is_relative ?? false, distribution: given.distribution ?? 'standard', coverage_factor: plain(given.coverage_factor),
  sensitivity: given.output_unit && props.budget?.unit && !sameUnit(given.output_unit, props.budget.unit) && !imported ? '' : plain(given.sensitivity), degrees_of_freedom: plain(given.degrees_of_freedom), mode: given.replicates?.length && !imported ? 'readings' : 'value',
  readings: (given.replicates ?? []).map(plain).join(' '), averaged: given.readings_per_result ?? (given.replicates?.length ? '' : '1'), evidence: given.evidence ?? '',
  description: given.description ?? '', estimation_method: given.estimation_method ?? '', control_strategy: given.control_strategy ?? '', is_active: given.is_active ?? true,
})

const readings = computed(() => form.mode === 'readings' ? readingSeries(form.readings, form.averaged) : null)
const budgetFor = id => props.budget?.id === id ? props.budget : props.budgets?.find(entry => entry.id === id)
const selected = computed(() => budgetFor(form.budget_id))
const unit = computed(() => selected.value?.unit || 'unidade do resultado')
const relative = computed(() => form.mode === 'value' && form.is_relative)
const inputUnit = computed(() => form.input_unit?.trim() || selected.value?.unit || '')
const converting = computed(() => !imported && !relative.value && !!selected.value?.unit && !sameUnit(inputUnit.value, selected.value.unit))
const convertedValue = computed(() => !!form.is_active && converting.value && (!!form.value || form.mode === 'readings'))
const item = computed(() => props.items.find(entry => entry.id === form.inventory_item_id))
const offered = computed(() => !imported && item.value?.uncertainty != null)
function useCertificate() {
  Object.assign(form, { mode: 'value', value: plain(item.value.uncertainty), distribution: 'normal', coverage_factor: '',
    input_unit: item.value.unit === '%' ? '' : item.value.unit ?? '', sensitivity: '',
    is_relative: item.value.unit === '%', source_type: 'equipment', evidence: item.value.certificate || '' })
}
const quantified = computed(() => {
  if (form.mode === 'readings') return {
    value: readings.value.error ? null : Number(readings.value.standard.toFixed(12)), distribution: 'standard', is_relative: false,
    degrees_of_freedom: readings.value.degrees ?? null, coverage_factor: null, sensitivity: form.sensitivity,
  }
  return {
    value: form.distribution === 'normal' && !form.coverage_factor ? null : form.value, distribution: form.distribution,
    is_relative: form.is_relative, degrees_of_freedom: form.degrees_of_freedom, coverage_factor: form.coverage_factor, sensitivity: form.sensitivity,
  }
})

const preview = computed(() => {
  if (!props.budget || !form.is_active) return null
  const others = props.siblings.filter(sibling => sibling.id !== given.id && sibling.is_active)
  const before = evaluateBudget(props.budget, others)
  const after = evaluateBudget(props.budget, [...others, { ...quantified.value, id: 'this', input_unit: inputUnit.value, output_unit: imported ? given.output_unit : props.budget.unit }])
  const own = after.components.find(component => component.id === 'this')
  return { before, after, own, basis: after.basis === 'relative' ? '%' : props.budget.unit }
})

function submit() {
  if (form.is_active && readings.value?.error) return form.setError('replicates', readings.value.error)
  const previous = budgetFor(given.budget_id)
  const context = {
    context_lab_id: props.labId, ...(given.id && { revision: given.revision }),
    budget_revision: (selected.value || previous)?.revision,
    ...(previous && selected.value && previous.id !== selected.value.id && { previous_budget_revision: previous.revision }),
  }
  form.transform(data => {
    const details = {
      ...context, title: data.title, source_type: data.source_type, is_active: data.is_active, department_id: data.department_id,
      description: data.description, control_strategy: data.control_strategy, estimation_method: data.estimation_method,
      budget_id: data.budget_id, sensitivity: data.sensitivity,
    }
    if (given.id && !form.is_active && (given.is_active || readings.value?.error)) {
      return { ...context, title: given.title, source_type: given.source_type, is_active: false, budget_id: given.budget_id }
    }
    if (imported) return {
      ...details,
      ...(!given.id && given.method_study_id && { method_study_id: given.method_study_id, study_revision: given.study_revision }),
      ...(!given.id && given.chart_id && { chart_id: given.chart_id, chart_component: given.chart_component, chart_revision: given.chart_revision }),
    }
    return {
      ...details, input_unit: relative.value ? null : inputUnit.value || null, inventory_item_id: data.inventory_item_id, parameter_id: data.parameter_id, evidence: data.evidence,
      ...(data.mode === 'readings'
        ? { replicates: readings.value.values, readings_per_result: data.averaged }
        : { ...quantified.value, value: data.value, coverage_factor: data.distribution === 'normal' ? data.coverage_factor : null, replicates: null }),
    }
  })
  const options = { preserveScroll: true, onSuccess: () => emit('closed') }
  if (given.id) form.put(route('uncertainty-sources.update', given.id), options)
  else form.post(route('uncertainty-sources.store'), options)
}
</script>

<template>
  <FormPanel :form="form" :general="['revision', 'context_lab_id', 'history', 'study', 'method_study_id', 'study_revision', 'budget_revision', 'previous_budget_revision', 'workflow', 'control', 'chart_revision', 'chart_id', 'chart_component', 'budget_id', 'parameter_id']" :title="source.id ? 'Editar fonte' : imported ? 'Associar contribuição' : 'Nova fonte'" @submit="submit" @closed="$emit('closed')">
    <p v-if="imported" class="pl-banner text-sm">O valor e a evidência provêm {{ given.method_study_id ? 'do estudo aprovado' : 'da carta de controlo ou da série de controlos' }}. Para os substituir, desactive a fonte e associe a nova evidência.</p>
    <div class="pl-form-grid">
      <BaseInput v-model="form.title" class="pl-span-2" label="Fonte" placeholder="Ex. Resolução do instrumento" :error="form.errors.title" maxlength="255" required />
      <BaseSelect v-model="form.source_type" :disabled="imported" label="Tipo de fonte" :error="form.errors.source_type"><option v-for="(label, value) in types" :key="value" :value="value">{{ label }}</option></BaseSelect>
      <RecordSelect v-if="budgets" v-model="form.budget_id" :disabled="imported" :records="budgets.filter(entry => entry.status !== 'submitted').map(entry => ({ id: entry.id, name: entry.title, code: entry.reference }))" label="Orçamento" :error="form.errors.budget_id" />
      <RecordSelect v-if="!imported" v-model="form.inventory_item_id" :class="{ 'pl-span-2': budgets }" :records="items" label="Equipamento ou material" :error="form.errors.inventory_item_id" />
      <p v-if="offered" class="pl-span-2 sf-offer"><span>Certificado{{ item.certificate ? ` ${item.certificate}` : '' }} · <b class="pl-num">U = {{ plain(item.uncertainty) }} {{ item.unit }}</b></span><button v-if="item.unit" type="button" class="ds-link" @click="useCertificate">Usar e indicar k</button><span v-else class="text-[var(--pl-warn)]">Confirme a unidade no certificado.</span></p>
    </div>

    <fieldset class="grid min-w-0 gap-4 border-t border-[var(--pl-line)] pt-4">
      <legend class="pl-k">Estimativa da contribuição</legend>
      <div v-if="!imported" class="pl-choices">
        <label class="pl-choice"><RadioInput v-model="form.mode" name="source-mode" value="value" /><span><strong>Valor conhecido</strong><small>Certificado, limite ou estimativa.</small></span></label>
        <label class="pl-choice"><RadioInput v-model="form.mode" name="source-mode" value="readings" /><span><strong>Leituras repetidas</strong><small>Calcular a partir dos registos.</small></span></label>
      </div>
      <div v-if="form.mode === 'readings'" class="sf-readings">
        <BaseTextarea v-model="form.readings" label="Leituras repetidas" required :rows="3" hint="Separe por espaços, linhas ou ponto e vírgula. Use vírgula ou ponto decimal."
          :error="form.readings && readings.error || form.errors.replicates || Object.entries(form.errors).find(([name]) => name.startsWith('replicates.'))?.[1]" @update:model-value="form.clearErrors('replicates')" />
        <BaseInput v-model="form.averaged" label="Leituras por resultado" required inputmode="numeric" hint="Use 1 para uma leitura individual." :error="form.errors.readings_per_result" />
        <p v-if="!readings.error" class="pl-num text-sm" role="status">n = {{ readings.count }} · média {{ plain(Number(readings.mean.toPrecision(8))) }} · s = {{ figure(readings.deviation) }} · u = {{ figure(readings.standard) }} {{ inputUnit || unit }} · ν = {{ readings.degrees }}</p>
      </div>
      <div class="pl-form-grid">
        <template v-if="form.mode === 'value'">
          <BaseInput v-model="form.value" :disabled="imported" :label="form.distribution === 'standard' ? 'Incerteza padrão' : form.distribution === 'normal' ? 'Incerteza expandida' : 'Semi-amplitude'" inputmode="decimal" :error="form.errors.value" :hint="imported ? '' : 'Pode quantificar a fonte mais tarde.'" />
          <BaseSelect :disabled="imported" :model-value="form.is_relative ? 'relative' : 'absolute'" label="Expresso em" @update:model-value="form.is_relative = $event === 'relative'"><option value="absolute">{{ inputUnit || unit }}</option><option value="relative">% do resultado</option></BaseSelect>
          <BaseSelect v-model="form.distribution" :disabled="imported" label="Distribuição" :error="form.errors.distribution"><option v-for="(label, value) in distributions" :key="value" :value="value">{{ label }}</option></BaseSelect>
          <BaseInput v-if="form.distribution === 'normal'" v-model="form.coverage_factor" label="Factor k do certificado" inputmode="decimal" :required="form.is_active && !!form.value" :error="form.errors.coverage_factor" />
          <BaseInput v-model="form.degrees_of_freedom" :disabled="imported" label="Graus de liberdade" inputmode="decimal" placeholder="Infinitos" :error="form.errors.degrees_of_freedom" />
        </template>
        <BaseInput v-if="!imported && !relative" v-model="form.input_unit" label="Unidade de entrada" :placeholder="unit"
          :hint="'Unidade do valor de origem. Resultado em ' + unit + '.'" maxlength="30" :error="form.errors.input_unit" />
        <BaseInput v-model="form.sensitivity" label="Coeficiente de sensibilidade" inputmode="decimal"
          :placeholder="converting ? '' : '1'" :required="convertedValue" :error="form.errors.sensitivity"
          :hint="converting ? 'Indique o coeficiente em ' + unit + '/' + inputUnit + ' e explique como o obteve.' : ''" />
      </div>
    </fieldset>

    <div v-if="preview" class="sf-preview" aria-live="polite">
      <template v-if="preview.own?.contribution != null">
        <span>{{ preview.after.missing ? 'Estimativa parcial' : 'Com esta fonte' }}</span><strong class="pl-num">{{ statement(preview.after, budget.unit, budget.expression) || 'Nível em falta' }}</strong>
        <small>Contribuição {{ figure(preview.own.contribution) }} {{ preview.basis }}<template v-if="preview.own.share != null"> · {{ plain(Number((100 * preview.own.share).toFixed(1))) }} % da variância</template></small>
        <small v-if="preview.before.reported != null">Sem esta fonte {{ statement(preview.before, budget.unit, budget.expression) }}</small>
      </template>
      <span v-else-if="preview.own?.issue === 'unit_changed'">Confirme o coeficiente para exprimir a contribuição em {{ unit }}.</span>
      <span v-else>{{ preview.own?.issue === 'needs_level' ? 'Indique o nível no orçamento para combinar percentagens e valores absolutos.' : form.mode === 'readings' ? 'Confira as leituras para calcular a contribuição.' : form.distribution === 'normal' && !form.coverage_factor ? 'Indique o factor de expansão do certificado.' : 'Indique o valor para ver o efeito desta fonte.' }}</span>
    </div>

    <div class="grid gap-5">
      <BaseInput v-model="form.evidence" :disabled="imported" label="De onde vem o valor" placeholder="Ex. Certificado CC-1182/26" :error="form.errors.evidence" maxlength="255" />
      <BaseTextarea v-model="form.estimation_method" label="Como foi estimado" :required="convertedValue" :rows="2" maxlength="5000" :error="form.errors.estimation_method" />
      <BaseTextarea v-model="form.control_strategy" label="Como se mantém sob controlo" :rows="2" maxlength="5000" :error="form.errors.control_strategy" />
      <BaseTextarea v-model="form.description" label="Descrição" :rows="2" maxlength="5000" :error="form.errors.description" />
      <div class="pl-form-grid">
        <RecordSelect v-if="!budget" v-model="form.parameter_id" :disabled="imported" :records="parameters" label="Parâmetro" :error="form.errors.parameter_id" />
        <RecordSelect v-model="form.department_id" :records="departments" label="Departamento" :error="form.errors.department_id" />
      </div>
      <p v-if="given.id && given.is_active && !form.is_active" class="text-sm text-[var(--pl-muted)]">Ao desactivar, conserva os dados anteriores da fonte.</p>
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
