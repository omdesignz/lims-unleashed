<script setup>
import { computed } from 'vue'
import { useForm, usePage } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { aim, amount, figure, frequencies, plain } from '@/Support/objectives.mjs'
import { reviewErrors } from '@/Support/managementReviews.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  objective: { type: Object, default: () => ({}) }, labId: { type: Number, required: true },
  indicators: { type: Array, required: true }, people: { type: Array, required: true }, today: { type: String, required: true },
})
const emit = defineEmits(['closed'])
const given = props.objective
const locked = !!given.locked
const closedRange = given.next_cycle || (locked && given.ends_on && given.ends_on < props.today)
const form = useForm({
  title: given.title ?? '', definition: given.definition ?? '', source: given.source ?? 'manual', unit: given.unit ?? '',
  direction: given.direction ?? 'at_least', target: plain(given.target), baseline: plain(given.baseline),
  frequency: given.frequency ?? 'monthly', owner_id: given.owner_id ?? usePage().props.auth.user.id,
  starts_on: given.starts_on ?? props.today, ends_on: given.ends_on ?? '', plan: given.plan ?? '',
})
const indicator = computed(() => props.indicators.find(item => item.key === form.source))
const target = computed(() => figure(form.target))
const preview = computed(() => target.value == null ? '' : aim({ direction: form.direction, target: target.value, unit: form.unit }))
function follow(key) {
  if (key === form.source) return
  const next = props.indicators.find(item => item.key === key)
  if (!form.title || form.title === indicator.value?.label) form.title = next?.label || ''
  form.source = key
  form.unit = next?.unit || ''
  form.definition = ''
  form.direction = next?.direction || 'at_least'
  form.target = form.baseline = ''
  form.clearErrors('source', 'target', 'baseline', 'unit')
}
function submit() {
  if (!form.owner_id) return form.setError('owner_id', 'Escolha o responsável pelo objectivo.')
  form.transform(data => ({ ...data, context_lab_id: props.labId, ...(given.id && { revision: given.revision }),
    ...(given.previous_id && { previous_id: given.previous_id, previous_revision: given.previous_revision }) }))
  const options = { preserveScroll: true, onSuccess: () => emit('closed'), ...reviewErrors(form) }
  if (given.id) form.put(route('quality-objectives.update', given.id), options)
  else form.post(route('quality-objectives.store'), options)
}
</script>

<template>
  <FormPanel :form="form" :general="['revision', 'context_lab_id', 'history', 'request', 'previous_id', 'previous_revision', ...(locked ? ['source','definition','target','unit','direction','baseline','frequency','starts_on'] : [])]" :title="given.id ? 'Editar objectivo' : given.previous ? 'Novo ciclo' : 'Novo objectivo'"
    size="wide" :save="given.id ? 'Guardar alterações' : 'Definir objectivo'" @submit="submit" @closed="emit('closed')">
    <p v-if="given.previous" class="pl-banner text-sm">Novo ciclo de {{ given.previous }}. O último resultado serve de referência inicial. Confirme a nova meta e as datas.</p>
    <section class="pl-form-section">
      <header><h3>Indicador</h3></header>
      <div class="pl-form-grid">
        <BaseSelect v-if="!locked" :model-value="form.source" label="Medição" class="pl-span-2" :error="form.errors.source" @update:model-value="follow">
          <option value="manual">Registo manual</option>
          <option v-for="item in indicators" :key="item.key" :value="item.key">{{ item.label }}</option>
        </BaseSelect>
        <div v-if="locked" class="pl-span-2 pl-banner text-sm">
          <strong>{{ indicator?.label || 'Registo manual' }} · {{ preview }}</strong>
          <p>As condições de medição estão fixadas. Para mudar a meta ou o indicador, inicie um novo ciclo.</p>
        </div>
        <p v-if="indicator" class="pl-span-2 text-sm text-[var(--pl-muted)]">{{ indicator.detail }} O valor é calculado pelos registos do laboratório.</p>
        <BaseInput v-model="form.title" class="pl-span-2" label="Objectivo" placeholder="Reduzir o prazo de emissão dos relatórios" maxlength="200" required :error="form.errors.title" />
        <BaseTextarea v-if="!indicator && !locked" v-model="form.definition" class="pl-span-2" label="Como se calcula o indicador?" :rows="2"
          placeholder="Indique a fórmula, a origem dos dados e o que deve ser incluído." maxlength="2000" :error="form.errors.definition" />
      </div>
    </section>
    <section v-if="!locked" class="pl-form-section">
      <header><h3>Meta</h3></header>
      <div class="pl-form-grid">
        <div>
          <p class="ds-field-label mb-2">Sentido</p>
          <div class="pl-segmented" role="group" aria-label="Sentido">
            <button type="button" :aria-pressed="form.direction === 'at_least'" @click="form.direction = 'at_least'">Pelo menos</button>
            <button type="button" :aria-pressed="form.direction === 'at_most'" @click="form.direction = 'at_most'">No máximo</button>
          </div>
        </div>
        <BaseInput v-model="form.unit" label="Unidade" :disabled="!!indicator" :placeholder="indicator ? 'Contagem' : '%, dias, horas…'" maxlength="30" :error="form.errors.unit" />
        <BaseInput v-model="form.target" label="Valor da meta" inputmode="decimal" required :error="form.errors.target" />
        <BaseInput v-model="form.baseline" label="Referência inicial" inputmode="decimal" placeholder="Opcional" :error="form.errors.baseline" />
        <div v-if="preview" class="pl-span-2 flex flex-wrap items-baseline gap-x-3 border-l-2 border-[var(--pl-accent)] pl-3 text-sm" role="status">
          <strong>{{ preview }} por {{ frequencies[form.frequency].period }}</strong>
          <span v-if="figure(form.baseline) != null" class="text-[var(--pl-muted)]">Referência de {{ amount(figure(form.baseline), form.unit) }}</span>
        </div>
      </div>
    </section>
    <section class="pl-form-section">
      <header><h3>Acompanhamento</h3></header>
      <div class="pl-form-grid">
        <div v-if="!locked" class="pl-span-2">
          <p class="ds-field-label mb-2">Frequência</p>
          <div class="pl-segmented" role="group" aria-label="Frequência">
            <button v-for="(item, key) in frequencies" :key="key" type="button" :aria-pressed="form.frequency === key" @click="form.frequency = key">{{ item.label }}</button>
          </div>
          <p class="ds-field-hint">O primeiro período começa na data indicada e termina no fim do {{ frequencies[form.frequency].period }} civil ou na data final, se anterior.</p>
          <p v-if="form.errors.frequency" class="ds-field-error" role="alert">{{ form.errors.frequency }}</p>
        </div>
        <BaseInput v-if="!locked" v-model="form.starts_on" label="Início" type="date" required :error="form.errors.starts_on" />
        <p v-else class="self-center text-sm">{{ frequencies[form.frequency].label }} desde {{ formatDate(form.starts_on) }}</p>
        <BaseInput v-model="form.ends_on" label="Fim" type="date" :disabled="!!closedRange" :min="locked ? today : form.starts_on" hint="Deixe vazio para acompanhamento contínuo." :error="form.errors.ends_on" />
        <RecordSelect v-model="form.owner_id" class="pl-span-2" :records="people" label="Responsável pelo objectivo" :error="form.errors.owner_id" />
        <BaseTextarea v-model="form.plan" class="pl-span-2" label="Plano para atingir a meta" :rows="3" maxlength="5000"
          placeholder="O que vai mudar, com que recursos e quem irá acompanhar?" :error="form.errors.plan" />
      </div>
    </section>
  </FormPanel>
</template>
