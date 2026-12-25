<script setup>
import { useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { exact, range, showLimits, showValue } from '@/Support/methodValidation.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({ event: String, validation: Object, studies: Array, characteristics: Object })
const emit = defineEmits(['closed'])
const method = props.validation
const affected = method.dependentBudgets.filter(budget => budget.approved_version === method.plan_version)
const actions = {
  start: ['Confirmar plano v' + (method.plan_version + 1), 'Iniciar estudo'],
  submit: ['Submeter para revisão', 'Submeter estudo'],
  approve: ['Autorizar o método para uso', 'Aprovar método'],
  return: ['Devolver para correcção', 'Devolver estudo'],
  replan: ['Reabrir plano', 'Reabrir plano'],
}
const [title, save] = actions[props.event]
const form = useForm({
  context_lab_id: method.lab_id, revision: method.revision,
  ...({
    submit: { conclusion: method.conclusion ?? '' },
    approve: { review_note: '', review_due_at: '', confirmed: false },
    return: { reason: '' }, replan: { reason: '' },
  }[props.event]),
})
const summary = ['submit', 'approve', 'start'].includes(props.event)
const submit = () => form.post(route('method-validations.' + props.event, method.id), { preserveScroll: true, onSuccess: () => emit('closed') })
</script>

<template>
  <FormPanel :form="form" :title="title" :save="save" :description="method.reference + ' · ' + method.title" :size="summary ? 'wide' : 'narrow'"
    :general="['revision', 'context_lab_id', 'history', 'workflow', 'approval', 'plan', 'criteria']" @submit="submit" @closed="emit('closed')">
    <template v-if="summary">
      <div class="grid gap-2 text-sm wrap-anywhere">
        <strong>{{ [method.method, method.parameter?.name, method.matrix, range(method)].filter(Boolean).join(' · ') }}</strong>
        <p class="whitespace-pre-line">{{ method.requirements }}</p>
        <p class="text-[var(--pl-muted)]">{{ method.responsible }} · Concluir até {{ formatDate(method.plan_due_at) }}</p>
      </div>
      <ul class="divide-y divide-[var(--pl-line)] border-y border-[var(--pl-line)] text-sm">
        <li v-for="row in studies" :key="row.id" class="flex flex-wrap justify-between gap-2 py-3">
          <div class="min-w-0 flex-1 wrap-anywhere">
            <strong>{{ row.title || characteristics[row.characteristic] }}</strong>
            <p class="text-[var(--pl-muted)]">{{ [showLimits(row, method.unit), row.minimum_count && 'Mín. ' + row.minimum_count, row.criterion].filter(Boolean).join(' · ') }}</p>
          </div>
          <span v-if="event !== 'start'" class="text-[var(--pl-ok)]">{{ row.result.value == null ? 'Cumpre' : showValue(row, row.result, method.unit) + ' · Cumpre' }}</span>
        </li>
      </ul>
      <div v-if="method.uncertainty_max != null || method.budget" class="text-sm">
        <p v-if="method.uncertainty_max != null">U máxima de {{ exact(method.uncertainty_max) }} {{ method.uncertainty_expression === 'relative' ? '%' : method.unit }}</p>
        <p v-if="event !== 'start' && method.budget">{{ method.budget.reference }} · U = {{ method.uncertainty_expression === 'relative' ? exact(method.budget.relative) + ' %' : exact(method.budget.absolute) + ' ' + method.budget.unit }}</p>
      </div>
    </template>
    <p v-if="event === 'start'" class="pl-banner text-sm">O âmbito e os critérios ficam fixos nesta versão. Qualquer alteração posterior exige uma revisão justificada.</p>
    <BaseTextarea v-else-if="event === 'submit'" v-model="form.conclusion" label="Conclusão sobre a aptidão do método" :rows="5" required minlength="5" maxlength="10000"
      placeholder="Para que uso é adequado? Indique as condições e limitações." :error="form.errors.conclusion" />
    <template v-else-if="event === 'approve'">
      <div class="grid gap-1 text-sm">
        <h3 class="pl-k">Conclusão de {{ method.submission.by }}</h3>
        <p class="whitespace-pre-line wrap-anywhere">{{ method.conclusion }}</p>
      </div>
      <p v-if="method.self_review" class="pl-banner pl-banner-warn text-sm">
        Não há outro responsável autorizado com acesso a todas as evidências. Ficará registado que submeteu e aprovou este estudo.
      </p>
      <BaseTextarea v-model="form.review_note" label="Fundamentação da aprovação" :rows="3" required minlength="5" maxlength="3000" :error="form.errors.review_note" />
      <BaseInput v-model="form.review_due_at" label="Próxima revisão" type="date" :min="method.earliest_review_date" required :error="form.errors.review_due_at" />
      <label class="flex items-start gap-3 text-sm">
        <CheckboxInput v-model="form.confirmed" class="mt-0.5 size-4 shrink-0" required />
        Conferi os critérios, os resultados e as evidências. Autorizo o uso no âmbito indicado.
      </label>
      <p v-if="form.errors.confirmed" class="ds-field-error">{{ form.errors.confirmed }}</p>
    </template>
    <template v-else>
      <p class="pl-banner text-sm">{{ event === 'return' ? 'O responsável poderá corrigir os resultados e voltar a submetê-los. Os critérios mantêm-se.' : 'O método volta ao planeamento. A aprovação deixa de vigorar. Os resultados ficam guardados e terão de ser reconfirmados.' }}</p>
      <p v-if="event === 'replan' && method.stage === 'approved' && affected.length" class="pl-banner pl-banner-warn text-sm wrap-anywhere">
        {{ affected.length === 1 ? 'Este orçamento ficará suspenso' : 'Estes orçamentos ficarão suspensos' }} para novos resultados · {{ affected.map(item => item.reference).join(', ') }}
      </p>
      <BaseTextarea v-model="form.reason" :label="event === 'return' ? 'O que precisa de correcção?' : 'Motivo da revisão'" :rows="4" required minlength="5" maxlength="3000" :error="form.errors.reason" />
    </template>
  </FormPanel>
</template>
