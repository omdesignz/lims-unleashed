<script setup>
import { computed, nextTick, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import SlideOver from '@/Components/slide-over.vue'
import { decisions, performanceSummary, risks, scopes, scoreFields, totalScore } from '@/Support/supplierAssessments.mjs'
import { formatDate, shiftCalendarDay } from '@/Utils/presentation.mjs'
import SupplierEvidence from './SupplierEvidence.vue'

const props = defineProps({
  entry: { type: Object, required: true }, assessment: { type: Object, default: null },
  departments: Array, people: Array, today: String, contextLabId: Number, actor: Number,
})
const emit = defineEmits(['closed'])
const previous = props.entry.current
const editing = props.assessment
const baseline = editing ?? previous
const metrics = props.entry.metrics
const files = editing?.snapshot?.files ?? []
const owner = baseline?.owner_id ?? props.actor
const title = editing ? (editing.phase === 'returned' ? 'Corrigir avaliação' : 'Continuar avaliação') : previous ? 'Reavaliar fornecedor' : 'Qualificar fornecedor'
const form = useForm({
  context_lab_id: props.contextLabId, revision: editing?.revision ?? null, previous_revision: previous?.revision ?? null,
  inventory_item_supplier_id: props.entry.id,
  department_id: baseline?.department_id ?? '',
  owner_id: props.people.some(item => item.id === owner) ? owner : '',
  assessment_date: editing?.assessment_date ?? props.today,
  next_review_at: editing ? editing.next_review_at ?? '' : shiftCalendarDay(props.today, 0, 12),
  supply_scopes: [...(baseline?.supply_scopes ?? [])], scope_notes: baseline?.scope_notes ?? '',
  status: editing?.status ?? 'approved', risk_level: baseline?.risk_level ?? 'medium',
  ...Object.fromEntries(scoreFields.map(({ key }) => [key, editing?.[key] ?? null])),
  evidence_reference: editing?.evidence_reference ?? '', keep_files: files.length > 0, attachments: [],
  strengths: editing?.strengths ?? '', gaps: editing?.gaps ?? '', notes: editing?.notes ?? '',
  corrective_actions: editing?.corrective_actions ?? '', follow_up_actions: editing?.follow_up_actions ?? '',
  follow_up_due_at: editing?.follow_up_due_at ?? '',
})
const sending = ref('')
const errorSummary = ref(null)
const total = computed(() => totalScore(form))
const scored = computed(() => scoreFields.filter(field => form[field.key]).length)
const follow = computed(() => form.status === 'conditional' || Boolean(form.corrective_actions.trim() || form.follow_up_actions.trim() || form.follow_up_due_at))
const recommendations = computed(() => scoreFields.filter(field => metrics[field.key] && !form[field.key]))
const applySuggestions = () => {
  for (const { key } of recommendations.value) form[key] = metrics[key]
}
function focusError() {
  nextTick(() => errorSummary.value?.focus())
}
function submit(operation) {
  if (form.processing) return
  form.clearErrors()
  sending.value = operation
  const destination = editing ? route('supplier-assessments.update', editing.id) : route('supplier-assessments.store')
  form.transform(data => ({ ...data, operation, ...(editing ? { _method: 'put' } : {}) })).post(destination, {
    forceFormData: Boolean(editing),
    onSuccess: () => emit('closed'),
    onError: focusError,
    onHttpException: () => { form.setError('request', 'Reabra a avaliação e confirme a sua autorização.'); focusError(); return false },
    onNetworkError: () => { form.setError('request', 'Falha de ligação. Os dados continuam no formulário.'); focusError(); return false },
    onFinish: () => { sending.value = '' },
  })
}
</script>

<template>
  <SlideOver :title="title" :description="entry.name" :disabled="form.processing" @closed="$emit('closed')">
    <template #content>
      <form id="supplier-assessment" class="space-y-7 p-5 sm:p-6" :aria-busy="form.processing" novalidate @submit.prevent="submit('submit')">
        <p v-if="form.hasErrors" ref="errorSummary" tabindex="-1" role="alert" class="pl-banner pl-banner-bad text-sm">{{ Object.values(form.errors)[0] }}</p>
        <p v-if="editing?.review_note" class="pl-banner pl-banner-warn text-sm whitespace-pre-line">{{ editing.review_note }}</p>
        <div v-if="previous && !editing" class="pl-banner flex-wrap text-sm">
          <strong>{{ previous.reference }} · {{ formatDate(previous.assessment_date) }} · {{ previous.total_score }}/100</strong>
          <span>Confirme o âmbito, o risco e o responsável da última avaliação. Registe novas pontuações e evidências.</span>
        </div>

        <section class="space-y-4" aria-labelledby="supplier-scope">
          <h3 id="supplier-scope" class="pl-d3">Âmbito do fornecimento</h3>
          <fieldset>
            <legend class="sr-only">Seleccione os fornecimentos abrangidos</legend>
            <div class="flex flex-wrap gap-x-5 gap-y-1">
              <label v-for="(label, key) in scopes" :key="key" class="flex min-h-10 items-center gap-2 text-sm">
                <CheckboxInput v-model="form.supply_scopes" class="ds-checkbox" :value="key" /> {{ label }}
              </label>
            </div>
            <p v-if="form.errors.supply_scopes" class="ds-field-error">{{ form.errors.supply_scopes }}</p>
          </fieldset>
          <BaseTextarea v-model="form.scope_notes" label="Âmbito e condições de utilização" placeholder="Indique o que pode fornecer, as restrições e os documentos a conferir." :rows="2" maxlength="1200" :error="form.errors.scope_notes" required />
          <div class="pl-form-grid">
            <BaseSelect v-model="form.owner_id" label="Responsável pelo seguimento" :error="form.errors.owner_id" required>
              <option value="">Escolher responsável</option>
              <option v-for="person in people" :key="person.id" :value="person.id">{{ person.name }}</option>
            </BaseSelect>
            <BaseSelect v-model="form.department_id" label="Departamento" :error="form.errors.department_id">
              <option value="">Todos os departamentos</option>
              <option v-for="department in departments" :key="department.id" :value="department.id">{{ department.name }}</option>
            </BaseSelect>
          </div>
          <p v-if="!people.length" class="ds-field-hint">Pode guardar um rascunho. Para submeter, é necessário um membro activo com permissão para editar fornecedores.</p>
        </section>

        <section class="space-y-4" aria-labelledby="scores-title">
          <header class="flex flex-wrap items-end justify-between gap-3">
            <div>
              <h3 id="scores-title" class="pl-d3">Desempenho</h3>
              <p class="pl-muted mt-1 text-sm">{{ performanceSummary(metrics) }}</p>
            </div>
            <p class="text-right" aria-live="polite">
              <span class="pl-d2 pl-num">{{ total ?? '—' }}<span class="pl-muted text-sm">/100</span></span>
              <span class="pl-muted block text-xs">{{ scored }} de 4 critérios</span>
            </p>
          </header>
          <div v-if="metrics.unresolved || metrics.failed_calibrations || metrics.overdue_lines" class="pl-banner pl-banner-warn flex-wrap text-sm">
            <span v-if="metrics.unresolved">NC por verificar · {{ metrics.unresolved }}</span>
            <span v-if="metrics.failed_calibrations">Calibrações rejeitadas · {{ metrics.failed_calibrations }}</span>
            <span v-if="metrics.overdue_lines">Linhas em atraso · {{ metrics.overdue_lines }}</span>
          </div>
          <p class="pl-muted text-xs">De 1, muito fraco, a 5, muito bom. A partir de três linhas recebidas, o sistema sugere notas de qualidade e de entrega quando há datas previstas suficientes.</p>
          <button v-if="recommendations.length" type="button" class="ds-link text-sm" @click="applySuggestions">Usar sugestões das recepções</button>
          <div class="divide-y divide-[var(--pl-line)] border-y border-[var(--pl-line)]">
            <fieldset v-for="field in scoreFields" :key="field.key" class="grid items-center gap-3 py-3 sm:grid-cols-[minmax(0,1fr)_auto]">
              <legend class="sr-only">{{ field.label }}, de 1 a 5</legend>
              <div aria-hidden="true"><span class="block text-sm font-semibold">{{ field.label }}</span><span class="text-xs text-[var(--pl-muted)]">{{ field.hint }}</span></div>
              <div class="flex flex-wrap items-center gap-2 sm:justify-end">
                <button v-if="metrics[field.key] && form[field.key] !== metrics[field.key]" type="button" class="ds-link text-xs" @click="form[field.key] = metrics[field.key]">Sugestão · {{ metrics[field.key] }}</button>
                <div class="pl-segmented" role="group" :aria-label="`${field.label}, de 1 a 5`">
                  <button v-for="value in 5" :key="value" type="button" class="min-w-10" :aria-pressed="form[field.key] === value" @click="form[field.key] = form[field.key] === value ? null : value">{{ value }}</button>
                </div>
              </div>
              <p v-if="form.errors[field.key]" class="ds-field-error sm:col-span-2" role="alert">{{ form.errors[field.key] }}</p>
            </fieldset>
          </div>
        </section>

        <section class="space-y-6" aria-labelledby="decision-title">
          <h3 id="decision-title" class="pl-d3">Proposta de decisão</h3>
          <fieldset class="min-w-0">
            <legend class="sr-only">Decisão</legend>
            <div class="pl-choices">
              <label v-for="(item, key) in decisions" :key="key" class="pl-choice">
                <RadioInput v-model="form.status" name="status" :value="key" />
                <span><strong>{{ item.label }}</strong><small>{{ item.guidance }}</small></span>
              </label>
            </div>
            <p v-if="form.errors.status" class="ds-field-error" role="alert">{{ form.errors.status }}</p>
          </fieldset>
          <div class="pl-form-grid">
            <BaseSelect v-model="form.risk_level" label="Risco para o laboratório" :error="form.errors.risk_level" required>
              <option v-for="(item, key) in risks" :key="key" :value="key">{{ item.label }}</option>
            </BaseSelect>
            <BaseInput v-model="form.assessment_date" type="date" label="Data da avaliação" :max="today" :error="form.errors.assessment_date" required />
            <div class="pl-span-2 space-y-3">
              <BaseInput v-model="form.next_review_at" type="date" label="Próxima revisão" :min="shiftCalendarDay(today, 1)" :required="form.status !== 'rejected'" :error="form.errors.next_review_at" />
              <div class="flex flex-wrap gap-2" role="group" aria-label="Prazos rápidos">
                <button v-for="[label, months] in [['3 meses', 3], ['6 meses', 6], ['1 ano', 12], ['2 anos', 24]]" :key="months" type="button" class="ds-chip" :aria-pressed="form.next_review_at === shiftCalendarDay(today, 0, months)" @click="form.next_review_at = shiftCalendarDay(today, 0, months)">{{ label }}</button>
              </div>
            </div>
          </div>
          <p v-if="form.status === 'conditional' && form.risk_level === 'critical'" class="ds-field-error">Um fornecimento de risco crítico não admite aprovação condicional.</p>
          <p v-if="metrics.critical || (metrics.serious && form.status === 'approved')" class="ds-field-hint">Verifique a eficácia das medidas das não conformidades graves antes de aprovar sem restrições.</p>
        </section>

        <section class="space-y-4" aria-labelledby="evidence-title">
          <h3 id="evidence-title" class="pl-d3">Fundamentos e evidências</h3>
          <BaseInput v-model="form.evidence_reference" label="Referência da evidência" placeholder="Indique o registo controlado ou anexe o documento" :error="form.errors.evidence_reference" maxlength="255" />
          <label v-if="files.length" class="flex items-start gap-2 text-sm">
            <CheckboxInput v-model="form.keep_files" class="ds-checkbox" />
            <span>Manter nesta proposta · {{ files.map(file => file.name).join(', ') }}</span>
          </label>
          <SupplierEvidence v-model="form.attachments" :errors="form.errors" />
          <div class="pl-form-grid">
            <BaseTextarea v-model="form.strengths" label="Pontos fortes" :rows="2" :error="form.errors.strengths" maxlength="5000" />
            <BaseTextarea v-model="form.gaps" label="Lacunas e riscos" :required="form.status !== 'approved'" :rows="2" :error="form.errors.gaps" maxlength="5000" />
          </div>
          <BaseTextarea v-model="form.notes" label="Justificação da proposta" :rows="2" :error="form.errors.notes" maxlength="5000" />
        </section>

        <section class="space-y-4" aria-labelledby="follow-title">
          <h3 id="follow-title" class="pl-d3">Medidas e seguimento</h3>
          <p class="pl-muted text-sm">{{ form.status === 'conditional' ? 'Defina medidas e um prazo. Se a eficácia não for verificada a tempo, novas contratações ficam bloqueadas.' : 'Preencha esta secção se houver medidas a acompanhar.' }}</p>
          <BaseTextarea v-model="form.corrective_actions" label="Acções pedidas ao fornecedor" :rows="2" :error="form.errors.corrective_actions" maxlength="5000" />
          <BaseTextarea v-model="form.follow_up_actions" label="Medidas e critério de eficácia" placeholder="O que fazer e como confirmar se resultou" :rows="2" :required="follow" :error="form.errors.follow_up_actions" maxlength="5000" />
          <BaseInput v-model="form.follow_up_due_at" type="date" label="Prazo das medidas" :min="today" :max="form.next_review_at || undefined" :required="follow" :error="form.errors.follow_up_due_at" />
        </section>
      </form>
    </template>
    <template #action_buttons>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="submit('draft')">{{ sending === 'draft' ? 'A guardar…' : 'Guardar rascunho' }}</button>
        <button type="submit" form="supplier-assessment" class="ds-button ds-button-primary" :disabled="form.processing || !people.length">{{ sending === 'submit' ? 'A enviar…' : 'Enviar para decisão' }}</button>
      </div>
    </template>
  </SlideOver>
</template>
