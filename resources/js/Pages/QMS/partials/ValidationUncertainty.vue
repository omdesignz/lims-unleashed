<script setup>
import { computed, ref } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { ArrowUpRight, Plus } from '@lucide/vue'
import { budgetLabel } from '@/Support/uncertainty.mjs'
import { exact } from '@/Support/methodValidation.mjs'
import { formatDate } from '@/Utils/presentation.mjs'
import FormPanel from '@/Components/plano/FormPanel.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import ValidationSourcePicker from './ValidationSourcePicker.vue'
import BudgetForm from './BudgetForm.vue'

const props = defineProps({ validation: Object, access: Object, writable: Boolean, parameters: Array, expressions: Object })
const method = computed(() => props.validation)
const current = computed(() => method.value.budget)
const candidate = computed(() => method.value.candidateBudget)
const hasTarget = computed(() => method.value.uncertainty_max != null)
const unit = computed(() => method.value.uncertainty_expression === 'relative' ? '%' : method.value.unit)
const creating = ref(false)
const modal = ref('')
const form = useForm({ choice: null, revision: '' })
const value = budget => exact(budget[method.value.uncertainty_expression ?? budget.expression]) + ' ' + ((method.value.uncertainty_expression ?? budget.expression) === 'relative' ? '%' : budget.unit)
function choose(operation, choice = null) {
  form.clearErrors()
  form.defaults({ choice, revision: method.value.revision })
  form.reset()
  modal.value = operation
}
function submit() {
  if (modal.value !== 'remove' && !form.choice) return form.setError('budget_id', 'Escolha o orçamento aprovado.')
  form.transform(data => ({
    context_lab_id: method.value.lab_id, revision: data.revision,
    budget_id: data.choice?.id ?? null, budget_revision: data.choice?.revision ?? null,
  })).post(route('method-validations.budget', method.value.id), { preserveScroll: true, onSuccess: () => { modal.value = '' } })
}
const draft = computed(() => ({
  title: method.value.title, parameter_id: method.value.parameter_id, method: method.value.method, matrix: method.value.matrix,
  unit: method.value.unit, range_min: method.value.range_min, range_max: method.value.range_max, expression: method.value.uncertainty_expression ?? 'absolute',
  target_uncertainty: method.value.uncertainty_max, notes: 'Estudo ' + method.value.reference + (method.value.plan_version ? ' v' + method.value.plan_version : ''),
}))
</script>

<template>
  <section id="method-uncertainty" tabindex="-1" class="pl-panel min-w-0 scroll-mt-24" aria-labelledby="uncertainty-title">
    <header class="pl-panel-head flex-wrap gap-2">
      <h2 id="uncertainty-title" class="pl-k">Incerteza de medição</h2>
      <StatusChip v-if="method.status !== 'draft' && (method.has_budget || hasTarget)" :tone="method.budget_issue ? 'wait' : 'ok'">
        {{ method.budget_issue ? 'Por conferir' : hasTarget ? 'Cumpre' : 'Associado' }}
      </StatusChip>
    </header>
    <div class="grid min-w-0 gap-3 p-5 text-sm wrap-anywhere">
      <div v-if="current || hasTarget" class="flex flex-wrap gap-x-8 gap-y-3">
        <p v-if="current" class="grid gap-1"><span class="text-[var(--pl-muted)]">U do orçamento</span><strong class="pl-num text-lg">{{ value(current) }}</strong></p>
        <p v-if="hasTarget" class="grid gap-1"><span class="text-[var(--pl-muted)]">Máximo do plano</span><strong class="pl-num text-lg">{{ exact(method.uncertainty_max) }} {{ unit }}</strong></p>
      </div>
      <template v-if="current">
        <Link v-if="current.url" :href="current.url" class="ds-link w-fit">{{ budgetLabel(current) }} · {{ current.title }} <ArrowUpRight aria-hidden="true" class="inline size-3.5" /></Link>
        <p v-else>{{ budgetLabel(current) }} · {{ current.title }}</p>
        <p class="text-[var(--pl-muted)]">{{ [current.level != null && 'Nível ' + exact(current.level) + ' ' + current.unit, current.coverage_factor && 'k = ' + exact(current.coverage_factor),
          current.approved && 'Aprovado a ' + formatDate(current.approved), current.due && 'Rever até ' + formatDate(current.due)].filter(Boolean).join(' · ') }}</p>
      </template>
      <p v-else-if="method.has_budget">O orçamento associado requer permissão para consultar a incerteza.</p>
      <p v-if="method.status === 'draft'" class="text-[var(--pl-muted)]">{{ hasTarget ? 'Confirme o plano para associar um orçamento aprovado.' : 'Pode definir um máximo de incerteza no plano.' }}</p>
      <p v-else-if="method.budget_issue" class="pl-banner pl-banner-warn">{{ method.budget_issue }}</p>
      <p v-else-if="!method.parameter_id || !method.unit" class="text-[var(--pl-muted)]">O orçamento requer parâmetro e unidade no plano.</p>
      <p v-else-if="!method.has_budget && method.stage !== 'approved'" class="text-[var(--pl-muted)]">Pode associar um orçamento aprovado para este parâmetro, âmbito e unidade.</p>
      <p v-if="method.stage === 'approved' && access.newBudget && method.parameter_id && method.unit" class="text-[var(--pl-muted)]">
        Os resultados de precisão e veracidade aprovados ficam disponíveis como fontes em novos orçamentos compatíveis.
      </p>
      <div v-if="candidate && writable" class="grid gap-2 border-y border-[var(--pl-line)] py-3">
        <h3 class="pl-k">Orçamento de origem</h3>
        <Link :href="route('uncertainty-budgets.show', { budget: candidate.id, study: method.id })" class="ds-link w-fit">{{ budgetLabel(candidate) }} · {{ candidate.title }}</Link>
        <p v-if="candidate.issue" class="text-[var(--pl-muted)]">{{ candidate.issue }}</p>
        <button v-else type="button" class="ds-button ds-button-secondary w-fit" @click="choose('link', candidate)">Conferir e associar {{ budgetLabel(candidate) }}</button>
      </div>
      <div v-if="method.dependentBudgets.length" class="grid min-w-0 gap-2 border-t border-[var(--pl-line)] pt-3">
        <h3 class="pl-k">Orçamentos que usam este estudo</h3>
        <div v-for="budget in method.dependentBudgets" :key="budget.id" class="grid gap-1">
          <Link :href="budget.url" class="ds-link w-fit">{{ budgetLabel(budget) }} · {{ budget.title }}</Link>
          <p v-if="budget.approved_version != null">Aprovado com {{ budget.approved_version ? 'o plano v' + budget.approved_version : 'o estudo anterior' }}</p>
          <p v-if="budget.active_version != null && budget.active_version !== budget.approved_version">Fonte em preparação · {{ budget.active_version ? 'Plano v' + budget.active_version : 'Estudo anterior' }}</p>
          <p v-if="budget.approved_version != null && (budget.approved_version !== method.plan_version || method.stage !== 'approved')" class="text-[var(--pl-bad)]">Rever antes de novo uso</p>
        </div>
      </div>
      <div v-if="method.parameter_id && method.unit && access.budgets && (writable || (method.stage === 'approved' && access.newBudget))" class="flex flex-wrap items-center gap-2">
        <template v-if="writable">
          <button type="button" class="ds-button ds-button-secondary" @click="choose('link')">{{ current ? 'Rever associação' : 'Associar orçamento' }}</button>
          <button v-if="current" type="button" class="ds-button ds-button-ghost" @click="choose('remove')">Desassociar</button>
        </template>
        <button v-if="access.newBudget" type="button" class="ds-button ds-button-ghost" @click="creating = true"><Plus aria-hidden="true" class="size-4" /> Novo orçamento</button>
      </div>
    </div>
    <FormPanel v-if="modal" :form="form" :title="modal === 'remove' ? 'Desassociar orçamento' : 'Associar orçamento'" :save="modal === 'remove' ? 'Desassociar' : 'Associar'"
      :general="['revision', 'context_lab_id', 'history', 'workflow', 'budget_revision']" @submit="submit" @closed="modal = ''">
      <p v-if="modal === 'remove'" class="text-sm">Retirar a ligação a {{ current?.reference }}? O orçamento mantém-se no registo de incerteza.</p>
      <template v-else>
        <p class="text-sm">{{ [method.parameter?.name, method.method, method.matrix, method.unit].filter(Boolean).join(' · ') }}</p>
        <ValidationSourcePicker v-model="form.choice" :validation="method" kind="budget" :error="form.errors.budget_id" />
        <div v-if="form.choice" class="grid gap-2 text-sm" role="status">
          <p>U = <strong>{{ value(form.choice) }}</strong><span v-if="hasTarget"> · Máximo de {{ exact(method.uncertainty_max) }} {{ unit }}</span></p>
          <p v-if="hasTarget && form.choice[method.uncertainty_expression] > method.uncertainty_max" class="pl-banner pl-banner-warn">Ultrapassa o máximo previsto. O estudo ficará por concluir.</p>
          <a :href="route('uncertainty-budgets.show', form.choice.id)" target="_blank" rel="noopener" class="ds-link">Conferir orçamento <ArrowUpRight aria-hidden="true" class="inline size-3.5" /></a>
        </div>
      </template>
    </FormPanel>
    <BudgetForm v-if="creating" :budget="draft" :origin-study="method.id" :lab-id="method.lab_id" :parameters="parameters" :expressions="expressions" @closed="creating = false" />
  </section>
</template>
