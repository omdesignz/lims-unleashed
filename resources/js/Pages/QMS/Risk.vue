<script setup>
import { computed, ref } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { Archive, Pencil } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import RiskForm from './partials/RiskForm.vue'
import RiskMap from './partials/RiskMap.vue'
import ScalePicker from './partials/ScalePicker.vue'
import { levelFor, levelOf, riskStep } from '@/Support/risks.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  risk: { type: Object, required: true },
  ratings: { type: Array, required: true },
  history: { type: Array, default: () => [] },
  areas: { type: Object, required: true },
  kinds: { type: Object, required: true },
  treatments: { type: Object, required: true },
  people: { type: Array, default: () => [] },
  canManage: Boolean,
})
const open = computed(() => props.risk.status === 'open')
const step = computed(() => riskStep(props.risk))
const target = computed(() => (props.risk.target_likelihood ? [props.risk.target_likelihood, props.risk.target_impact] : null))
const editing = ref(false)
const rating = ref(false)
const archiving = ref(false)
const context = data => ({ ...data, context_lab_id: props.risk.lab_id, revision: props.risk.revision })
const rate = useForm({ likelihood: props.risk.likelihood, impact: props.risk.impact, note: '', next_review_at: '', plan_done: false, close: false })
function look() {
  rate.defaults({ likelihood: props.risk.likelihood, impact: props.risk.impact, note: '', next_review_at: '', plan_done: false, close: false }).reset()
  rating.value = true
}
const save = () => rate.transform(context).post(route('risks.rate', props.risk.id), { preserveScroll: true, onSuccess: () => { rating.value = false } })
const action = useForm({})
const reopen = () => action.transform(context).post(route('risks.reopen', props.risk.id), { preserveScroll: true })
const archive = () => action.transform(context).delete(route('risks.destroy', props.risk.id))
const run = { edit: () => { editing.value = true }, rate: look, reopen }
const labels = { edit: 'Completar', rate: 'Avaliar de novo', reopen: 'Reabrir' }
const opportunity = computed(() => props.risk.kind === 'opportunity')
const texts = computed(() => [['Causa', props.risk.cause], [opportunity.value ? 'Benefício' : 'Consequência', props.risk.effect], ['O que já se faz', props.risk.controls]].filter(([, text]) => text))
const facts = computed(() => [['Área', props.areas[props.risk.area]], ['Responsável', props.risk.owner], ['Avaliar de novo', props.risk.next_review_at ? formatDate(props.risk.next_review_at) : 'Sem data'], ...(props.risk.review_interval_months ? [['Intervalo', `${props.risk.review_interval_months} meses`]] : [])])
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <PageHeader :title="risk.title" :trail="[{ title: 'Riscos e oportunidades', url: route('risks.index') }, { title: risk.reference }]">
      <template #badges><StatusChip :tone="levelFor(risk).tone">{{ kinds[risk.kind] }}: {{ levelFor(risk).label.toLowerCase() }}</StatusChip><StatusChip v-if="!open" tone="done">Encerrado</StatusChip></template>
      <template v-if="canManage && open" #actions><button type="button" class="ds-button ds-button-secondary" @click="editing = true"><Pencil aria-hidden="true" class="size-4" /> Editar</button><button v-if="step?.action !== 'rate'" type="button" class="ds-button ds-button-primary" @click="look">Avaliar de novo</button></template>
    </PageHeader>
    <NextStepBar v-if="step" :label="open ? 'A seguir' : 'Situação'">{{ step.text }}<template v-if="canManage" #actions><button type="button" class="ds-button" :class="open ? 'ds-button-primary' : 'ds-button-secondary'" :disabled="action.processing" @click="run[step.action]()">{{ labels[step.action] }}</button></template></NextStepBar>
    <p v-if="action.hasErrors && !archiving" role="alert" class="pl-banner pl-banner-bad text-sm">{{ Object.values(action.errors).join(' ') }}</p>

    <div class="pl-dossier-grid">
      <div class="grid min-w-0 content-start gap-8">
        <section class="pl-panel" aria-labelledby="map-title">
          <header class="pl-panel-head"><h2 id="map-title" class="pl-k">Percurso</h2><span class="flex gap-4 text-xs text-[var(--pl-muted)]"><span class="ri-key"><i data-now /> Agora</span><span v-if="target" class="ri-key"><i data-target /> Pretendido</span></span></header>
          <div class="ri-map"><RiskMap :path="ratings.map(item => [item.likelihood, item.impact])" :target="target" />
            <ol class="ri-ratings"><li v-for="(item, index) in [...ratings].reverse()" :key="item.id" :data-first="index === 0 || undefined"><strong class="pl-num">{{ item.likelihood * item.impact }}</strong><div class="min-w-0"><p class="wrap-anywhere">{{ item.note }}</p><small>{{ item.by || 'Pessoa removida' }} · <time class="pl-num" :datetime="item.at">{{ formatDate(item.at) }}</time> · {{ levelFor({ kind: risk.kind, level: levelOf(item.likelihood, item.impact) }).label }}</small></div></li></ol>
          </div>
        </section>
        <section class="pl-panel" aria-labelledby="plan-title">
          <header class="pl-panel-head"><h2 id="plan-title" class="pl-k">{{ opportunity ? 'Aproveitamento' : 'Tratamento' }}</h2><StatusChip v-if="risk.plan_done_at" tone="ok">Feito a {{ formatDate(risk.plan_done_at) }}</StatusChip><StatusChip v-else-if="risk.due_at" :tone="risk.issues.includes('plan_late') ? 'bad' : 'neutral'">Até {{ formatDate(risk.due_at) }}</StatusChip></header>
          <div class="grid gap-1 p-5 text-sm"><p v-if="risk.treatment" class="font-semibold">{{ treatments[risk.kind][risk.treatment] }}</p><p v-if="risk.plan" class="whitespace-pre-line wrap-anywhere">{{ risk.plan }}</p><p v-else class="text-[var(--pl-muted)]">Ainda não está escrito o que se vai fazer.</p></div>
        </section>
        <section v-if="texts.length" class="pl-panel" aria-labelledby="about-title"><header class="pl-panel-head"><h2 id="about-title" class="pl-k">Descrição</h2></header><dl class="grid gap-4 p-5 text-sm"><div v-for="[label, text] in texts" :key="label"><dt class="font-semibold">{{ label }}</dt><dd class="whitespace-pre-line wrap-anywhere">{{ text }}</dd></div></dl></section>
      </div>
      <aside class="grid min-w-0 content-start gap-6">
        <dl class="pl-facts"><div v-for="[label, value] in facts" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd>{{ value || 'Por definir' }}</dd></div><div v-if="risk.audit" class="pl-fact"><dt>Origem</dt><dd><Link :href="route('internal-audits.show', risk.audit.id)" class="ds-link">Auditoria {{ risk.audit.reference }}</Link></dd></div></dl>
        <section v-if="history.length" class="pl-panel" aria-labelledby="history-title"><header class="pl-panel-head"><h2 id="history-title" class="pl-k">Histórico</h2></header><ol class="pl-history"><li v-for="entry in history" :key="entry.id"><h3>{{ entry.description }}</h3><p class="text-xs text-[var(--pl-muted)]">{{ entry.by || 'Sistema' }} · <time class="pl-num" :datetime="entry.at">{{ formatDate(entry.at, true) }}</time></p></li></ol></section>
        <button v-if="canManage" type="button" class="ds-button ds-button-ghost justify-self-start" @click="archiving = true"><Archive aria-hidden="true" class="size-4" /> Arquivar</button>
      </aside>
    </div>

    <RiskForm v-if="editing" :risk="risk" :lab-id="risk.lab_id" :areas="areas" :kinds="kinds" :treatments="treatments" :people="people" @closed="editing = false" />
    <FormPanel v-if="rating" :form="rate" title="Avaliar de novo" save="Guardar avaliação" @submit="save" @closed="rating = false">
      <ScalePicker v-model:likelihood="rate.likelihood" v-model:impact="rate.impact" :kind="risk.kind" class="ri-scale" :errors="{ likelihood: rate.errors.likelihood, impact: rate.errors.impact }" />
      <BaseTextarea v-model="rate.note" label="Porquê" :rows="3" maxlength="2000" required placeholder="O que mudou, ou porque ficou igual" :error="rate.errors.note" />
      <label v-if="risk.has_plan && !risk.plan_done_at" class="pl-choice"><CheckboxInput v-model="rate.plan_done" class="ds-checkbox" /><span><strong>O tratamento está feito</strong><small>{{ risk.plan }}</small></span></label>
      <label class="pl-choice"><CheckboxInput v-model="rate.close" class="ds-checkbox" /><span><strong>Encerrar</strong><small>Deixa de precisar de ser acompanhado.</small></span></label>
      <BaseInput v-if="!rate.close" v-model="rate.next_review_at" label="Avaliar de novo a" type="date" :hint="risk.review_interval_months ? `Em branco: daqui a ${risk.review_interval_months} meses` : ''" :error="rate.errors.next_review_at" />
    </FormPanel>
    <ConfirmDialog v-if="archiving" title="Arquivar este registo?" :description="`${risk.reference} deixa de aparecer na lista. As avaliações e o histórico ficam guardados.`" :confirm="action.processing ? 'A arquivar…' : 'Arquivar'" :disabled="action.processing" keep-open-on-confirm @confirmed="archive" @canceled="archiving = false"><p v-if="action.hasErrors" class="ds-field-error" role="alert">{{ Object.values(action.errors).join(' ') }}</p></ConfirmDialog>
  </div>
</template>

<style scoped>
.ri-map { display: grid; grid-template-columns: minmax(0, 1.1fr) minmax(0, 1fr); align-items: start; gap: 28px; padding: 20px; }
.ri-key { display: inline-flex; align-items: center; gap: 6px; }
.ri-key > i { width: 11px; height: 11px; border: 1.5px solid var(--pl-fg); }
.ri-key > [data-now] { background: var(--pl-fg); }
.ri-key > [data-target] { border-style: dashed; }
.ri-ratings > li { display: grid; grid-template-columns: 36px minmax(0, 1fr); gap: 12px; border-top: 1px solid var(--pl-line); padding: 12px 0; font-size: var(--type-body); }
.ri-ratings > li[data-first] { border-top: 0; padding-top: 0; }
.ri-ratings strong { font-size: var(--type-lead); line-height: 1.3; }
.ri-ratings > li:not([data-first]) strong { color: var(--pl-muted); font-weight: 500; }
.ri-ratings small { color: var(--pl-muted); font-size: var(--type-caption); }
.ri-scale { grid-template-columns: minmax(0, 1fr); }
@media (max-width: 1099px) { .ri-map { grid-template-columns: minmax(0, 1fr); } }
</style>
