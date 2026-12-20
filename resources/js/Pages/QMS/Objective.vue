<script setup>
import { computed, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Archive, Pencil } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import PlanoChart from '@/Components/plano/PlanoChart.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import DataTable from '@/Components/tables/DataTable.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import ObjectiveForm from './partials/ObjectiveForm.vue'
import { aim, amount, frequencies, periodName, standing, standingLabel } from '@/Support/objectives.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({ objective: { type: Object, required: true }, track: { type: Array, required: true }, indicators: { type: Array, required: true }, history: { type: Array, default: () => [] }, people: { type: Array, default: () => [] }, canManage: Boolean })
const state = computed(() => standing(props.objective, props.track))
const manual = computed(() => props.objective.source === 'manual')
const indicator = computed(() => props.indicators.find(item => item.key === props.objective.source))
const active = computed(() => props.objective.status === 'active')
const ended = computed(() => [...props.track].reverse())
const empty = computed(() => props.track.find(period => period.closed && period.value === null))
const name = period => periodName(period.start, props.objective.frequency)
const step = computed(() => {
  if (!active.value) return null
  if (manual.value && empty.value) return { text: `Falta o valor de ${name(empty.value)}.`, label: 'Registar', run: () => measure(empty.value) }
  if (state.value.key === 'missed' && !state.value.last.note) return { text: `${name(state.value.last)} ficou ${props.objective.direction === 'at_least' ? 'abaixo' : 'acima'} do pretendido. Escreva o que explica e o que se vai fazer.`, label: 'Explicar', run: () => measure(state.value.last) }
  return null
})

const editing = ref(false)
const measuring = ref(null)
const entry = useForm({ period_start: '', value: '', note: '' })
const context = data => ({ ...data, context_lab_id: props.objective.lab_id, revision: props.objective.revision })
function measure(period) {
  entry.clearErrors()
  Object.assign(entry, { period_start: period.start, value: period.value === null ? '' : String(period.value).replace('.', ','), note: period.note ?? '' })
  measuring.value = period
}
const save = () => entry.transform(({ value, ...data }) => context({ ...data, value: manual.value ? value : null })).post(route('quality-objectives.measure', props.objective.id), { preserveScroll: true, onSuccess: () => { measuring.value = null } })
const ending = ref(false)
const closure = useForm({ conclusion: '' })
const finish = () => closure.transform(context).post(route('quality-objectives.close', props.objective.id), { preserveScroll: true, onSuccess: () => { ending.value = false } })
const archiving = ref(false)
const action = useForm({})
const archive = () => action.transform(context).delete(route('quality-objectives.destroy', props.objective.id))
const facts = computed(() => [['Pretendido', aim(props.objective)], ['Medição', indicator.value ? indicator.value.label : 'Registo à mão'], ['Frequência', frequencies[props.objective.frequency].label], ['Responsável', props.objective.owner || 'Por definir'], ['Período', `Desde ${formatDate(props.objective.starts_on)}${props.objective.ends_on ? ` até ${formatDate(props.objective.ends_on)}` : ''}`]])
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <PageHeader :title="objective.title" :trail="[{ title: 'Objectivos da qualidade', url: route('quality-objectives.index') }, { title: objective.title }]" :lede="aim(objective)">
      <template #badges><StatusChip :tone="state.tone">{{ standingLabel(objective, state) }}</StatusChip></template>
      <template v-if="canManage" #actions><button type="button" class="ds-button ds-button-secondary" @click="editing = true"><Pencil aria-hidden="true" class="size-4" /> Editar</button><button v-if="active" type="button" class="ds-button ds-button-secondary" @click="ending = true">Encerrar</button></template>
    </PageHeader>
    <NextStepBar v-if="step" label="A seguir">{{ step.text }}<template v-if="canManage" #actions><button type="button" class="ds-button ds-button-primary" @click="step.run()">{{ step.label }}</button></template></NextStepBar>
    <div class="pl-dossier-grid">
      <div class="grid min-w-0 content-start gap-8">
        <section v-if="objective.conclusion" class="pl-panel" aria-labelledby="conclusion-title"><header class="pl-panel-head"><h2 id="conclusion-title" class="pl-k">Conclusão</h2></header><p class="p-5 text-sm whitespace-pre-line">{{ objective.conclusion }}</p></section>
        <PlanoChart v-if="track.some(period => period.value !== null)" :kind="track.length > 2 ? 'line' : 'column'" :label="objective.title" :categories="track.map(name)" :series="[{ name: objective.title, data: track.map(period => period.value) }]" format="decimal" :unit="objective.unit || ''" :reference="{ value: objective.target, label: 'Pretendido' }" :points="track.length > 2 ? true : null" hide-table />
        <section class="pl-panel" aria-labelledby="periods-title">
          <header class="pl-panel-head"><h2 id="periods-title" class="pl-k">Períodos</h2></header>
          <DataTable v-if="track.length"><thead><tr><th scope="col">Período</th><th scope="col" class="text-right">Valor</th><th scope="col">Situação</th><th scope="col">Nota</th><th v-if="canManage" scope="col"><span class="sr-only">Acções</span></th></tr></thead><tbody><tr v-for="period in ended" :key="period.start">
            <th scope="row" class="px-3 text-left whitespace-nowrap">{{ name(period) }}</th>
            <td class="text-right whitespace-nowrap"><span class="pl-num">{{ amount(period.value, objective.unit) }}</span><small v-if="period.detail" class="block text-[var(--pl-muted)]">{{ period.detail }}</small></td>
            <td><StatusChip v-if="!period.closed" tone="run">A decorrer</StatusChip><StatusChip v-else-if="period.value === null" :tone="manual ? 'wait' : 'neutral'">{{ manual ? 'Por registar' : 'Sem dados' }}</StatusChip><StatusChip v-else :tone="period.met ? 'ok' : 'bad'">{{ period.met ? 'Cumpre' : 'Não cumpre' }}</StatusChip></td>
            <td class="whitespace-pre-line wrap-anywhere">{{ period.note }}</td>
            <td v-if="canManage" class="text-right"><button type="button" class="ds-table-action" :aria-label="`${period.id || !manual ? 'Anotar' : 'Registar'} ${name(period)}`" @click="measure(period)">{{ manual ? (period.value === null ? 'Registar' : 'Corrigir') : period.note ? 'Alterar nota' : 'Anotar' }}</button></td>
          </tr></tbody></DataTable>
          <p v-else class="p-5 text-sm text-[var(--pl-muted)]">O primeiro período ainda não começou.</p>
        </section>
      </div>
      <aside class="grid min-w-0 content-start gap-6">
        <dl class="pl-facts"><div v-for="[label, value] in facts" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd>{{ value }}</dd></div></dl>
        <p v-if="indicator" class="text-sm text-[var(--pl-muted)]">{{ indicator.detail }}</p>
        <section v-if="objective.plan" class="pl-panel" aria-labelledby="plan-title"><header class="pl-panel-head"><h2 id="plan-title" class="pl-k">Como se vai lá chegar</h2></header><p class="p-5 text-sm whitespace-pre-line wrap-anywhere">{{ objective.plan }}</p></section>
        <section v-if="history.length" class="pl-panel" aria-labelledby="history-title"><header class="pl-panel-head"><h2 id="history-title" class="pl-k">Histórico</h2></header><ol class="pl-history"><li v-for="item in history" :key="item.id"><h3>{{ item.description }}</h3><p class="text-xs text-[var(--pl-muted)]">{{ item.by || 'Sistema' }} · <time class="pl-num" :datetime="item.at">{{ formatDate(item.at, true) }}</time></p></li></ol></section>
        <button v-if="canManage" type="button" class="ds-button ds-button-ghost justify-self-start" @click="archiving = true"><Archive aria-hidden="true" class="size-4" /> Arquivar</button>
      </aside>
    </div>

    <ObjectiveForm v-if="editing" :objective="objective" :lab-id="objective.lab_id" :indicators="indicators" :people="people" @closed="editing = false" />
    <FormPanel v-if="measuring" :form="entry" :title="name(measuring)" :general="['revision', 'context_lab_id', 'history', 'period_start']" @submit="save" @closed="measuring = null">
      <BaseInput v-if="manual" v-model="entry.value" :label="objective.unit ? `Valor (${objective.unit})` : 'Valor'" inputmode="decimal" :hint="aim(objective)" :error="entry.errors.value" />
      <dl v-else class="pl-facts"><div class="pl-fact"><dt>Valor</dt><dd class="pl-num">{{ amount(measuring.value, objective.unit) }}{{ measuring.detail ? `, ${measuring.detail}` : '' }}</dd></div></dl>
      <BaseTextarea v-model="entry.note" label="Nota" :rows="4" maxlength="2000" placeholder="O que explica o valor e o que se vai fazer" :error="entry.errors.note" />
    </FormPanel>
    <FormPanel v-if="ending" :form="closure" title="Encerrar objectivo" save="Encerrar" @submit="finish" @closed="ending = false"><BaseTextarea v-model="closure.conclusion" label="Conclusão" :rows="5" maxlength="5000" required placeholder="O que se conseguiu e o que se segue" :error="closure.errors.conclusion" /></FormPanel>
    <ConfirmDialog v-if="archiving" title="Arquivar este objectivo?" description="Deixa de aparecer na lista. Os valores e o histórico ficam guardados." :confirm="action.processing ? 'A arquivar…' : 'Arquivar'" :disabled="action.processing" keep-open-on-confirm @confirmed="archive" @canceled="archiving = false"><p v-if="action.hasErrors" class="ds-field-error" role="alert">{{ Object.values(action.errors).join(' ') }}</p></ConfirmDialog>
  </div>
</template>
