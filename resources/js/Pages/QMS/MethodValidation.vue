<script setup>
import { computed, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Archive, FileDown, Pencil, Plus } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import StudyForm from './partials/StudyForm.vue'
import StudyPlot from './partials/StudyPlot.vue'
import ValidationForm from './partials/ValidationForm.vue'
import { details, exact, guides, issueWords, showLimits, showValue } from '@/Support/methodValidation.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({ validation: { type: Object, required: true }, studies: { type: Array, required: true }, characteristics: { type: Object, required: true }, kinds: { type: Object, required: true }, suggested: { type: Array, default: () => [] }, history: { type: Array, default: () => [] }, people: { type: Array, default: () => [] }, parameters: { type: Array, default: () => [] }, canManage: Boolean })
const approved = computed(() => props.validation.status === 'approved')
const unit = computed(() => props.validation.unit ?? '')
const nameOf = study => study.title || props.characteristics[study.characteristic]
const failed = computed(() => props.studies.filter(study => study.result.meets === false))
const open = computed(() => props.studies.filter(study => study.result.meets === null))
const step = computed(() => {
  if (approved.value) return props.validation.review_late ? { text: `Devia ter sido revisto a ${formatDate(props.validation.review_due_at)}.`, action: 'edit', label: 'Rever' } : null
  if (!props.studies.length) return { text: 'Comece pelas características que o uso exige.' }
  if (failed.value.length) return { text: `O método não cumpre: ${failed.value.map(nameOf).join(', ')}. Restrinja o uso ou repita o estudo.` }
  if (open.value.length) return { text: `Falta concluir: ${open.value.map(nameOf).join(', ')}.` }
  return { text: 'Todas as características cumprem. Escreva a conclusão para aprovar o método.', action: 'approve', label: 'Aprovar para uso' }
})
const editing = ref(false)
const studying = ref(null)
const approving = ref(false)
const approval = useForm({ conclusion: props.validation.conclusion ?? '', review_due_at: props.validation.review_due_at ?? '' })
const context = data => ({ ...data, context_lab_id: props.validation.lab_id, revision: props.validation.revision })
const approve = () => approval.transform(context).post(route('method-validations.approve', props.validation.id), { preserveScroll: true, onSuccess: () => { approving.value = false } })
const run = { edit: () => { editing.value = true }, approve: () => { approving.value = true } }
const archiving = ref(false)
const action = useForm({})
const archive = () => action.transform(context).delete(route('method-validations.destroy', props.validation.id))
const range = computed(() => (props.validation.range_min === null && props.validation.range_max === null ? '' : `${props.validation.range_min === null ? 'até ' : `${exact(props.validation.range_min)} a `}${props.validation.range_max === null ? '…' : exact(props.validation.range_max)}${unit.value ? ` ${unit.value}` : ''}`))
const facts = computed(() => [['Tipo', props.kinds[props.validation.kind]], ['Método', props.validation.method], ['Parâmetro', props.validation.parameter?.name], ['Matriz', props.validation.matrix], ['Intervalo', range.value], ['Responsável', props.validation.responsible], ['Rever até', props.validation.review_due_at && formatDate(props.validation.review_due_at)]])
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <PageHeader :title="validation.title" :trail="[{ title: 'Validação de métodos', url: route('method-validations.index') }, { title: validation.reference }]">
      <template #badges><StatusChip :tone="approved ? (validation.review_late ? 'wait' : 'ok') : failed.length ? 'bad' : 'run'">{{ approved ? (validation.review_late ? 'Por rever' : 'Aprovado para uso') : failed.length ? 'Não cumpre' : 'Em estudo' }}</StatusChip></template>
      <template #actions><a :href="route('method-validations.pdf', validation.id)" class="ds-button ds-button-secondary"><FileDown aria-hidden="true" class="size-4" /> Relatório</a><button v-if="canManage" type="button" class="ds-button ds-button-secondary" @click="editing = true"><Pencil aria-hidden="true" class="size-4" /> Editar</button></template>
    </PageHeader>
    <NextStepBar v-if="step" label="A seguir">{{ step.text }}<template v-if="canManage && step.action" #actions><button type="button" class="ds-button ds-button-primary" @click="run[step.action]()">{{ step.label }}</button></template></NextStepBar>
    <div class="pl-dossier-grid">
      <div class="grid min-w-0 content-start gap-8">
        <section v-if="approved" class="pl-panel" aria-labelledby="conclusion-title"><header class="pl-panel-head"><h2 id="conclusion-title" class="pl-k">Conclusão</h2></header><div class="grid gap-2 p-5 text-sm"><p class="whitespace-pre-line">{{ validation.conclusion }}</p><p class="text-[var(--pl-muted)]">Aprovado por {{ validation.approved_by || 'pessoa removida' }} a {{ formatDate(validation.approved_at) }}.</p></div></section>
        <section v-if="validation.requirements" class="pl-panel" aria-labelledby="requirements-title"><header class="pl-panel-head"><h2 id="requirements-title" class="pl-k">O que o uso exige</h2></header><p class="p-5 text-sm whitespace-pre-line wrap-anywhere">{{ validation.requirements }}</p></section>
        <section aria-labelledby="studies-title">
          <header class="mb-3 flex flex-wrap items-center justify-between gap-3"><h2 id="studies-title" class="text-sm font-semibold">Características estudadas</h2><button v-if="canManage" type="button" class="ds-button ds-button-secondary" @click="studying = { characteristic: suggested[0] ?? 'repeatability' }"><Plus aria-hidden="true" class="size-4" /> Característica</button></header>
          <ul v-if="studies.length" class="pl-ruled vs">
            <li v-for="study in studies" :key="study.id">
              <header><h3><button v-if="canManage" type="button" @click="studying = study">{{ nameOf(study) }}<Pencil aria-hidden="true" class="size-3.5" /></button><template v-else>{{ nameOf(study) }}</template></h3><StatusChip :tone="study.result.meets === null ? 'neutral' : study.result.meets ? 'ok' : 'bad'">{{ study.result.meets === null ? 'Por concluir' : study.result.meets ? 'Cumpre' : 'Não cumpre' }}</StatusChip></header>
              <template v-if="guides[study.characteristic]">
                <p class="vs-value"><strong class="pl-num">{{ showValue(study, study.result, unit) }}</strong><span>{{ guides[study.characteristic].measure }}{{ showLimits(study, unit) ? `, pretendido ${showLimits(study, unit)}` : '' }}</span></p>
                <p v-if="study.result.issue" class="text-sm text-[var(--pl-muted)]">{{ issueWords[study.result.issue] }}</p>
                <StudyPlot :study="study" />
                <dl><div v-for="[label, value] in details(study, study.result, unit)" :key="label"><dt>{{ label }}</dt><dd class="pl-num">{{ value }}</dd></div></dl>
              </template>
              <p v-if="study.notes" class="text-sm whitespace-pre-line wrap-anywhere">{{ study.notes }}</p>
              <small v-if="study.performed_at || study.performed_by">{{ [study.performed_at && formatDate(study.performed_at), study.performed_by].filter(Boolean).join(', ') }}</small>
            </li>
          </ul>
          <div v-if="canManage && suggested.length && !approved" class="vs-next"><p class="text-sm">{{ studies.length ? 'Costuma estudar-se também' : 'Costuma estudar-se' }}</p><div class="flex flex-wrap gap-2"><button v-for="key in suggested" :key="key" type="button" class="ds-button ds-button-secondary" @click="studying = { characteristic: key }"><Plus aria-hidden="true" class="size-4" /> {{ characteristics[key] }}</button></div></div>
        </section>
      </div>
      <aside class="grid min-w-0 content-start gap-6">
        <dl class="pl-facts"><div v-for="[label, value] in facts" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd>{{ value || 'Por definir' }}</dd></div></dl>
        <section v-if="history.length" class="pl-panel" aria-labelledby="history-title"><header class="pl-panel-head"><h2 id="history-title" class="pl-k">Histórico</h2></header><ol class="pl-history"><li v-for="entry in history" :key="entry.id"><h3>{{ entry.description }}</h3><p class="text-xs text-[var(--pl-muted)]">{{ entry.by || 'Sistema' }} · <time class="pl-num" :datetime="entry.at">{{ formatDate(entry.at, true) }}</time></p></li></ol></section>
        <button v-if="canManage" type="button" class="ds-button ds-button-ghost justify-self-start" @click="archiving = true"><Archive aria-hidden="true" class="size-4" /> Arquivar</button>
      </aside>
    </div>

    <ValidationForm v-if="editing" :validation="validation" :lab-id="validation.lab_id" :kinds="kinds" :people="people" :parameters="parameters" @closed="editing = false" />
    <StudyForm v-if="studying" :study="studying" :validation="validation" :characteristics="characteristics" :people="people" @closed="studying = null" />
    <FormPanel v-if="approving" :form="approval" title="Aprovar o método para uso" save="Aprovar" :general="['revision', 'context_lab_id', 'history', 'approval']" @submit="approve" @closed="approving = false"><BaseTextarea v-model="approval.conclusion" label="Conclusão" :rows="5" maxlength="10000" required placeholder="O método serve para quê, e com que limites?" :error="approval.errors.conclusion" /><BaseInput v-model="approval.review_due_at" label="Rever até" type="date" :error="approval.errors.review_due_at" /></FormPanel>
    <ConfirmDialog v-if="archiving" title="Arquivar este estudo?" description="Deixa de aparecer na lista. As leituras e o histórico ficam guardados." :confirm="action.processing ? 'A arquivar…' : 'Arquivar'" :disabled="action.processing" keep-open-on-confirm @confirmed="archive" @canceled="archiving = false"><p v-if="action.hasErrors" class="ds-field-error" role="alert">{{ Object.values(action.errors).join(' ') }}</p></ConfirmDialog>
  </div>
</template>

<style scoped>
.vs { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 320px), 1fr)); border: 1px solid var(--pl-line); }
.vs > li { display: grid; align-content: start; gap: 12px; background: var(--pl-bg); padding: 18px 20px; }
.vs header { display: flex; align-items: start; justify-content: space-between; gap: 12px; }
.vs h3 { font-size: var(--type-body); font-weight: 600; }
.vs h3 > button { display: inline-flex; align-items: center; gap: 8px; text-align: left; }
.vs h3 > button:hover { color: var(--pl-accent-text); }
.vs h3 svg { flex: none; color: var(--pl-muted); }
.vs-value { display: grid; gap: 2px; }
.vs-value > strong { font-size: var(--type-section); font-weight: 500; line-height: 1.1; }
.vs-value > span, .vs small { color: var(--pl-muted); font-size: var(--type-caption); }
.vs dl { font-size: var(--type-caption); }
.vs dl > div { display: flex; justify-content: space-between; gap: 12px; border-top: 1px solid var(--pl-line); padding: 5px 0; }
.vs dt { color: var(--pl-muted); }
.vs-next { display: grid; gap: 10px; margin-top: 20px; }
</style>
