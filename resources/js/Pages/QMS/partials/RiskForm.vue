<script setup>
import { computed, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { ChevronDown } from '@lucide/vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import ScalePicker from './ScalePicker.vue'
import { shiftCalendarDay } from '@/Utils/presentation.mjs'
import { reviewErrors } from '@/Support/managementReviews.mjs'

const props = defineProps({
  risk: { type: Object, default: () => ({}) }, labId: { type: Number, required: true },
  areas: { type: Object, required: true }, kinds: { type: Object, required: true },
  treatments: { type: Object, required: true }, people: { type: Array, default: () => [] },
  today: { type: String, required: true },
})
const emit = defineEmits(['closed'])
const given = props.risk
const source = given.source
const expanded = ref(!!given.id)
const form = useForm({
  kind: given.kind ?? 'risk', area: given.area ?? '', title: given.title ?? '', cause: given.cause ?? '', effect: given.effect ?? '',
  controls: given.controls ?? '', assess_later: false, basis: '', reason: '', await_resolution: ['non_conformity', 'corrective_action'].includes(source?.type),
  likelihood: given.likelihood ?? null, impact: given.impact ?? null, target_likelihood: given.target_likelihood ?? null, target_impact: given.target_impact ?? null,
  treatment: given.treatment ?? null, plan: given.plan ?? '', owner_id: given.owner_id ?? null, due_at: given.due_at ?? '',
  criterion: given.criterion ?? '', verify_on: given.verify_on ?? '', reviewer_id: given.reviewer_id ?? null,
  review_interval_months: given.id ? given.review_interval_months : 6, next_review_at: given.next_review_at ?? '',
})
const risk = computed(() => form.kind === 'risk')
const disposition = computed(() => ['accept','decline'].includes(form.treatment))
const intervals = [[null, 'Sem intervalo'], [1, '1 mês'], [3, '3 meses'], [6, '6 meses'], [12, '12 meses']]
const confirmed = computed(() => !!given.plan_done_at || ['accepted', 'declined'].includes(given.outcome))
const changed = computed(() => confirmed.value && ['title','area','treatment','plan','criterion','target_likelihood','target_impact','controls','effect','cause']
  .some(key => (given[key] || '') !== (form[key] || '')))
watch(() => form.kind, () => { form.treatment = null; form.target_likelihood = null; form.target_impact = null })
function deadlines(days) {
  form.due_at = shiftCalendarDay(props.today, days)
  form.verify_on = shiftCalendarDay(props.today, days * 2)
}
function submit() {
  form.transform(({ likelihood, impact, assess_later, basis, reason, await_resolution, ...data }) => ({
    ...data, context_lab_id: props.labId, next_review_at: data.next_review_at || null,
    ...(given.id ? { revision: given.revision, reason } : {
      assess_later, ...(assess_later ? {} : { likelihood, impact, basis }),
      ...(source ? { source_type: source.type, source_id: source.id, source_stamp: source.stamp, await_resolution } : {}),
    }),
    ...(disposition.value || assess_later ? { target_likelihood: null, target_impact: null, criterion: null, due_at: null, verify_on: null } : {}),
    ...(assess_later ? { treatment: null, plan: '', reviewer_id: null } : {}),
  }))
  const options = { preserveScroll: !!given.id, onSuccess: () => emit('closed'), onError: () => { expanded.value = true }, ...reviewErrors(form) }
  if (given.id) form.put(route('risks.update', given.id), options)
  else form.post(route('risks.store'), options)
}
</script>

<template>
  <FormPanel :form="form" :title="given.id ? 'Editar ' + given.reference : 'Novo registo'" :save="given.id ? 'Guardar alterações' : 'Registar'" size="wide"
    :general="['revision','context_lab_id','history','request','source_id','source_type','source_stamp','await_resolution','audit_check_id','kind']" @submit="submit" @closed="emit('closed')">
    <div v-if="source" class="pl-banner grid gap-2 text-sm">
      <strong>{{ source.reference }} · {{ source.state }}</strong>
      <p class="wrap-anywhere">{{ source.title }}</p>
      <label v-if="['non_conformity','corrective_action','audit_check'].includes(source.type)" class="flex items-start gap-2">
        <CheckboxInput v-model="form.await_resolution" class="ds-checkbox mt-0.5 shrink-0" />
        Exigir a conclusão na origem antes de confirmar a eficácia ou a decisão.
      </label>
    </div>
    <section class="pl-form-section">
      <header><h3>Identificação</h3></header>
      <div class="pl-form-grid">
        <div v-if="!given.id" class="pl-segmented pl-span-2" role="group" aria-label="Tipo">
          <button v-for="(label, key) in kinds" :key="key" type="button" :aria-pressed="form.kind === key" @click="form.kind = key">{{ label }}</button>
        </div>
        <BaseInput v-model="form.title" class="pl-span-2" label="Título" :placeholder="risk ? 'Ex. Uso de versões obsoletas nos postos' : 'Ex. Registo digital na recepção'" maxlength="200" required :error="form.errors.title" />
        <BaseSelect v-model="form.area" label="Área" required :error="form.errors.area">
          <option value="" disabled>Escolher</option><option v-for="(label, key) in areas" :key="key" :value="key">{{ label }}</option>
        </BaseSelect>
        <RecordSelect v-model="form.owner_id" :records="people" label="Responsável" :error="form.errors.owner_id" />
        <BaseTextarea v-model="form.cause" :label="risk ? 'Causa ou condição' : 'O que torna a melhoria possível?'" :rows="2" maxlength="5000" :error="form.errors.cause" />
        <BaseTextarea v-model="form.effect" :label="risk ? 'Consequência' : 'Benefício esperado'" :rows="2" maxlength="5000" :error="form.errors.effect" />
        <BaseTextarea v-model="form.controls" class="pl-span-2" label="Controlos existentes" :rows="2" maxlength="5000" :error="form.errors.controls" />
      </div>
    </section>
    <section v-if="!given.id" class="pl-form-section">
      <header><h3>Avaliação inicial</h3></header>
      <label class="pl-choice"><CheckboxInput v-model="form.assess_later" class="ds-checkbox" /><span><strong>Avaliar mais tarde</strong><small>Fica na fila por avaliar, sem pontuação na matriz.</small></span></label>
      <template v-if="!form.assess_later">
        <ScalePicker v-model:likelihood="form.likelihood" v-model:impact="form.impact" :kind="form.kind" :errors="form.errors" />
        <BaseTextarea v-model="form.basis" label="Fundamento da avaliação" :rows="2" maxlength="2000" :error="form.errors.basis" placeholder="Registos consultados e observações da equipa" />
      </template>
    </section>
    <section v-if="!form.assess_later" class="pl-form-section">
      <header><button type="button" class="flex w-full items-center justify-between gap-2 text-left font-semibold" :aria-expanded="expanded" @click="expanded = !expanded">
        {{ risk ? 'Plano de tratamento' : 'Plano de aproveitamento' }} <ChevronDown class="size-4" :class="{ 'rotate-180': expanded }" aria-hidden="true" />
      </button></header>
      <p v-if="!expanded" class="text-sm text-[var(--pl-muted)]">Defina a estratégia, a meta e os prazos agora ou após o registo.</p>
      <div v-else class="pl-form-grid">
        <div class="pl-segmented pl-span-2 flex-wrap" role="group" aria-label="Estratégia"><button v-for="(label, key) in treatments[form.kind]" :key="key" type="button" :aria-pressed="form.treatment === key" @click="form.treatment = form.treatment === key ? null : key">{{ label }}</button></div>
        <p v-if="form.errors.treatment" class="pl-span-2 ds-field-error" role="alert">{{ form.errors.treatment }}</p>
        <BaseTextarea v-model="form.plan" class="pl-span-2" :label="disposition ? 'Fundamento da proposta' : 'O que se vai fazer'" :rows="3" maxlength="5000" :error="form.errors.plan" />
        <template v-if="!disposition">
          <div class="pl-span-2 grid gap-3">
            <p class="text-sm font-semibold">{{ risk ? 'Meta de risco residual' : 'Meta de benefício' }}</p>
            <ScalePicker v-model:likelihood="form.target_likelihood" v-model:impact="form.target_impact" :kind="form.kind" optional :errors="{ likelihood: form.errors.target_likelihood, impact: form.errors.target_impact }" />
            <p class="ds-field-hint">{{ risk ? 'O risco residual terá de ficar igual ou abaixo da meta.' : 'O benefício alcançado terá de igualar ou superar a meta.' }}</p>
          </div>
          <BaseTextarea v-model="form.criterion" class="pl-span-2" label="Critério de eficácia" :rows="2" maxlength="3000" :placeholder="risk ? 'Como vamos confirmar que o controlo funciona?' : 'Como vamos demonstrar o benefício?'" :error="form.errors.criterion" />
          <div class="pl-span-2 flex flex-wrap gap-3 text-xs">
            <button v-for="days in [7, 15, 30]" :key="days" type="button" class="ds-link" @click="deadlines(days)">Executar em {{ days }} dias e verificar em {{ days * 2 }}</button>
          </div>
          <BaseInput v-model="form.due_at" label="Executar até" type="date" :error="form.errors.due_at" />
          <BaseInput v-model="form.verify_on" label="Verificar até" type="date" :min="form.due_at || undefined" :error="form.errors.verify_on" />
        </template>
        <RecordSelect v-model="form.reviewer_id" :records="people.filter(person => person.reviewer)" class="pl-span-2" label="Quem verifica" placeholder="Qualquer gestor de riscos" :error="form.errors.reviewer_id" />
      </div>
    </section>
    <section class="pl-form-section">
      <header><h3>Seguimento</h3></header>
      <div class="pl-form-grid">
        <BaseSelect v-model="form.review_interval_months" label="Intervalo de avaliação" :error="form.errors.review_interval_months">
          <option v-for="[months, label] in intervals" :key="label" :value="months">{{ label }}</option>
          <option v-if="given.review_interval_months && !intervals.some(([months]) => months === given.review_interval_months)" :value="given.review_interval_months">{{ given.review_interval_months }} meses</option>
        </BaseSelect>
        <BaseInput v-model="form.next_review_at" :label="form.assess_later ? 'Avaliar até' : 'Próxima avaliação'" type="date" hint="Em branco, aplica-se o intervalo escolhido." :error="form.errors.next_review_at" />
      </div>
      <template v-if="changed || form.errors.reason">
        <p role="status" class="pl-banner pl-banner-warn text-sm">Esta alteração exige nova execução ou decisão. A evidência anterior fica no histórico.</p>
        <BaseTextarea v-model="form.reason" label="Motivo da alteração" :rows="2" maxlength="2000" required :error="form.errors.reason" />
      </template>
    </section>
  </FormPanel>
</template>
