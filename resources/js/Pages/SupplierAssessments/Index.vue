<script setup>
import { computed, ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { ChevronDown, Plus, Search, X } from '@lucide/vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import Sparkline from '@/Components/plano/Sparkline.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { usePermission } from '@/Composables/usePermissions'
import Layout from '@/Shared/Layouts/Layout.vue'
import { bySupplier, isEditable, measures, operationalLabel, performanceSummary, phases, risks, scopeNames, scopes, scoreFields, supplierScopes } from '@/Support/supplierAssessments.mjs'
import { formatDate } from '@/Utils/presentation.mjs'
import SupplierAssessmentForm from './SupplierAssessmentForm.vue'

defineOptions({ layout: Layout })

const props = defineProps({
  assessments: Array, suppliers: Array, departments: Array, performance: Object, people: Array,
  today: String, contextLabId: Number, can: Object,
})

const { hasPermission } = usePermission()
const normalize = text => String(text ?? '').normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()
const directory = computed(() => bySupplier(props.assessments, props.suppliers, props.today, props.performance))
const search = ref('')
const scope = ref('all')
const supply = ref('all')
const expanded = ref(null)
const preparing = ref(null)
const filters = { all: 'Todos', pending: 'Em avaliação', actions: 'Medidas', due: 'A rever', blocked: 'Bloqueados', unassessed: 'Por avaliar' }
const count = key => directory.value.filter(supplierScopes[key]).length
const cells = computed(() => Object.entries(filters).map(([key, label]) => ({
  key, label, value: count(key),
  tone: (key === 'due' && directory.value.some(row => row.isLate)) || (key === 'actions' && directory.value.some(row => row.actionLate)) ? 'bad' : undefined,
})))
const hasFilters = computed(() => Boolean(search.value || scope.value !== 'all' || supply.value !== 'all'))
const rows = computed(() => {
  const term = normalize(search.value.trim())
  return directory.value.filter(row => supplierScopes[scope.value](row)
    && (supply.value === 'all' || (row.current && !row.qualification?.blocked?.[supply.value]))
    && (!term || normalize([row.name, row.current?.scope_notes, row.work?.owner?.name, row.current?.owner?.name, ...row.history.map(record => record.reference)].join(' ')).includes(term)))
})
function clear() {
  search.value = ''
  scope.value = 'all'
  supply.value = 'all'
}
const url = (row, assessment) => route('supplier-assessments.show', { supplier: row.id, assessment: assessment?.id })
const cancelling = ref(null)
const busy = ref(false)
const failure = ref('')
function cancelPreparation() {
  const record = cancelling.value
  if (busy.value || !record) return
  failure.value = ''
  const failed = () => { failure.value = 'Não foi possível cancelar. Reabra a avaliação e confirme o estado.'; return false }
  router.delete(route('supplier-assessments.destroy', record.id), {
    data: { revision: record.revision, context_lab_id: props.contextLabId },
    preserveScroll: true,
    onStart: () => { busy.value = true },
    onSuccess: () => { cancelling.value = null },
    onError: errors => { failure.value = Object.values(errors)[0] },
    onHttpException: failed, onNetworkError: failed,
    onFinish: () => { busy.value = false },
  })
}
</script>

<template>
  <div class="pl-page space-y-6" data-template="queue">
    <Head title="Qualificação de fornecedores" />
    <PageHeader :crumbs="[{ title: 'Qualidade' }, { title: 'Fornecedores' }]" title="Qualificação de fornecedores" lede="Consulte quem pode fornecer ao laboratório, em que condições e o que falta rever.">
      <template #actions>
        <Link :href="route('isuppliers.index')" class="ds-button ds-button-secondary">Directório</Link>
        <Link v-if="can.add" :href="route('isuppliers.create')" class="ds-button ds-button-primary"><Plus aria-hidden="true" /> Registar fornecedor</Link>
      </template>
    </PageHeader>

    <div>
      <StateCells v-model="scope" :items="cells" label="Filtrar fornecedores" class="border-b-0" />
      <form class="pl-filter" role="search" @submit.prevent>
        <label for="supplier-search" class="pl-filter-prompt"><Search aria-hidden="true" /><span class="sr-only">Pesquisar fornecedores</span></label>
        <BaseInput id="supplier-search" v-model="search" type="search" data-bare class="pl-filter-input" maxlength="160" placeholder="Fornecedor, avaliação ou responsável" />
        <BaseSelect v-model="supply" aria-label="Âmbito autorizado">
          <option value="all">Todos os âmbitos</option>
          <option v-for="(label, key) in scopes" :key="key" :value="key">{{ label }}</option>
        </BaseSelect>
        <button v-if="hasFilters" type="button" class="ds-chip" @click="clear">Limpar <X class="size-3.5" aria-hidden="true" /></button>
      </form>
      <div class="mt-3 flex flex-wrap items-center gap-2 text-sm">
        <button v-for="(label, key) in { alert: 'Desempenho a rever', risk: 'Risco elevado', archived: 'Arquivados' }" :key="key"
          type="button" class="ds-chip" :aria-pressed="scope === key" @click="scope = scope === key ? 'all' : key">{{ label }} · {{ count(key) }}</button>
        <span class="pl-muted ml-auto text-xs" role="status">{{ rows.length }} {{ rows.length === 1 ? 'fornecedor' : 'fornecedores' }}</span>
      </div>
    </div>

    <section class="pl-panel" aria-label="Fornecedores">
      <DataTable v-if="rows.length">
        <thead>
          <tr>
            <th scope="col">Fornecedor e âmbito</th>
            <th scope="col">Utilização</th>
            <th scope="col">Desempenho · 12 meses</th>
            <th scope="col">Seguimento</th>
            <th scope="col"><span class="sr-only">Acções</span></th>
          </tr>
        </thead>
        <tbody v-for="row in rows" :key="row.id">
          <tr>
            <td class="max-w-64 !whitespace-normal">
              <Link class="ds-link font-semibold" :href="url(row)">{{ row.name }}</Link>
              <p v-if="row.current" class="pl-muted mt-1 text-xs">{{ row.current.reference }} · {{ scopeNames(row.current.supply_scopes) || 'Âmbito anterior não discriminado' }}</p>
              <p v-else-if="row.work" class="pl-muted mt-1 text-xs">{{ row.work.reference }} · {{ row.work.assessed_by?.name }}</p>
            </td>
            <td class="max-w-52 !whitespace-normal">
              <StatusChip :tone="operationalLabel(row).tone">{{ operationalLabel(row).label }}</StatusChip>
              <p v-if="row.current" class="mt-1 text-xs" :class="row.isRisky ? 'text-[var(--pl-bad)]' : 'pl-muted'">Risco {{ risks[row.current.risk_level]?.label.toLowerCase() }}</p>
              <p v-if="row.qualification?.reason && !row.archived" class="pl-muted mt-1 text-xs">{{ row.qualification.reason }}</p>
            </td>
            <td class="max-w-56 !whitespace-normal">
              <div v-if="row.current" class="flex items-center gap-2">
                <strong class="pl-num">{{ row.current.total_score }}<span class="pl-muted font-normal">/100</span></strong>
                <Sparkline v-if="row.scores.length > 1" class="w-24" :values="row.scores" :label="'Pontuações de ' + row.name + ' · ' + row.scores.join(', ')" />
              </div>
              <p class="pl-muted mt-1 text-xs">{{ performanceSummary(row.metrics) }}</p>
              <p v-if="row.metrics.unresolved || row.metrics.overdue_lines" class="mt-1 text-xs text-[var(--pl-bad)]">
                {{ [row.metrics.unresolved && row.metrics.unresolved + ' NC por verificar', row.metrics.overdue_lines && row.metrics.overdue_lines + (row.metrics.overdue_lines === 1 ? ' linha em atraso' : ' linhas em atraso')].filter(Boolean).join(' · ') }}
              </p>
            </td>
            <td class="max-w-56 !whitespace-normal">
              <Link v-if="row.work" :href="url(row, row.work)" class="ds-link block">{{ row.work.reference }} · {{ phases[row.work.phase] }}</Link>
              <Link v-if="row.action" :href="url(row, row.action)" class="ds-link block text-xs" :class="{ '!text-[var(--pl-bad)]': row.actionLate }">
                {{ measures[row.action.action_state] }} · {{ formatDate(row.action.follow_up_due_at) }}
              </Link>
              <p v-if="row.current?.next_review_at" class="mt-1 text-xs" :class="row.isLate ? 'font-medium text-[var(--pl-bad)]' : 'pl-muted'">
                {{ row.isLate ? 'Revisão vencida' : 'Rever' }} · {{ formatDate(row.current.next_review_at) }}
              </p>
              <span v-else-if="!row.work && !row.action" class="pl-muted text-xs">{{ row.current ? 'Sem data de revisão' : 'Sem decisão' }}</span>
              <span v-if="row.action?.owner || row.work?.owner || row.current?.owner" class="pl-muted mt-1 block text-xs">{{ (row.action?.owner ?? row.work?.owner ?? row.current?.owner).name }}</span>
            </td>
            <td>
              <div class="flex flex-wrap items-center justify-end gap-1">
                <button v-if="can.add && !row.archived && !row.work && !row.action" type="button" class="ds-table-action" @click="preparing = row">{{ row.current ? 'Reavaliar' : 'Avaliar' }}</button>
                <Link v-else :href="url(row, row.work || row.action)" class="ds-table-action">{{ isEditable(row.work, can) ? 'Continuar' : 'Abrir' }}</Link>
                <button v-if="row.history.length" type="button" class="ds-table-action" :aria-expanded="expanded === row.id" :aria-label="'Detalhes de ' + row.name" @click="expanded = expanded === row.id ? null : row.id">
                  <ChevronDown class="size-4" :class="{ 'rotate-180': expanded === row.id }" aria-hidden="true" />
                </button>
              </div>
            </td>
          </tr>
          <tr v-if="expanded === row.id">
            <td colspan="5" class="!whitespace-normal">
              <div class="flex flex-wrap items-center gap-5 py-2">
                <dl v-if="row.current" class="flex flex-wrap gap-6">
                  <div v-for="field in scoreFields" :key="field.key">
                    <dt class="pl-muted text-xs">{{ field.label }}</dt>
                    <dd class="pl-num mt-1 font-semibold">{{ row.current[field.key] || '—' }}/5</dd>
                  </div>
                </dl>
                <div class="min-w-0 flex-1">
                  <p v-if="row.qualification?.conditions" class="max-w-xl text-sm">{{ row.qualification.conditions }}</p>
                  <Link :href="url(row)" class="ds-link">Ficha e histórico</Link>
                </div>
                <Link v-if="row.work?.phase === 'pending' && can.edit && hasPermission('edit_isuppliers')" :href="url(row, row.work)" class="ds-button ds-button-secondary">Rever proposta</Link>
                <button v-if="can.cancel && ['draft', 'returned'].includes(row.work?.phase)" type="button" class="ds-button ds-button-ghost" @click="failure = ''; cancelling = row.work">Cancelar preparação</button>
              </div>
            </td>
          </tr>
        </tbody>
      </DataTable>
      <div v-else class="grid justify-items-start gap-3 p-6">
        <h2 class="font-semibold">{{ hasFilters ? 'Nenhum fornecedor corresponde aos filtros' : 'Ainda não há fornecedores' }}</h2>
        <button v-if="hasFilters" type="button" class="ds-button ds-button-secondary" @click="clear">Ver todos</button>
        <Link v-else-if="can.add" :href="route('isuppliers.create')" class="ds-button ds-button-primary">Registar fornecedor</Link>
      </div>
    </section>

    <SupplierAssessmentForm v-if="preparing" :entry="preparing" :people="people" :departments="departments" :context-lab-id="contextLabId" :actor="can.actor" :today="today" @closed="preparing = null" />
    <ConfirmDialog v-if="cancelling" title="Cancelar preparação?" :description="cancelling.reference + ' ficará no histórico. A decisão anterior mantém-se.'"
      confirm="Cancelar preparação" cancel="Voltar" variant="warning" :keep-open-on-confirm="true" :disabled="busy" @canceled="cancelling = null" @confirmed="cancelPreparation">
      <p v-if="failure" role="alert" class="ds-field-error">{{ failure }}</p>
    </ConfirmDialog>
  </div>
</template>
