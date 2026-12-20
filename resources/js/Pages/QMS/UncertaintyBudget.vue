<script setup>
import { computed, ref } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { Archive, Copy, FileDown, Pencil, Plus } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import BudgetForm from './partials/BudgetForm.vue'
import SourceForm from './partials/SourceForm.vue'
import { figure, plain, statement } from '@/Support/uncertainty.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  budget: { type: Object, required: true },
  components: { type: Array, required: true },
  sources: { type: Array, required: true },
  evidence: { type: Object, default: () => ({ sources: [], comparisons: [] }) },
  loose: { type: Array, default: () => [] },
  history: { type: Array, default: () => [] },
  sourceTypes: { type: Object, required: true },
  distributions: { type: Object, required: true },
  expressions: { type: Object, required: true },
  parameters: { type: Array, default: () => [] },
  inventoryItems: { type: Array, default: () => [] },
  departments: { type: Array, default: () => [] },
  canManage: Boolean,
})

const result = computed(() => props.budget.result)
const approved = computed(() => props.budget.status === 'approved')
const basis = computed(() => (result.value.basis === 'relative' ? '%' : props.budget.unit || ''))
const rows = computed(() => props.sources.map(source => ({ ...source, ...(props.components.find(component => component.id === source.id) ?? { share: null, contribution: null, issue: null }), id: source.id }))
  .sort((a, b) => Number(b.is_active) - Number(a.is_active) || (b.share ?? 2) - (a.share ?? 2)))
const heaviest = computed(() => rows.value.find(row => row.share !== null)?.id)
const short = { standard: 'k = 1', normal: 'Normal', rectangular: 'Rectangular', triangular: 'Triangular', ushaped: 'Em U' }
const percent = share => (share === null ? '' : `${(share * 100).toLocaleString('pt-PT', { maximumFractionDigits: share < 0.1 ? 1 : 0 })} %`)
const facts = computed(() => [
  ['Parâmetro', props.budget.parameter ? [props.budget.parameter.code, props.budget.parameter.name].filter(Boolean).join(' · ') : null],
  ['Método', props.budget.method], ['Matriz', props.budget.matrix],
  ['Nível do cálculo', props.budget.level === null ? null : `${plain(props.budget.level)} ${props.budget.unit ?? ''}`],
  ['Aplica-se a', props.budget.range_min === null && props.budget.range_max === null ? null : `${props.budget.range_min === null ? 'até' : `${plain(props.budget.range_min)} a`} ${props.budget.range_max === null ? '…' : plain(props.budget.range_max)} ${props.budget.unit ?? ''}`],
  ['Rever até', props.budget.review_due_at ? formatDate(props.budget.review_due_at) : null],
])
const approvedStatement = computed(() => statement(props.budget.approved_result, props.budget.approved_result?.unit, props.budget.approved_result?.expression))

// What was measured elsewhere, in the unit this budget reports, next to what the budget reaches.
const comparisons = computed(() => {
  const level = Math.abs(props.budget.level ?? 0)
  const relative = props.budget.expression === 'relative'
  const own = relative ? result.value.relative : result.value.absolute
  const found = props.evidence.comparisons.map(item => ({
    ...item, value: relative ? item.relative : item.absolute !== null && item.unit === props.budget.unit ? item.absolute : item.relative !== null && level ? (item.relative / 100) * level : null,
  })).filter(item => item.value !== null)
  const all = [own === null ? null : { key: 'own', label: 'Este orçamento', value: own, own: true }, ...found, props.budget.target_uncertainty ? { key: 'target', label: 'Máximo admitido', value: props.budget.target_uncertainty, target: true } : null].filter(Boolean)
  const top = Math.max(...all.map(item => item.value))
  return all.length > 1 ? all.map(item => ({ ...item, width: `${(item.value / top) * 100}%` })) : []
})
const measured = computed(() => comparisons.value.find(item => !item.own && !item.target))
const low = computed(() => {
  const own = comparisons.value.find(item => item.own)
  return own && measured.value && own.value < measured.value.value * 0.67
})

const used = computed(() => new Set(props.sources.map(source => source.evidence)))
const offers = computed(() => props.evidence.sources.filter(source => !used.value.has(source.evidence)).map(source => {
  const same = source.value !== null && (!source.unit || !props.budget.unit || source.unit === props.budget.unit)
  return { ...source, figure: same ? { value: source.value, is_relative: false } : source.relative === null ? null : { value: source.relative, is_relative: true } }
}).filter(source => source.figure))

const editing = ref(null)
const settings = ref(false)
const shorten = value => Number(value.toPrecision(5))
const adopt = offer => { editing.value = { title: offer.title, source_type: offer.source_type, value: shorten(offer.figure.value), is_relative: offer.figure.is_relative, distribution: offer.distribution, degrees_of_freedom: offer.degrees_of_freedom, evidence: offer.evidence } }
const attach = source => { editing.value = { ...source, budget_id: props.budget.id } }

const approval = useForm({})
const approve = () => approval.transform(() => ({ context_lab_id: props.budget.lab_id, revision: props.budget.revision })).post(route('uncertainty-budgets.approve', props.budget.id), { preserveScroll: true })
const duplicate = () => router.post(route('uncertainty-budgets.duplicate', props.budget.id), { context_lab_id: props.budget.lab_id, revision: props.budget.revision })
const archiving = ref(null)
const archive = useForm({})
function confirmArchive() {
  if (archive.processing) return
  const { record, name } = archiving.value
  archive.transform(() => ({ context_lab_id: props.budget.lab_id, revision: record.revision })).delete(route(name, record.id), {
    preserveScroll: true, onSuccess: () => { archiving.value = null; editing.value = null },
  })
}
const step = computed(() => {
  if (approved.value) return props.budget.review_state === 'due' ? `A revisão está em atraso desde ${formatDate(props.budget.review_due_at)}. Confirme as fontes e aprove de novo.` : null
  if (!props.sources.length) return 'Acrescente as fontes: o equipamento, o padrão, a repetibilidade e o que mais afecta o resultado.'
  if (result.value.missing) return `${counted(result.value.missing, 'fonte ainda não conta', 'fontes ainda não contam')}: ${rows.value.some(row => row.issue === 'needs_level') ? 'indique o nível do orçamento ou o valor na unidade do resultado.' : 'falta o valor.'}`
  if (result.value.reported === null) return 'Indique o nível do cálculo para dar a incerteza em percentagem.'
  if (result.value.meets_target === false) return 'A incerteza passa o máximo admitido. Reduza a fonte que mais pesa, ou escreva nas notas porque se aceita.'
  return 'Todas as fontes têm valor. Aprove para o orçamento passar a responder pelos resultados.'
})
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <PageHeader :title="budget.title" :trail="[{ title: 'Incerteza de medição', url: route('uncertainty-sources.index') }, { title: budget.reference }]" :lede="[budget.method, budget.matrix].filter(Boolean).join(' · ')">
      <template #badges><StatusChip :tone="approved ? 'ok' : 'wait'">{{ approved ? 'Em uso' : 'Em preparação' }}</StatusChip></template>
      <template #actions>
        <a :href="route('uncertainty-budgets.pdf', budget.id)" class="ds-button ds-button-secondary"><FileDown aria-hidden="true" class="size-4" /> PDF</a>
        <template v-if="canManage">
          <button type="button" class="ds-button ds-button-secondary" @click="duplicate"><Copy aria-hidden="true" class="size-4" /> Copiar</button>
          <button type="button" class="ds-button ds-button-secondary" @click="settings = true"><Pencil aria-hidden="true" class="size-4" /> Editar</button>
        </template>
      </template>
    </PageHeader>

    <NextStepBar v-if="step" label="A seguir">
      {{ step }}
      <template v-if="canManage && !approved" #actions>
        <button type="button" class="ds-button" :class="sources.length ? 'ds-button-secondary' : 'ds-button-primary'" @click="editing = {}"><Plus aria-hidden="true" class="size-4" /> Acrescentar fonte</button>
        <button v-if="sources.length" type="button" class="ds-button ds-button-primary" :disabled="approval.processing || result.reported === null || result.missing > 0" @click="approve">{{ approval.processing ? 'A aprovar…' : 'Aprovar' }}</button>
      </template>
      <template v-else-if="canManage" #actions><button type="button" class="ds-button ds-button-primary" :disabled="approval.processing" @click="approve">Aprovar de novo</button></template>
    </NextStepBar>
    <p v-if="approval.hasErrors" role="alert" class="pl-banner pl-banner-bad text-sm">{{ Object.values(approval.errors).join(' ') }}</p>

    <div class="pl-dossier-grid">
      <div class="grid min-w-0 gap-8">
        <section class="pl-panel" aria-labelledby="sources-title">
          <header class="pl-panel-head">
            <h2 id="sources-title" class="pl-k">Fontes</h2>
            <button v-if="canManage" type="button" class="ds-table-action" @click="editing = {}"><Plus aria-hidden="true" /> Acrescentar fonte</button>
          </header>
          <ol v-if="rows.length" class="bs">
            <li v-for="row in rows" :key="row.id" :data-off="!row.is_active || undefined" :data-top="row.id === heaviest || undefined">
              <div class="bs-name">
                <component :is="canManage ? 'button' : 'span'" :type="canManage ? 'button' : undefined" class="text-left font-semibold wrap-anywhere" :class="{ 'hover:underline': canManage }" @click="canManage && (editing = row)">{{ row.title }}</component>
                <p>{{ [sourceTypes[row.source_type], row.inventory_item?.name, row.evidence].filter(Boolean).join(' · ') }}</p>
              </div>
              <p class="bs-figure pl-num">
                <template v-if="row.value !== null">{{ plain(row.value) }} {{ row.is_relative ? '%' : budget.unit }}<small>{{ short[row.distribution] }}{{ row.distribution === 'normal' ? `, k = ${plain(row.coverage_factor ?? 2)}` : '' }}{{ row.sensitivity !== null && Number(row.sensitivity) !== 1 ? `, c = ${plain(row.sensitivity)}` : '' }}{{ row.degrees_of_freedom ? `, ν = ${plain(row.degrees_of_freedom)}` : '' }}</small></template>
                <button v-else-if="canManage" type="button" class="ds-link" @click="editing = row">Dar um valor</button>
                <span v-else class="text-[var(--pl-faint)]">Sem valor</span>
              </p>
              <div class="bs-weight">
                <template v-if="!row.is_active"><span class="text-[var(--pl-muted)]">Não conta</span></template>
                <template v-else-if="row.share !== null"><i :style="{ width: `${Math.max(row.share * 100, 0.5)}%` }" aria-hidden="true" /><span class="pl-num"><b>{{ percent(row.share) }}</b> u = {{ figure(row.contribution) }} {{ basis }}</span></template>
                <span v-else-if="row.issue === 'needs_level'" class="text-[var(--pl-bad)]">Precisa do nível do orçamento</span>
              </div>
            </li>
          </ol>
          <div v-else class="grid justify-items-start gap-2 p-5 text-sm"><p class="font-semibold">Ainda sem fontes.</p><p class="text-[var(--pl-muted)]">{{ offers.length ? 'Pode começar pelo que o laboratório já mediu, aqui ao lado.' : 'Comece pela repetibilidade do método e pelo certificado do equipamento principal.' }}</p></div>
          <dl v-if="result.combined !== null" class="bs-total">
            <div><dt>Incerteza-padrão combinada</dt><dd class="pl-num">{{ figure(result.combined) }} {{ basis }}</dd></div>
            <div><dt>Graus de liberdade efectivos</dt><dd class="pl-num">{{ result.degrees_of_freedom === null ? '∞' : Math.floor(result.degrees_of_freedom) }}</dd></div>
            <div><dt>Factor k</dt><dd class="pl-num">{{ result.coverage_factor.toLocaleString('pt-PT', { minimumFractionDigits: 2 }) }}</dd></div>
            <div data-main><dt>Incerteza expandida</dt><dd class="pl-num">{{ statement(result, budget.unit, budget.expression) ?? 'Falta o nível' }}</dd></div>
          </dl>
        </section>

        <section v-if="comparisons.length" class="pl-panel" aria-labelledby="comparison-title">
          <header class="pl-panel-head"><h2 id="comparison-title" class="pl-k">{{ measured ? 'O orçamento perante o que se mediu' : 'O orçamento perante o máximo admitido' }}</h2></header>
          <ul class="cmp">
            <li v-for="item in comparisons" :key="item.key" :data-own="item.own || undefined" :data-target="item.target || undefined">
              <span class="min-w-0"><strong>{{ item.label }}</strong><small v-if="item.detail">{{ item.detail }}</small></span>
              <span class="cmp-bar" aria-hidden="true"><i :style="{ width: item.width }" /></span>
              <span class="pl-num">{{ item.target ? plain(item.value) : figure(item.value) }} {{ budget.expression === 'relative' ? '%' : budget.unit }}</span>
            </li>
          </ul>
          <p v-if="low" class="border-t border-[var(--pl-line)] px-5 py-4 text-sm"><strong>O orçamento fica bem abaixo do que o controlo mostra.</strong> É provável que falte uma fonte, ou que alguma esteja subestimada.</p>
        </section>
        <section v-if="budget.notes" class="pl-panel" aria-labelledby="notes-title"><header class="pl-panel-head"><h2 id="notes-title" class="pl-k">Notas</h2></header><p class="p-5 text-sm whitespace-pre-line">{{ budget.notes }}</p></section>
      </div>

      <aside class="grid min-w-0 gap-6">
        <section class="pl-panel" aria-labelledby="use-title">
          <header class="pl-panel-head"><h2 id="use-title" class="pl-k">Em uso nos resultados</h2></header>
          <div class="grid gap-1 p-5">
            <template v-if="approvedStatement"><strong class="pl-num text-[length:var(--type-section)] font-medium">{{ approvedStatement }}</strong><p class="text-sm text-[var(--pl-muted)]">Aprovado por {{ budget.approved_by || 'pessoa removida' }} a {{ formatDate(budget.approved_at) }}<template v-if="!approved">. Mantém-se até à próxima aprovação</template>.</p></template>
            <p v-else class="text-sm text-[var(--pl-muted)]">Nada ainda. Depois de aprovado, o valor é proposto a quem regista resultados deste parâmetro.</p>
          </div>
        </section>
        <section v-if="canManage && (offers.length || loose.length)" class="pl-panel" aria-labelledby="known-title">
          <header class="pl-panel-head"><h2 id="known-title" class="pl-k">O laboratório já sabe</h2></header>
          <ul class="known">
            <li v-for="offer in offers" :key="offer.key"><div class="min-w-0"><strong>{{ offer.title }}</strong><p><Link :href="offer.url" class="ds-link">{{ offer.reference }}</Link></p><p class="pl-num">u = {{ figure(offer.figure.value) }} {{ offer.figure.is_relative ? '%' : budget.unit || offer.unit }}</p></div><button type="button" class="ds-icon-button" :aria-label="`Acrescentar ${offer.title}, ${offer.reference}`" @click="adopt(offer)"><Plus aria-hidden="true" class="size-4" /></button></li>
            <li v-for="source in loose" :key="source.id"><div class="min-w-0"><strong>{{ source.title }}</strong><p>{{ sourceTypes[source.source_type] }}, registada sem orçamento</p></div><button type="button" class="ds-icon-button" :aria-label="`Trazer ${source.title} para o orçamento`" @click="attach(source)"><Plus aria-hidden="true" class="size-4" /></button></li>
          </ul>
        </section>
        <dl class="pl-facts"><div v-for="[label, value] in facts" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd>{{ value || 'Não registado' }}</dd></div></dl>
        <section v-if="history.length" class="pl-panel" aria-labelledby="history-title">
          <header class="pl-panel-head"><h2 id="history-title" class="pl-k">Histórico</h2></header>
          <ol class="pl-history"><li v-for="entry in history" :key="entry.id"><h3>{{ entry.description }}</h3><p class="text-xs text-[var(--pl-muted)]">{{ entry.by || 'Sistema' }} · <time class="pl-num" :datetime="entry.at">{{ formatDate(entry.at, true) }}</time></p></li></ol>
        </section>
        <button v-if="canManage" type="button" class="ds-button ds-button-ghost justify-self-start" @click="archive.clearErrors(); archiving = { record: budget, name: 'uncertainty-budgets.destroy' }"><Archive aria-hidden="true" class="size-4" /> Arquivar orçamento</button>
      </aside>
    </div>

    <BudgetForm v-if="settings" :budget="budget" :lab-id="budget.lab_id" :parameters="parameters" :expressions="expressions" @closed="settings = false" />
    <SourceForm v-if="editing" :key="editing.id ?? 'new'" :source="editing" :budget="budget" :siblings="sources" :lab-id="budget.lab_id" :types="sourceTypes" :distributions="distributions" :items="inventoryItems" :departments="departments" @closed="editing = null">
      <template #archive><button v-if="editing.id" type="button" class="ds-button ds-button-ghost" @click="archive.clearErrors(); archiving = { record: editing, name: 'uncertainty-sources.destroy' }"><Archive aria-hidden="true" class="size-4" /> Arquivar</button></template>
    </SourceForm>
    <ConfirmDialog v-if="archiving" :title="archiving.record === budget ? 'Arquivar orçamento?' : 'Arquivar fonte?'" :description="archiving.record === budget ? 'As fontes ficam no registo, sem orçamento. O histórico é conservado.' : `«${archiving.record.title}» deixa de contar. O histórico é conservado.`" :confirm="archive.processing ? 'A arquivar…' : 'Arquivar'" :disabled="archive.processing" keep-open-on-confirm @confirmed="confirmArchive" @canceled="archiving = null">
      <p v-if="archive.hasErrors" class="ds-field-error" role="alert">{{ Object.values(archive.errors).join(' ') }}</p>
    </ConfirmDialog>
  </div>
</template>

<style scoped>
.bs > li { display: grid; grid-template-columns: minmax(0, 1.2fr) minmax(130px, 0.7fr) minmax(160px, 0.9fr); align-items: center; gap: 8px 24px; border-bottom: 1px solid var(--pl-line); padding: 14px 20px; font-size: var(--type-body); }
.bs > li[data-off] { opacity: 0.6; }
.bs-name > p, .bs-figure small { margin-top: 2px; color: var(--pl-muted); font-size: var(--type-caption); }
.bs-figure small { display: block; font-family: var(--pl-sans, inherit); }
.bs-weight { display: grid; gap: 6px; font-size: var(--type-caption); }
.bs-weight > i { height: 10px; background: var(--pl-accent); }
.bs > li:not([data-top]) .bs-weight > i { background: color-mix(in srgb, var(--pl-accent) 55%, var(--pl-layer)); }
.bs-weight span { color: var(--pl-muted); }
.bs-weight b { color: var(--pl-fg); font-weight: 600; }
.bs-total { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)) minmax(0, 1.4fr); }
.bs-total > div { display: grid; align-content: space-between; gap: 6px; padding: 14px 20px; }
.bs-total > div + div { border-left: 1px solid var(--pl-line); }
.bs-total dt { color: var(--pl-muted); font-size: var(--type-caption); }
.bs-total > [data-main] { background: var(--pl-accent); color: var(--pl-accent-ink); }
.bs-total > [data-main] dt { color: inherit; }
.bs-total > [data-main] dd { font-size: var(--type-section); white-space: nowrap; }
.cmp { display: grid; gap: 14px; padding: 18px 20px; }
.cmp > li { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.2fr) 110px; align-items: center; gap: 4px 20px; font-size: var(--type-body); }
.cmp strong { font-weight: 500; }
.cmp small { display: block; color: var(--pl-muted); font-size: var(--type-caption); }
.cmp-bar { height: 10px; background: var(--pl-layer); }
.cmp-bar > i { display: block; height: 100%; background: color-mix(in srgb, var(--pl-fg) 35%, var(--pl-layer)); }
.cmp [data-own] i { background: var(--pl-accent); }
.cmp [data-target] .cmp-bar { background: none; }
.cmp [data-target] i { border-right: 2px solid var(--pl-fg); background: none; }
.cmp > li > .pl-num { text-align: right; }
.known > li { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 20px; font-size: var(--type-body); }
.known > li + li { border-top: 1px solid var(--pl-line); }
.known strong { font-weight: 600; }
.known p { color: var(--pl-muted); font-size: var(--type-caption); }
@media (max-width: 767px) {
  .bs > li { grid-template-columns: minmax(0, 1fr); }
  .bs-total { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .bs-total > div { border-top: 1px solid var(--pl-line); }
  .bs-total > div:nth-child(odd) { border-left: 0; }
  .cmp > li { grid-template-columns: minmax(0, 1fr) auto; }
  .cmp-bar { grid-column: 1 / -1; grid-row: 2; }
}
</style>
