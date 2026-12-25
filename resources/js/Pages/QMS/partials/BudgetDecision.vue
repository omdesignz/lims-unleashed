<script setup>
import { useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { figure, plain, statement } from '@/Support/uncertainty.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  budget: Object, sources: Array, methods: Array, event: String, earliestReview: String, submittedByMe: Boolean,
})
const emit = defineEmits(['closed'])
const budget = props.budget
const proposal = budget.submission
const result = budget.result
const unit = result.basis === 'relative' ? '%' : budget.unit
const above = result.meets_target === false
const version = budget.approval_version + 1
const [title, save] = {
  submit: ['Submeter a versão ' + version, 'Submeter para revisão'],
  approve: ['Aprovar a versão ' + version, 'Aprovar orçamento'],
  return: ['Devolver para correcção', 'Devolver orçamento'],
  withdraw: ['Suspender a utilização', 'Suspender versão'],
}[props.event]
const summary = ['submit', 'approve'].includes(props.event)
const form = useForm({
  context_lab_id: budget.lab_id, revision: budget.revision,
  ...({
    submit: { conclusion: proposal?.conclusion ?? '', independent_sources: false, basis: proposal?.basis ?? '', exception_reason: proposal?.exception_reason ?? '' },
    approve: { review_note: '', review_due_at: budget.review_due_at >= props.earliestReview ? budget.review_due_at : '', confirmed: false },
    return: { reason: '' }, withdraw: { reason: '' },
  }[props.event]),
})
function submit() {
  form.post(route('uncertainty-budgets.' + props.event, budget.id), { preserveScroll: true, onSuccess: () => emit('closed') })
}
</script>

<template>
  <FormPanel :form="form" :title="title" :save="save" :description="budget.reference + ' · ' + budget.title" :size="summary ? 'wide' : 'narrow'"
    :general="['revision', 'context_lab_id', 'history', 'workflow', 'approval']" @submit="submit" @closed="emit('closed')">
    <template v-if="summary">
      <div class="grid gap-1 text-sm wrap-anywhere">
        <p>{{ [budget.parameter?.name, budget.method, budget.matrix, budget.level != null && 'Nível ' + plain(budget.level) + ' ' + (budget.unit || '')].filter(Boolean).join(' · ') }}</p>
        <p class="pl-num text-xl font-semibold">{{ statement(result, budget.unit, budget.expression) }} · k = {{ plain(result.coverage_factor) }}</p>
        <p v-if="budget.factor_reason">Factor documentado · {{ budget.factor_reason }}</p>
        <p v-else class="text-[var(--pl-muted)]">Factor calculado para 95,45 % de abrangência.</p>
        <p v-if="budget.target_uncertainty != null" :class="above ? 'text-[var(--pl-bad)]' : 'text-[var(--pl-ok)]'">{{ above ? 'Acima do' : 'Dentro do' }} máximo de {{ plain(budget.target_uncertainty) }} {{ budget.expression === 'relative' ? '%' : budget.unit }}</p>
        <p v-if="!budget.parameter_id" class="pl-banner pl-banner-warn mt-2">Sem parâmetro, esta aprovação fica apenas no registo. O orçamento não será proposto nos resultados.</p>
      </div>
      <ul class="divide-y divide-[var(--pl-line)] border-y border-[var(--pl-line)] text-sm">
        <li v-for="source in sources.filter(item => item.is_active)" :key="source.id" class="flex flex-wrap justify-between gap-2 py-2">
          <div class="min-w-0 flex-1 wrap-anywhere"><strong>{{ source.title }}</strong>
            <p class="text-[var(--pl-muted)]">{{ source.evidence || source.estimation_method || (source.replicates ? source.replicates.length + ' leituras' : 'Estimativa documentada em conjunto') }}</p>
          </div>
          <span class="pl-num">u = {{ figure(source.contribution) }} {{ unit }}</span>
        </li>
      </ul>
    </template>
    <template v-if="event === 'submit'">
      <BaseTextarea v-model="form.conclusion" label="Conclusão sobre a utilização do orçamento" :rows="3" required minlength="5" maxlength="3000"
        placeholder="Indique o uso pretendido e onde se aplica esta estimativa." :error="form.errors.conclusion" />
      <BaseTextarea v-if="budget.undocumented.length" v-model="form.basis" label="Origem das estimativas sem referência" :hint="budget.undocumented.join(' · ')" :rows="2" required minlength="5" maxlength="2000" :error="form.errors.basis" />
      <BaseTextarea v-if="above" v-model="form.exception_reason" label="Utilização permitida e limitações acima do máximo" hint="A limitação será visível a quem registar e rever resultados." :rows="3" required minlength="5" maxlength="2000" :error="form.errors.exception_reason" />
      <label class="flex items-start gap-3 text-sm"><CheckboxInput v-model="form.independent_sources" required class="ds-checkbox mt-0.5 shrink-0" />
        Confirmei que as contribuições não estão duplicadas e que não há correlações relevantes entre elas.</label>
      <p v-if="form.errors.independent_sources" class="ds-field-error">{{ form.errors.independent_sources }}</p>
      <p class="text-sm text-[var(--pl-muted)]">O âmbito e as fontes ficam bloqueados até à decisão. Se houver correlações, reveja o modelo antes de submeter.</p>
    </template>
    <template v-else-if="event === 'approve'">
      <div class="grid gap-2 text-sm whitespace-pre-line wrap-anywhere">
        <h3 class="pl-k">{{ proposal.by }} · {{ formatDate(proposal.at) }}</h3>
        <p>{{ proposal.conclusion }}</p>
        <p v-if="proposal.basis">Estimativas · {{ proposal.basis }}</p>
        <p v-if="proposal.exception_reason" class="pl-banner pl-banner-warn">Utilização limitada · {{ proposal.exception_reason }}</p>
      </div>
      <p v-if="submittedByMe" class="pl-banner pl-banner-warn text-sm">Não há outro responsável autorizado com acesso às evidências. Ficará registado que submeteu e aprovou esta versão.</p>
      <p v-if="methods.length && budget.approved_result" class="text-sm">A nova versão exige reconfirmação nos estudos associados · {{ methods.map(method => method.reference).join(', ') }}</p>
      <BaseTextarea v-model="form.review_note" label="Fundamentação da aprovação" :rows="3" required minlength="5" maxlength="3000" :error="form.errors.review_note" />
      <BaseInput v-model="form.review_due_at" label="Rever até" type="date" :min="earliestReview" required :error="form.errors.review_due_at" />
      <label class="flex items-start gap-3 text-sm"><CheckboxInput v-model="form.confirmed" required class="ds-checkbox mt-0.5 shrink-0" />
        Conferi o cálculo, as evidências e os limites de aplicação. Autorizo esta versão no âmbito indicado.</label>
      <p v-if="form.errors.confirmed" class="ds-field-error">{{ form.errors.confirmed }}</p>
    </template>
    <template v-else>
      <p v-if="event === 'withdraw'" class="pl-banner pl-banner-warn text-sm">
        A versão aprovada deixa de poder ser usada em novos resultados. Os estudos associados ficam por rever e os relatórios emitidos mantêm o valor registado.
        <template v-if="budget.status === 'submitted'">A versão em revisão será devolvida.</template>
      </p>
      <p v-else class="text-sm">A equipa poderá alterar as fontes e o âmbito e voltar a submeter o orçamento.</p>
      <BaseTextarea v-model="form.reason" :label="event === 'return' ? 'O que deve ser corrigido?' : 'Motivo da suspensão'" :rows="4" required minlength="5" maxlength="3000" :error="form.errors.reason" />
    </template>
  </FormPanel>
</template>
