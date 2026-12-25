<script setup>
import { computed, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import ValidationCriterion from './ValidationCriterion.vue'
import { criterionFields, criterionPayload, plain } from '@/Support/methodValidation.mjs'

const props = defineProps({
  validation: { type: Object, default: () => ({}) }, labId: Number, kinds: Object, people: Array, parameters: Array,
  characteristics: Object, starters: Object, expressions: Object, actorId: Number, today: String,
})
const emit = defineEmits(['closed'])
const given = props.validation
const kind = given.kind ?? 'verification'
const copying = !!given.template_id
const entries = copying
  ? given.programme.map((row, index) => [String(index), row])
  : Object.keys(props.characteristics).filter(key => key !== 'other').map(key => [key, criterionFields({ characteristic: key })])
const available = entries.map(([key]) => key)
const label = row => [props.characteristics[row.characteristic], row.title].filter(Boolean).join(' · ')
const form = useForm({
  title: given.title ?? '', kind, parameter_id: given.parameter_id ?? null, method: given.method ?? '', matrix: given.matrix ?? '', unit: given.unit ?? '',
  range_min: plain(given.range_min), range_max: plain(given.range_max), requirements: given.requirements ?? '',
  responsible_id: given.responsible_id ?? (given.id ? null : props.actorId), plan_due_at: given.plan_due_at ?? '',
  uncertainty_max: plain(given.uncertainty_max), uncertainty_expression: given.uncertainty_expression ?? 'absolute',
  selected: given.id ? [] : copying ? [...available] : [...props.starters[kind]],
  criteria: Object.fromEntries(entries),
})
const hints = { verification: 'Confirmar o desempenho de um método normalizado no laboratório.', validation: 'Avaliar um método novo, adaptado ou fora do âmbito original.' }
const programme = computed(() => available.filter(key => form.selected.includes(key)).map(key => form.criteria[key]))
const targetUnit = computed(() => form.uncertainty_expression === 'relative' ? '%' : form.unit)
const changed = row => row.criterion || row.limit_min !== '' || row.limit_max !== '' || row.minimum_count !== ''
watch(() => form.kind, key => {
  if (!given.id && !copying) form.selected = available.filter(name => props.starters[key].includes(name) || (form.selected.includes(name) && changed(form.criteria[name])))
})
function submit() {
  form.transform(({ criteria, selected, ...data }) => ({
    ...data, context_lab_id: props.labId, uncertainty_expression: plain(data.uncertainty_max).trim() ? data.uncertainty_expression : null,
    ...(copying && { template_id: given.template_id, template_revision: given.template_revision }),
    ...(given.id ? { revision: given.revision } : { programme: programme.value.map(criterionPayload) }),
  }))
  const options = { preserveScroll: !!given.id, onSuccess: () => emit('closed') }
  if (given.id) form.put(route('method-validations.update', given.id), options)
  else form.post(route('method-validations.store'), options)
}
</script>

<template>
  <FormPanel :form="form" :title="given.id ? 'Editar plano' : 'Novo estudo de método'" size="wide" :save="given.id ? 'Guardar plano' : 'Criar plano'"
    :general="['revision', 'context_lab_id', 'history', 'workflow', 'programme', 'template_revision', 'template_id']" @submit="submit" @closed="emit('closed')">
    <p v-if="copying" class="pl-banner text-sm">Plano baseado em {{ given.template_reference }}. Confira o âmbito e os critérios. O novo estudo começa sem leituras, fontes ou decisões.</p>
    <section class="pl-form-section">
      <header><h3>Âmbito do estudo</h3></header>
      <div class="pl-form-grid">
        <div class="pl-choices pl-span-2">
          <label v-for="(label, key) in kinds" :key="key" class="pl-choice">
            <RadioInput v-model="form.kind" name="validation-kind" :value="key" /><span><strong>{{ label }}</strong><small>{{ hints[key] }}</small></span>
          </label>
        </div>
        <BaseInput v-model="form.title" class="pl-span-2" label="Título" placeholder="Comprimento em vidro" maxlength="200" required :error="form.errors.title" />
        <BaseInput v-model="form.method" label="Método e versão" placeholder="DIM 01, edição 3" maxlength="200" :error="form.errors.method" />
        <RecordSelect v-model="form.parameter_id" :records="parameters" label="Parâmetro" :error="form.errors.parameter_id" />
        <p v-if="!form.parameter_id" class="pl-span-2 text-sm text-[var(--pl-muted)]">Escolha um parâmetro para ligar o controlo interno e os orçamentos de incerteza.</p>
        <BaseInput v-model="form.matrix" label="Matriz" maxlength="120" :error="form.errors.matrix" />
        <BaseInput v-model="form.unit" label="Unidade" maxlength="30" :error="form.errors.unit" />
        <BaseInput v-model="form.range_min" label="Início do intervalo" inputmode="decimal" :error="form.errors.range_min" />
        <BaseInput v-model="form.range_max" label="Fim do intervalo" inputmode="decimal" :error="form.errors.range_max" />
        <BaseTextarea v-model="form.requirements" class="pl-span-2" label="Uso previsto e requisitos" :rows="3" maxlength="5000"
          placeholder="Em que condições se pretende usar o método e que desempenho se exige?" :error="form.errors.requirements" />
        <RecordSelect v-model="form.responsible_id" :records="people" label="Responsável" :error="form.errors.responsible_id" />
        <BaseInput v-model="form.plan_due_at" label="Concluir até" type="date" :min="today" :error="form.errors.plan_due_at" />
      </div>
    </section>
    <section class="pl-form-section">
      <header><h3>Incerteza expandida</h3></header>
      <div class="pl-form-grid">
        <p class="pl-span-2 text-sm text-[var(--pl-muted)]">Opcional. Ao definir um máximo, a submissão exige um orçamento aprovado que cumpra esse limite.</p>
        <BaseSelect v-model="form.uncertainty_expression" label="Expressão" :error="form.errors.uncertainty_expression">
          <option v-for="(label, key) in expressions" :key="key" :value="key">{{ label }}</option>
        </BaseSelect>
        <BaseInput v-model="form.uncertainty_max" :label="'Máximo de U' + (targetUnit ? ' (' + targetUnit + ')' : '')" inputmode="decimal" :error="form.errors.uncertainty_max" />
      </div>
    </section>
    <section v-if="!given.id" class="pl-form-section">
      <header><h3>Características a estudar</h3></header>
      <div class="grid min-w-0 gap-4">
        <p v-if="copying" class="text-sm text-[var(--pl-muted)]">Escolha os critérios a reutilizar. Pode acrescentar outros no novo plano.</p>
        <p v-else class="text-sm text-[var(--pl-muted)]">A selecção inicial segue o tipo de estudo. Pode ajustar os critérios até confirmar o plano.</p>
        <div class="grid gap-3 sm:grid-cols-2">
          <label v-for="key in available" :key="key" class="flex items-start gap-2 text-sm">
            <CheckboxInput v-model="form.selected" :value="key" class="mt-0.5 size-4 shrink-0" /> {{ label(form.criteria[key]) }}
          </label>
        </div>
        <div v-for="(row, index) in programme" :key="index" class="grid gap-3 border-t border-[var(--pl-line)] pt-4">
          <h4 class="text-sm font-semibold">{{ label(row) }}</h4>
          <BaseInput v-if="copying && (row.title || row.characteristic === 'other')" v-model="row.title" :label="row.characteristic === 'other' ? 'Nome' : 'Nível ou condição'" :required="row.characteristic === 'other'" maxlength="200" :error="form.errors['programme.' + index + '.title']" />
          <ValidationCriterion :row="row" :unit="form.unit" :errors="form.errors" :prefix="'programme.' + index + '.'" />
        </div>
        <p v-if="!programme.length" class="text-sm text-[var(--pl-muted)]">Poderá acrescentar características ao abrir o plano.</p>
      </div>
    </section>
    <p v-else-if="given.has_budget" class="pl-banner text-sm">Ao alterar o âmbito de medição, terá de associar novamente o orçamento de incerteza.</p>
  </FormPanel>
</template>
