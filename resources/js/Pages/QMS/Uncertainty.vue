<script setup>
import { computed, ref } from 'vue'
import { Link, useForm, usePage } from '@inertiajs/vue3'
import { Archive, Plus, Search } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import BudgetForm from './partials/BudgetForm.vue'
import SourceForm from './partials/SourceForm.vue'
import WeightBar from './partials/WeightBar.vue'
import { budgetState, plain, statement } from '@/Support/uncertainty.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  sources: { type: Array, required: true },
  budgets: { type: Array, required: true },
  uncovered: { type: Array, default: () => [] },
  sourceTypes: { type: Object, required: true },
  distributions: { type: Object, required: true },
  expressions: { type: Object, required: true },
  parameters: { type: Array, default: () => [] },
  inventoryItems: { type: Array, default: () => [] },
  departments: { type: Array, default: () => [] },
  canManage: Boolean, today: String,
})
const lab = computed(() => usePage().props.laboratory.active_lab)
const fold = text => String(text ?? '').normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()

const search = ref('')
const state = ref('')
const states = {
  submitted: ['Em revisão', budget => budget.status === 'submitted'],
  returned: ['Devolvidos', budget => budget.status === 'returned'],
  draft: ['Em preparação', budget => budget.status === 'draft'],
  approved: ['Em vigor', budget => budget.released],
  due: ['Por rever', budget => (budget.approved_result && !budget.released) || budget.method_issues.length || budget.control_issues.length || ['due', 'soon'].includes(budget.review_state)],
  over: ['Acima do máximo', budget => !budget.result.missing && budget.result.meets_target === false],
}
const counts = computed(() => Object.fromEntries(Object.entries(states).map(([key, [, test]]) => [key, props.budgets.filter(test).length])))
function priority(budget) {
  if (budget.status === 'submitted') return 0
  if (budget.status === 'returned' || (budget.approved_result && !budget.released)) return 1
  if (budget.review_state === 'soon') return 2
  return budget.status === 'draft' ? 3 : 4
}
const matches = computed(() => {
  const query = fold(search.value.trim())
  return props.budgets.filter(budget => (!state.value || states[state.value][1](budget))
    && (!query || fold([budget.title, budget.reference, budget.method, budget.matrix, budget.released_scope?.title, budget.submitted_by, budget.parameter?.name, budget.parameter?.code, ...budget.shares.map(share => share.title)].join(' ')).includes(query)))
    .sort((a, b) => priority(a) - priority(b))
})
const loose = computed(() => props.sources.filter(source => !source.budget_id && (!search.value.trim() || fold([source.title, source.parameter?.name, source.inventory_item?.name, source.description].join(' ')).includes(fold(search.value.trim())))))

const creating = ref(null)
const editing = ref(null)
const archiving = ref(null)
const archive = useForm({})
function confirmArchive() {
  if (archive.processing) return
  const record = archiving.value
  archive.transform(() => ({ context_lab_id: record.lab_id, revision: record.revision, budget_revision: props.budgets.find(budget => budget.id === record.budget_id)?.revision })).delete(route('uncertainty-sources.destroy', record.id), {
    preserveScroll: true, onSuccess: () => { archiving.value = null; editing.value = null },
  })
}
const context = budget => [budget.parameter && budget.parameter.name !== budget.title ? budget.parameter.name : null, budget.method, budget.matrix, budget.level !== null ? `${plain(budget.level)} ${budget.unit ?? ''}`.trim() : null].filter(Boolean).join(' · ')
</script>

<template>
  <div class="pl-page space-y-6" data-template="queue">
    <PageHeader title="Incerteza de medição" :trail="[{ title: 'Incerteza de medição' }]" lede="Reveja as estimativas por ensaio e acompanhe as versões disponíveis para os resultados.">
      <template #badges><StatusChip v-if="!canManage" tone="neutral">Só de leitura</StatusChip></template>
      <template v-if="canManage" #actions>
        <button type="button" class="ds-button ds-button-secondary" @click="editing = {}">Registar fonte</button>
        <button type="button" class="ds-button ds-button-primary" @click="creating = {}"><Plus aria-hidden="true" class="size-4" /> Novo orçamento</button>
      </template>
    </PageHeader>

    <section v-if="uncovered.length" class="ub-gaps" aria-labelledby="uncovered-title">
      <h2 id="uncovered-title" class="text-sm">{{ counted(uncovered.length, 'parâmetro com carta de controlo e sem orçamento', 'parâmetros com carta de controlo e sem orçamento') }}</h2>
      <p class="flex flex-wrap gap-2"><template v-for="parameter in uncovered" :key="parameter.id"><button v-if="canManage" type="button" class="ub-gap" @click="creating = { parameter_id: parameter.id, title: parameter.name }"><Plus aria-hidden="true" class="size-3.5" /> {{ parameter.name }}</button><span v-else class="text-sm">{{ parameter.name }}</span></template></p>
    </section>

    <template v-if="budgets.length">
      <div class="flex flex-wrap items-center gap-x-5 gap-y-3">
        <label class="pl-filter min-w-[240px] flex-1 border-b border-[var(--pl-line)]"><Search aria-hidden="true" class="size-4" /><span class="sr-only">Procurar</span><BaseInput v-model="search" data-bare type="search" class="pl-filter-input" placeholder="Ensaio, método, matriz ou fonte" /></label>
        <div class="flex flex-wrap gap-1" role="group" aria-label="Filtrar orçamentos">
          <template v-for="([label], key) in states" :key="key"><button v-if="counts[key] || state === key" type="button" class="ub-state" :aria-pressed="state === key" @click="state = state === key ? '' : key"><b class="pl-num">{{ counts[key] }}</b> {{ label }}</button></template>
        </div>
      </div>

      <section aria-label="Orçamentos" class="ub-list">
        <article v-for="budget in matches" :key="budget.id">
          <div class="min-w-0">
            <p class="pl-num text-[length:var(--type-caption)] text-[var(--pl-muted)]">{{ budget.reference }}<template v-if="budget.approval_version"> · v{{ budget.approval_version }} {{ budget.released ? 'em vigor' : 'suspensa' }}</template></p>
            <h2 class="mt-1 text-[length:var(--type-lead)] font-semibold wrap-anywhere"><Link :href="route('uncertainty-budgets.show', budget.id)" class="ub-link">{{ budget.title }}</Link></h2>
            <p class="mt-1 text-sm text-[var(--pl-muted)] wrap-anywhere">{{ context(budget) }}</p>
          </div>
          <WeightBar :shares="budget.shares" :types="sourceTypes" />
          <div class="ub-figure min-w-0">
            <strong class="pl-num">{{ budget.result.missing ? 'Incompleto' : statement(budget.result, budget.unit, budget.expression) ?? 'Por calcular' }}</strong>
            <span v-if="budget.released && budget.status !== 'approved'">Em vigor · {{ statement(budget.approved_result, budget.approved_result.unit, budget.approved_result.expression) }}</span>
            <span v-else-if="budget.target_uncertainty && !budget.result.missing" :class="{ 'text-[var(--pl-bad)]': budget.result.meets_target === false }">{{ budget.result.meets_target === false ? 'Acima do máximo de' : 'Máximo' }} {{ plain(budget.target_uncertainty) }} {{ budget.expression === 'relative' ? '%' : budget.unit }}</span>
            <span v-else-if="budget.result.coverage_factor">k = {{ plain(budget.result.coverage_factor) }}</span>
          </div>
          <div class="ub-status min-w-0">
            <StatusChip :tone="budgetState(budget).tone">{{ budgetState(budget).label }}</StatusChip>
            <span v-if="budget.status === 'submitted'" class="wrap-anywhere">{{ budget.submitted_by }}</span>
            <span v-else-if="budget.method_review || budget.method_issues.length" class="text-[var(--pl-bad)]">Rever método</span>
            <span v-else-if="budget.control_review || budget.control_issues.length" class="text-[var(--pl-bad)]">Rever controlo interno</span>
            <span v-else-if="budget.withdrawn">Utilização suspensa</span>
            <span v-else-if="budget.result.missing">{{ counted(budget.result.missing, 'fonte por quantificar', 'fontes por quantificar') }}</span>
            <span v-else-if="budget.released_until || budget.review_due_at" :class="{ 'font-semibold text-[var(--pl-bad)]': (budget.released_until || budget.review_due_at) < today }">Rever até {{ formatDate(budget.released_until || budget.review_due_at) }}</span>
            <span v-else class="wrap-anywhere">{{ budgetState(budget).next }}</span>
          </div>
        </article>
        <p v-if="!matches.length" class="py-8 text-sm text-[var(--pl-muted)]">Nenhum orçamento corresponde ao filtro. <button type="button" class="ds-link" @click="search = ''; state = ''">Limpar</button></p>
      </section>
    </template>
    <section v-else class="ds-empty-state grid justify-items-start gap-2 p-6">
      <h2 class="pl-d3">Ainda não há orçamentos de incerteza.</h2>
      <p class="max-w-xl text-sm text-[var(--pl-muted)]">Comece por um ensaio em uso. Pode reutilizar estudos aprovados, cartas de controlo, fichas de controlo interno e certificados de equipamento.</p>
      <button v-if="canManage" type="button" class="ds-button ds-button-primary mt-2" @click="creating = {}">Abrir o primeiro orçamento</button>
    </section>

    <section v-if="loose.length" aria-labelledby="loose-title">
      <h2 id="loose-title" class="pl-d3">Fontes sem orçamento <span class="pl-num text-[var(--pl-faint)]">{{ loose.length }}</span></h2>
      <p class="mt-1 text-sm text-[var(--pl-muted)]">Identificadas, mas ainda sem efeito em nenhuma incerteza.</p>
      <ul class="ub-loose">
        <li v-for="source in loose" :key="source.id">
          <div class="min-w-0"><strong class="font-semibold wrap-anywhere">{{ source.title }}</strong><p class="text-sm text-[var(--pl-muted)] wrap-anywhere">{{ [sourceTypes[source.source_type], source.parameter?.name, source.inventory_item?.name, source.is_active ? null : 'Inactiva'].filter(Boolean).join(' · ') }}</p></div>
          <p class="text-sm wrap-anywhere text-[var(--pl-muted)]">{{ source.control_strategy || source.estimation_method || source.description }}</p>
          <button v-if="canManage" type="button" class="ds-table-action" :aria-label="`Quantificar ${source.title}`" @click="editing = source">Quantificar</button>
        </li>
      </ul>
    </section>

    <BudgetForm v-if="creating" :budget="creating" :lab-id="lab.id" :parameters="parameters" :expressions="expressions" @closed="creating = null" />
    <SourceForm v-if="editing" :key="editing.id ?? 'new'" :source="editing" :budgets="budgets" :lab-id="lab.id" :types="sourceTypes" :distributions="distributions" :items="inventoryItems" :parameters="parameters" :departments="departments" @closed="editing = null">
      <template #archive><button v-if="editing.id" type="button" class="ds-button ds-button-ghost" @click="archive.clearErrors(); archiving = editing"><Archive aria-hidden="true" class="size-4" /> Arquivar</button></template>
    </SourceForm>
    <ConfirmDialog v-if="archiving" title="Arquivar fonte?" :description="`«${archiving.title}» sai do registo. O histórico é conservado.`" :confirm="archive.processing ? 'A arquivar…' : 'Arquivar'" :disabled="archive.processing" keep-open-on-confirm @confirmed="confirmArchive" @canceled="archiving = null">
      <p v-if="archive.hasErrors" class="ds-field-error" role="alert">{{ Object.values(archive.errors).join(' ') }}</p>
    </ConfirmDialog>
  </div>
</template>

<style scoped>
.ub-gaps { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 16px; border-block: 1px solid var(--pl-line); padding: 14px 0; }
.ub-gap { display: inline-flex; min-height: 32px; align-items: center; gap: 6px; border: 1px solid var(--pl-line-strong); background: var(--pl-bg); padding: 0 10px; font-size: var(--type-body); }
.ub-gap:hover { border-color: var(--pl-fg); }
.ub-state { display: inline-flex; min-height: 34px; align-items: center; gap: 6px; border: 1px solid transparent; padding: 0 10px; color: var(--pl-muted); font-size: var(--type-caption); }
.ub-state:hover { background: var(--pl-layer); color: var(--pl-fg); }
.ub-state[aria-pressed="true"] { border-color: var(--pl-fg); color: var(--pl-fg); }
.ub-state b { font-size: var(--type-body); }
.ub-list { border-top: 1px solid var(--pl-line); }
.ub-list > article { position: relative; display: grid; grid-template-columns: minmax(0, 1.3fr) minmax(200px, 1fr) 190px 170px; align-items: center; gap: 12px 32px; border-bottom: 1px solid var(--pl-line); padding: 18px 0; }
.ub-list > article:hover { background: var(--pl-layer); box-shadow: -12px 0 var(--pl-layer), 12px 0 var(--pl-layer); }
.ub-link::after { position: absolute; inset: 0; content: ""; }
.ub-figure { display: grid; justify-items: end; gap: 4px; color: var(--pl-muted); font-size: var(--type-caption); text-align: right; }
.ub-figure strong { color: var(--pl-fg); font-size: var(--type-section); font-weight: 500; overflow-wrap: anywhere; }
.ub-status { display: grid; justify-items: start; gap: 6px; color: var(--pl-muted); font-size: var(--type-caption); }
.ub-loose { margin-top: 16px; border-top: 1px solid var(--pl-line); }
.ub-loose > li { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.4fr) auto; align-items: center; gap: 8px 32px; border-bottom: 1px solid var(--pl-line); padding: 12px 0; }
@media (max-width: 1100px) {
  .ub-list > article { grid-template-columns: minmax(0, 1fr) auto; }
  .ub-list > article > :nth-child(2) { order: 3; }
  .ub-list > article > .ub-status { order: 4; justify-items: end; }
}
@media (max-width: 639px) {
  .ub-list > article { grid-template-columns: minmax(0, 1fr); }
  .ub-figure, .ub-list > article > .ub-status { justify-items: start; text-align: left; }
  .ub-loose > li { grid-template-columns: minmax(0, 1fr); justify-items: start; }
}
</style>
