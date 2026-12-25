<script setup>
import { computed, watch } from 'vue'
import { Plus, X } from '@lucide/vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import { eligibleBaselines, figure, firstReading, independentReviewers, meetsTarget, targetLabel } from '@/Support/improvements.mjs'
import { formatDate, shiftCalendarDay } from '@/Utils/presentation.mjs'

const props = defineProps({
  form: { type: Object, required: true }, item: { type: Object, required: true },
  people: { type: Array, required: true }, today: { type: String, required: true },
})
const { form, item } = props
let key = 1
const metrics = eligibleBaselines(item.links)
const conditions = item.links.filter(row => row.type !== 'quality_objective' && !row.missing)
const selected = computed(() => form.measure === 'objective' && metrics.find(row => row.link_id === form.metric_link_id))
const lastDay = computed(() => form.actions.map(row => row.due_on).filter(Boolean).sort().at(-1) || props.today)
const earliest = computed(() => selected.value ? firstReading(selected.value.metric.frequency, lastDay.value) : lastDay.value)
const expires = computed(() => selected.value?.ends_on && selected.value.ends_on < shiftCalendarDay(earliest.value, -1))
const reviewers = computed(() => independentReviewers(props.people, form.owner_id, form.actions))
const owner = computed(() => props.people.find(person => person.id === form.owner_id))
const previous = item.events.find(row => row.operation === 'verify')
const prior = item.actions.filter(row => row.cycle === item.cycle)
watch(earliest, (date, old) => {
  if (date && (form.verify_on < date || form.verify_on === old)) form.verify_on = date
}, { immediate: true })
watch(reviewers, options => {
  if (!options.some(person => person.id === form.reviewer_id)) form.reviewer_id = null
}, { immediate: true })
watch(() => form.owner_id, (id, before) => {
  if (form.actions.length === 1 && !form.actions[0].description && form.actions[0].owner_id === before) form.actions[0].owner_id = id
})
watch(() => form.measure, () => form.clearErrors('target', 'baseline', 'indicator', 'unit', 'metric_link_id', 'verify_on'))
function add() {
  if (form.actions.length < 25) form.actions.push({ key: ++key, description: '', owner_id: owner.value?.id ?? null, due_on: lastDay.value })
}
function remove(index) {
  if (form.actions.length === 1) return
  form.actions.splice(index, 1)
  form.clearErrors('actions', ...Object.keys(form.errors).filter(name => name.startsWith('actions.')))
}
</script>

<template>
  <div class="grid min-w-0 gap-7">
    <div v-if="item.cycle" class="grid min-w-0 gap-2 text-sm wrap-anywhere">
      <strong>Novo ciclo · {{ item.cycle + 1 }}</strong>
      <p v-if="previous?.next_steps" class="whitespace-pre-line">{{ previous.next_steps }}</p>
      <details v-if="prior.length">
        <summary class="cursor-pointer font-medium">Consultar acções do ciclo {{ item.cycle }}</summary>
        <ol class="mt-2 list-decimal space-y-1 pl-5"><li v-for="row in prior" :key="row.id">{{ row.description }}</li></ol>
      </details>
    </div>

    <fieldset class="grid min-w-0 gap-4">
      <legend class="pl-k mb-3">01 · Como medir a melhoria</legend>
      <div v-if="metrics.length" class="pl-segmented flex-wrap" role="group" aria-label="Tipo de indicador">
        <button type="button" :aria-pressed="form.measure === 'objective'" @click="form.measure = 'objective'">Usar objectivo</button>
        <button type="button" :aria-pressed="form.measure === 'manual'" @click="form.measure = 'manual'">Indicador próprio</button>
      </div>
      <template v-if="form.measure === 'objective'">
        <BaseSelect v-model="form.metric_link_id" label="Período de referência" required :error="form.errors.metric_link_id">
          <option v-for="row in metrics" :key="row.link_id" :value="row.link_id">{{ row.reference }} · {{ row.title }}</option>
        </BaseSelect>
        <div v-if="selected" class="grid min-w-0 gap-1 text-sm">
          <p>Valor inicial <strong class="pl-num">{{ figure(selected.metric.value, selected.metric.unit) }}</strong> · Meta <strong class="pl-num">{{ targetLabel(selected.metric) }}</strong></p>
          <p v-if="selected.confirmation_cycle" class="ds-field-hint">Este foi o resultado da verificação no ciclo {{ selected.confirmation_cycle }}.</p>
          <p v-if="selected.metric.detail">Base da medição · {{ selected.metric.detail }}</p>
          <p class="ds-field-hint">O resultado virá do mesmo objectivo, num período completo após a execução de todas as acções.</p>
          <p v-if="expires" class="ds-field-error" role="alert">O objectivo termina a {{ formatDate(selected.ends_on) }}. Antecipe a execução ou escolha um indicador próprio.</p>
        </div>
      </template>
      <template v-else>
        <p v-if="!metrics.length" class="ds-field-hint">Para usar a meta de um objectivo, associe primeiro um período concluído de um objectivo activo com a meta por atingir.</p>
        <div class="grid min-w-0 gap-3 sm:grid-cols-[2fr_1fr]">
          <BaseInput v-model="form.indicator" label="Indicador" required maxlength="200" placeholder="Ex. Tempo de resposta" :error="form.errors.indicator" />
          <BaseInput v-model="form.unit" label="Unidade" required maxlength="30" placeholder="Ex. horas" :error="form.errors.unit" />
        </div>
        <div class="grid min-w-0 gap-3 sm:grid-cols-3">
          <BaseInput v-model="form.baseline" label="Valor inicial" inputmode="decimal" required :error="form.errors.baseline" />
          <BaseSelect v-model="form.direction" label="Critério" required :error="form.errors.direction">
            <option value="at_least">Pelo menos (≥)</option><option value="at_most">No máximo (≤)</option>
          </BaseSelect>
          <BaseInput v-model="form.target" label="Meta" inputmode="decimal" required :error="form.errors.target" />
        </div>
        <p v-if="meetsTarget(form, form.baseline) === true" class="ds-field-error" role="status">O valor inicial já cumpre este critério. Defina uma meta que represente uma melhoria.</p>
      </template>
      <BaseTextarea v-model="form.method" label="Como vai verificar a eficácia?" required :rows="3" maxlength="4000"
        placeholder="Indique o período de observação, a fonte dos dados e a evidência necessária." :error="form.errors.method" />
    </fieldset>

    <fieldset class="grid min-w-0 gap-4 border-t border-[var(--pl-line)] pt-3">
      <legend class="pl-k pr-3">02 · Responsáveis e acções</legend>
      <RecordSelect v-model="form.owner_id" label="Quem coordena" :records="people" required :error="form.errors.owner_id" />
      <p v-if="form.errors.actions" class="ds-field-error" role="alert">{{ form.errors.actions }}</p>
      <div v-for="(row, index) in form.actions" :key="row.key" class="grid min-w-0 gap-3 border-l-2 border-[var(--pl-line)] pl-4">
        <div class="flex items-center justify-between gap-2">
          <strong class="text-sm">Acção {{ index + 1 }}</strong>
          <button v-if="form.actions.length > 1" type="button" class="ds-link inline-flex items-center gap-1 text-sm" :aria-label="'Retirar acção ' + (index + 1)" @click="remove(index)">
            <X class="size-4" aria-hidden="true" /> Retirar
          </button>
        </div>
        <BaseTextarea v-model="row.description" label="O que será feito?" required :rows="2" maxlength="2000" :error="form.errors['actions.' + index + '.description']" />
        <div class="grid min-w-0 gap-3 sm:grid-cols-2">
          <RecordSelect v-model="row.owner_id" :records="people" label="Quem executa" required :error="form.errors['actions.' + index + '.owner_id']" />
          <BaseInput v-model="row.due_on" label="Concluir até" type="date" :min="today" required :error="form.errors['actions.' + index + '.due_on']" />
        </div>
      </div>
      <button v-if="form.actions.length < 25" class="ds-button ds-button-secondary justify-self-start" type="button" @click="add"><Plus aria-hidden="true" />Adicionar acção</button>
    </fieldset>

    <fieldset class="grid min-w-0 gap-4 border-t border-[var(--pl-line)] pt-3">
      <legend class="pl-k pr-3">03 · Verificação independente</legend>
      <p class="text-sm">Escolha alguém que não coordene nem execute acções neste ciclo. Apenas pessoas com acesso às origens podem participar.</p>
      <div class="grid min-w-0 gap-3 sm:grid-cols-2">
        <RecordSelect v-model="form.reviewer_id" label="Quem verifica" :records="reviewers" required :error="form.errors.reviewer_id" />
        <BaseInput v-model="form.verify_on" label="Verificar a partir de" type="date" :min="earliest" required :error="form.errors.verify_on"
          :hint="selected ? 'Primeira medição possível · ' + formatDate(earliest) : 'Após a conclusão de todas as acções.'" />
      </div>
      <p v-if="!reviewers.length" class="pl-banner pl-banner-bad">Não há outra pessoa elegível para verificar. Reveja a equipa ou os acessos.</p>
      <template v-if="conditions.length">
        <div>
          <strong class="text-sm">Condições para confirmar a eficácia</strong>
          <p class="ds-field-hint">Assinale as origens que exigem conclusão. Uma alteração posterior exige nova verificação. As restantes servem de referência.</p>
        </div>
        <label v-for="row in conditions" :key="row.link_id" class="pl-choice">
          <CheckboxInput v-model="form.required_links" class="ds-checkbox" :value="row.link_id" />
          <span class="min-w-0 wrap-anywhere"><strong>{{ row.reference }} · {{ row.title }}</strong><small>{{ row.state }}</small></span>
        </label>
      </template>
    </fieldset>
  </div>
</template>
