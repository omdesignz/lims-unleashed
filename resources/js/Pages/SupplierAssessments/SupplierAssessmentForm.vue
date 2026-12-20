<script setup>
import { computed, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import Combobox from '@/Components/combobox.vue'
import SlideOver from '@/Components/slide-over.vue'
import { decisions, performanceNote, risks, scoreFields, totalScore } from '@/Support/supplierAssessments.mjs'
import { laboratoryDate, shiftCalendarDay } from '@/Utils/presentation.mjs'

/** A new assessment starts from the last one, so only what changed has to be touched. */
const props = defineProps({
  supplier: { type: Object, default: null },
  assessment: { type: Object, default: null },
  suppliers: { type: Array, default: () => [] },
  departments: { type: Array, default: () => [] },
  performance: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['closed'])

const today = laboratoryDate(new Date())
const last = props.assessment ?? props.supplier?.current ?? {}
const form = useForm({
  inventory_item_supplier_id: props.supplier?.id ?? null,
  department_id: last.department_id ?? null,
  assessment_date: props.assessment?.assessment_date ?? today,
  next_review_at: props.assessment ? props.assessment.next_review_at ?? '' : shiftCalendarDay(today, 0, 12),
  status: last.status ?? 'approved',
  risk_level: last.risk_level ?? 'medium',
  ...Object.fromEntries(scoreFields.map(({ key }) => [key, last[key] ?? null])),
  approved_supplier: last.approved_supplier ?? true,
  is_active: props.assessment?.is_active ?? true,
  evidence_reference: props.assessment?.evidence_reference ?? '',
  strengths: last.strengths ?? '',
  gaps: last.gaps ?? '',
  corrective_actions: last.corrective_actions ?? '',
  follow_up_actions: last.follow_up_actions ?? '',
  notes: props.assessment?.notes ?? '',
})

const option = ({ id, name }) => ({ value: id, label: name })
const supplierOption = ref(props.supplier ? option(props.supplier) : null)
const departmentOption = ref(props.departments.filter(({ id }) => id === last.department_id).map(option)[0] ?? null)
watch(supplierOption, selected => { form.inventory_item_supplier_id = selected?.value ?? null })
watch(departmentOption, selected => { form.department_id = selected?.value ?? null })
// A suspended or rejected supplier cannot stay on the approved list.
watch(() => form.status, status => { form.approved_supplier = ['approved', 'conditional'].includes(status) })

const evidence = computed(() => props.performance[form.inventory_item_supplier_id] ?? null)
const total = computed(() => totalScore(form))
const suggestion = key => evidence.value?.[key] ?? null

function submit() {
  if (form.processing) return
  form.clearErrors()
  const options = {
    preserveScroll: true,
    onSuccess: () => emit('closed'),
    onHttpException: () => { form.setError('request', 'Não foi possível guardar. Actualize a página e verifique a autorização.'); return false },
    onNetworkError: () => { form.setError('request', 'Falha de ligação. O que escreveu foi mantido; tente novamente.'); return false },
  }
  if (props.assessment) form.put(route('supplier-assessments.update', props.assessment.id), options)
  else form.post(route('supplier-assessments.store'), options)
}
</script>

<template>
  <SlideOver :title="assessment ? 'Corrigir avaliação' : supplier?.current ? 'Reavaliar fornecedor' : 'Avaliar fornecedor'" :description="supplier?.name ?? 'Quem fornece, com que qualidade e até quando vale a decisão.'" :disabled="form.processing" @closed="$emit('closed')">
    <template #content>
      <form id="supplier-assessment" class="space-y-8 p-6" :aria-busy="form.processing" @submit.prevent="submit">
        <p v-if="form.errors.request" role="alert" class="ds-alert ds-alert-danger">{{ form.errors.request }}</p>
        <p v-if="supplier?.current && !assessment" class="pl-banner text-sm"><span>Começa com os valores da última avaliação. Altere o que mudou.</span></p>

        <div class="pl-form-grid">
          <div class="ds-field-group">
            <Combobox v-model="supplierOption" title-label="Fornecedor" :options="suppliers.map(option)" :disable-input="Boolean(supplier)" :has-error="Boolean(form.errors.inventory_item_supplier_id)" placeholder="Pesquisar fornecedor" />
            <p v-if="form.errors.inventory_item_supplier_id" class="ds-field-error" role="alert">{{ form.errors.inventory_item_supplier_id }}</p>
          </div>
          <div class="ds-field-group">
            <Combobox v-model="departmentOption" title-label="Departamento" :options="departments.map(option)" :has-error="Boolean(form.errors.department_id)" placeholder="Todos os departamentos" />
            <p v-if="form.errors.department_id" class="ds-field-error" role="alert">{{ form.errors.department_id }}</p>
          </div>
        </div>

        <section class="space-y-4" aria-labelledby="scores-title">
          <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
              <h3 id="scores-title" class="pl-d3">Desempenho</h3>
              <p class="mt-1 text-sm text-[var(--pl-muted)]">{{ performanceNote(evidence) || 'De 1, muito fraco, a 5, muito bom.' }}</p>
            </div>
            <p class="text-right" aria-live="polite"><span class="pl-d2 pl-num">{{ total ?? '—' }}</span><span class="block text-xs text-[var(--pl-muted)]">em 100</span></p>
          </header>
          <div class="divide-y divide-[var(--pl-line)] border-y border-[var(--pl-line)]">
            <fieldset v-for="field in scoreFields" :key="field.key" class="grid items-center gap-3 py-3 sm:grid-cols-[minmax(0,1fr)_auto]">
              <legend class="sr-only">{{ field.label }}, de 1 a 5</legend>
              <div aria-hidden="true"><span class="block text-sm font-semibold">{{ field.label }}</span><span class="text-xs text-[var(--pl-muted)]">{{ field.hint }}</span></div>
              <div class="flex flex-wrap items-center gap-2 sm:justify-end">
                <button v-if="suggestion(field.key) && form[field.key] !== suggestion(field.key)" type="button" class="ds-link text-xs" @click="form[field.key] = suggestion(field.key)">Os pedidos sugerem {{ suggestion(field.key) }}</button>
                <div class="pl-segmented" role="group" :aria-label="`${field.label}, de 1 a 5`">
                  <button v-for="value in 5" :key="value" type="button" class="min-w-10" :aria-pressed="form[field.key] === value" @click="form[field.key] = form[field.key] === value ? null : value">{{ value }}</button>
                </div>
              </div>
              <p v-if="form.errors[field.key]" class="ds-field-error sm:col-span-2" role="alert">{{ form.errors[field.key] }}</p>
            </fieldset>
          </div>
        </section>

        <section class="space-y-6" aria-labelledby="decision-title">
          <h3 id="decision-title" class="pl-d3">Decisão</h3>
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
            <BaseInput v-model="form.assessment_date" type="date" label="Data da avaliação" :error="form.errors.assessment_date" required />
            <div class="pl-span-2 space-y-3">
              <BaseInput v-model="form.next_review_at" type="date" label="Próxima revisão" :min="form.assessment_date" :error="form.errors.next_review_at" />
              <div class="flex flex-wrap gap-2" role="group" aria-label="Prazos rápidos">
                <button v-for="[label, months] in [['3 meses', 3], ['6 meses', 6], ['1 ano', 12], ['2 anos', 24]]" :key="months" type="button" class="ds-chip" :aria-pressed="form.next_review_at === shiftCalendarDay(form.assessment_date || today, 0, months)" @click="form.next_review_at = shiftCalendarDay(form.assessment_date || today, 0, months)">{{ label }}</button>
              </div>
            </div>
          </div>
          <label class="flex min-h-11 items-center gap-3 text-sm"><CheckboxInput v-model="form.approved_supplier" class="ds-checkbox" /> Consta da lista de fornecedores aprovados</label>
          <p v-if="form.risk_level === 'critical' && !form.approved_supplier && ['approved', 'conditional'].includes(form.status)" class="ds-field-hint">Com risco crítico e fora da lista, os novos pedidos também ficam bloqueados.</p>
          <label v-if="assessment" class="flex min-h-11 items-center gap-3 text-sm"><CheckboxInput v-model="form.is_active" class="ds-checkbox" /> Esta avaliação está em vigor</label>
        </section>

        <section class="space-y-6" aria-labelledby="evidence-title">
          <h3 id="evidence-title" class="pl-d3">Fundamentos</h3>
          <BaseInput v-model="form.evidence_reference" label="Referência da evidência" placeholder="Relatório, auditoria ou registo" :error="form.errors.evidence_reference" maxlength="255" />
          <div class="pl-form-grid">
            <BaseTextarea v-model="form.strengths" label="Pontos fortes" :rows="3" :error="form.errors.strengths" maxlength="5000" />
            <BaseTextarea v-model="form.gaps" label="Lacunas e riscos" :rows="3" :error="form.errors.gaps" maxlength="5000" />
            <BaseTextarea v-model="form.corrective_actions" label="Acções pedidas ao fornecedor" :rows="3" :error="form.errors.corrective_actions" maxlength="5000" />
            <BaseTextarea v-model="form.follow_up_actions" label="Como o laboratório vai seguir" :rows="3" :error="form.errors.follow_up_actions" maxlength="5000" />
          </div>
          <BaseTextarea v-model="form.notes" label="Notas" :rows="2" :error="form.errors.notes" maxlength="5000" />
        </section>
      </form>
    </template>
    <template #action_buttons>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" class="ds-button ds-button-ghost" :disabled="form.processing" @click="$emit('closed')">Cancelar</button>
        <button type="submit" form="supplier-assessment" class="ds-button ds-button-primary" :disabled="form.processing || !form.inventory_item_supplier_id">{{ form.processing ? 'A guardar…' : assessment ? 'Guardar correcção' : 'Registar avaliação' }}</button>
      </div>
    </template>
  </SlideOver>
</template>
