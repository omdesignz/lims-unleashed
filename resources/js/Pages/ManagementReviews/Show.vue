<script setup>
import { computed, ref, watch } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import { CalendarClock, Printer } from '@lucide/vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import Combobox from '@/Components/combobox.vue'
import Journey from '@/Components/plano/Journey.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { usePermission } from '@/Composables/usePermissions'
import ScheduleReview from '@/Pages/ManagementReviews/ScheduleReview.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import { decisionLines, listed, missingToConclude, reviewDistance, reviewStages } from '@/Support/managementReviews.mjs'
import { formatDate, formatQuantity } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  review: { type: Object, required: true },
  revision: { type: String, required: true },
  inputs: { type: Array, default: () => [] },
  period: { type: Object, required: true },
  previous: { type: Object, default: null },
  team: { type: Array, default: () => [] },
})

const { hasPermission } = usePermission()
const concluded = computed(() => props.review.status === 'completed')
const canEdit = computed(() => hasPermission('edit_occurrences'))
const writable = computed(() => canEdit.value && !concluded.value)
const scheduling = ref(false)
const people = computed(() => props.team.map(({ id, name }) => ({ value: id, label: name })))

const texts = ['summary', 'decisions', 'risks_and_opportunities', 'improvements']
const initial = () => ({
  ...Object.fromEntries(texts.map(field => [field, props.review[field] ?? ''])),
  approved_by_id: props.review.approved_by_id,
})
const form = useForm(initial())
const approver = ref(null)
const selectApprover = () => { approver.value = props.review.approved_by_id ? { value: props.review.approved_by_id, label: props.review.approved_by } : null }
selectApprover()
watch(approver, option => { form.approved_by_id = option?.value ?? null })

const unsaved = computed(() => Object.entries(initial()).some(([field, value]) => (form[field] ?? '') !== (value ?? '')))
const missing = computed(() => missingToConclude(form))
const lastDecisions = computed(() => decisionLines(props.previous?.decisions))
const outputs = computed(() => [
  ['Conclusão', props.review.summary],
  ['Decisões', decisionLines(props.review.decisions)],
  ['Riscos e oportunidades', props.review.risks_and_opportunities],
  ['Melhorias', props.review.improvements],
])

const steps = computed(() => {
  const position = Object.keys(reviewStages).indexOf(props.review.status)
  return [
    { label: 'Agendada', title: formatDate(props.review.review_date), note: concluded.value ? undefined : reviewDistance(props.review.review_date) },
    { label: 'Em curso', title: props.review.conducted_by || 'Por indicar', note: 'Condução' },
    { label: 'Concluída', title: props.review.approved_by, note: props.review.approved_at ? formatDate(props.review.approved_at, true) : undefined },
  ].map((step, index) => ({ ...step, state: index < position || concluded.value ? 'done' : index === position ? 'current' : 'todo' }))
})

const nextText = computed(() => ({
  planned: 'Leia os números do período. Ao começar, a direcção regista aqui a conclusão e as decisões.',
  in_progress: missing.value.length ? `Para concluir, falta ${listed(missing.value)}.` : 'Tudo preenchido. Ao concluir, a direcção é avisada.',
  completed: 'Revisão concluída. As decisões aparecem na próxima revisão para verificar o que foi feito.',
}[props.review.status]))

function save(status = props.review.status) {
  if (form.processing) return
  form.clearErrors()
  form.transform(data => ({ ...data, status, revision: props.revision })).put(route('management-reviews.update', props.review.id), {
    preserveScroll: true,
    onSuccess: () => {
      form.defaults(initial())
      form.reset()
      selectApprover()
    },
    onHttpException: () => { form.setError('request', 'Não foi possível guardar. Actualize a página e verifique a autorização.'); return false },
    onNetworkError: () => { form.setError('request', 'Falha de ligação. O que escreveu foi mantido; tente novamente.'); return false },
  })
}

const print = () => window.print()
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <Head :title="review.reference" />
    <PageHeader :trail="[{ title: 'Revisões pela gestão', url: route('management-reviews.index') }, { title: review.reference }]" :title="review.scope || 'Revisão pela gestão'">
      <template #badges><StatusChip :tone="reviewStages[review.status]?.tone">{{ reviewStages[review.status]?.label }}</StatusChip></template>
      <template #actions>
        <button type="button" class="ds-button ds-button-secondary" @click="print"><Printer aria-hidden="true" /> Imprimir</button>
        <button v-if="writable" type="button" class="ds-button ds-button-secondary" @click="scheduling = true"><CalendarClock aria-hidden="true" /> Alterar agenda</button>
      </template>
    </PageHeader>

    <Journey :steps="steps" label="Percurso da revisão" />

    <section class="pl-panel" aria-labelledby="review-inputs">
      <div class="pl-panel-head">
        <h2 id="review-inputs" class="font-semibold">O que aconteceu no período</h2>
        <span class="pl-num text-sm text-[var(--pl-muted)]">{{ formatDate(period.from) }} a {{ formatDate(period.to) }}</span>
      </div>
      <ul v-if="inputs.length" class="pl-ruled sm:grid-cols-2 xl:grid-cols-4">
        <li v-for="input in inputs" :key="input.key" class="bg-[var(--pl-bg)]">
          <component :is="input.url ? Link : 'div'" :href="input.url ?? undefined" class="group grid h-full content-start gap-1 p-4" :class="{ 'hover:bg-[var(--pl-layer)]': input.url }">
            <span class="text-sm text-[var(--pl-muted)]">{{ input.label }}</span>
            <span class="pl-d2 pl-num">{{ formatQuantity(input.value) }}</span>
            <span class="text-sm" :class="input.alert ? 'font-medium text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">{{ input.detail }}</span>
          </component>
        </li>
      </ul>
      <p v-else class="p-4 text-sm text-[var(--pl-muted)]">As suas permissões não incluem os registos que alimentam esta revisão.</p>
    </section>

    <div class="pl-dossier-grid">
      <section v-if="concluded" class="pl-panel min-w-0" aria-labelledby="review-outputs">
        <div class="pl-panel-head"><h2 id="review-outputs" class="font-semibold">O que a direcção decidiu</h2></div>
        <dl>
          <div v-for="[label, value] in outputs" :key="label" class="grid gap-2 border-b border-[var(--pl-line)] p-4 last:border-b-0 sm:grid-cols-[12rem_minmax(0,1fr)] sm:gap-6 sm:p-6">
            <dt class="font-semibold">{{ label }}</dt>
            <dd class="max-w-prose whitespace-pre-wrap leading-7">
              <ol v-if="Array.isArray(value) && value.length" class="list-decimal space-y-1 pl-5"><li v-for="line in value" :key="line">{{ line }}</li></ol>
              <template v-else>{{ (Array.isArray(value) ? '' : value) || 'Nada registado.' }}</template>
            </dd>
          </div>
        </dl>
      </section>

      <form v-else class="pl-panel min-w-0" aria-labelledby="review-form" :aria-busy="form.processing" @submit.prevent="save()">
        <div class="pl-panel-head"><h2 id="review-form" class="font-semibold">Conclusão e decisões</h2></div>
        <fieldset class="grid min-w-0 gap-6 p-4 sm:p-6" :disabled="!writable">
          <legend class="sr-only">Conclusão e decisões da revisão</legend>
          <p v-if="form.errors.request || form.errors.revision" role="alert" class="ds-alert ds-alert-danger">{{ form.errors.request || form.errors.revision }}</p>
          <BaseTextarea v-model="form.summary" label="Conclusão" hint="O sistema continua adequado e eficaz? O que mudou desde a última revisão?" :error="form.errors.summary" :rows="4" maxlength="20000" />
          <BaseTextarea v-model="form.decisions" label="Decisões" hint="Uma por linha, com quem faz e até quando. A próxima revisão começa por aqui." :error="form.errors.decisions" :rows="5" maxlength="20000" />
          <BaseTextarea v-model="form.risks_and_opportunities" label="Riscos e oportunidades" :error="form.errors.risks_and_opportunities" :rows="3" maxlength="20000" />
          <BaseTextarea v-model="form.improvements" label="Melhorias e recursos necessários" :error="form.errors.improvements" :rows="3" maxlength="20000" />
          <div class="ds-field-group max-w-md">
            <Combobox v-model="approver" title-label="Quem aprova" :options="people" :disable-input="!writable" :has-error="Boolean(form.errors.approved_by_id)" placeholder="Pesquisar no laboratório" />
            <p v-if="form.errors.approved_by_id" class="ds-field-error" role="alert">{{ form.errors.approved_by_id }}</p>
          </div>
          <div v-if="writable"><button type="submit" class="ds-button ds-button-secondary" :disabled="form.processing || !unsaved">Guardar rascunho</button></div>
        </fieldset>
      </form>

      <aside class="min-w-0">
        <section class="pl-panel" aria-labelledby="previous-review">
          <div class="pl-panel-head"><h2 id="previous-review" class="font-semibold">Decisões da revisão anterior</h2></div>
          <template v-if="previous">
            <ol v-if="lastDecisions.length" class="list-decimal space-y-2 p-4 pl-9 text-sm leading-6"><li v-for="line in lastDecisions" :key="line">{{ line }}</li></ol>
            <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Sem decisões registadas.</p>
            <p class="border-t border-[var(--pl-line)] p-4 text-sm"><Link :href="route('management-reviews.show', previous.id)" class="ds-link">{{ previous.scope || previous.reference }}</Link>, {{ formatDate(previous.review_date) }}</p>
          </template>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Esta é a primeira revisão concluída ou agendada. Os números cobrem os últimos doze meses.</p>
        </section>
      </aside>
    </div>

    <NextStepBar v-if="canEdit" :label="concluded ? 'Concluída' : 'Próximo passo'">
      {{ nextText }}
      <template #actions>
        <button v-if="review.status === 'planned'" type="button" class="ds-button ds-button-primary" :disabled="form.processing" @click="save('in_progress')">Começar revisão</button>
        <button v-else-if="review.status === 'in_progress'" type="button" class="ds-button ds-button-primary" :disabled="form.processing || missing.length > 0" @click="save('completed')">{{ form.processing ? 'A guardar…' : 'Concluir revisão' }}</button>
        <button v-else type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="save('in_progress')">Reabrir</button>
      </template>
    </NextStepBar>

    <ScheduleReview v-if="scheduling" :review="review" :revision="revision" :team="team" @closed="scheduling = false" />
  </div>
</template>
