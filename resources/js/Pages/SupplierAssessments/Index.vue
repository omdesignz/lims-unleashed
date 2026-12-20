<script setup>
import { computed, ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { ChevronDown, ClipboardCheck, Search, SquarePen, Trash2, X } from '@lucide/vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import Sparkline from '@/Components/plano/Sparkline.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { usePermission } from '@/Composables/usePermissions'
import SupplierAssessmentForm from '@/Pages/SupplierAssessments/SupplierAssessmentForm.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import { bySupplier, decisions, performanceNote, risks, scoreFields, supplierScopes } from '@/Support/supplierAssessments.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  assessments: { type: Array, default: () => [] },
  suppliers: { type: Array, default: () => [] },
  departments: { type: Array, default: () => [] },
  performance: { type: Object, default: () => ({}) },
})

const { hasPermission } = usePermission()
const normalize = text => String(text ?? '').normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()

const suppliersInView = computed(() => bySupplier(props.assessments, props.suppliers))
const scope = ref('all')
const search = ref('')
const expanded = ref(null)
const rows = computed(() => suppliersInView.value.filter(supplier => supplierScopes[scope.value](supplier) && normalize(supplier.name).includes(normalize(search.value.trim()))))
const count = key => suppliersInView.value.filter(supplierScopes[key]).length
const cells = computed(() => [
  { key: 'all', label: 'Todos', value: count('all') },
  { key: 'due', label: 'A rever', value: count('due'), tone: suppliersInView.value.some(({ isLate }) => isLate) ? 'bad' : undefined },
  { key: 'risk', label: 'Risco elevado', value: count('risk') },
  { key: 'blocked', label: 'Suspensos ou rejeitados', value: count('blocked') },
  { key: 'unassessed', label: 'Por avaliar', value: count('unassessed') },
])
const lede = computed(() => {
  const late = suppliersInView.value.filter(({ isLate }) => isLate).length
  if (late) return `${counted(late, 'fornecedor tem', 'fornecedores têm')} a revisão fora do prazo.`
  if (count('unassessed')) return `${counted(count('unassessed'), 'fornecedor', 'fornecedores')} ainda sem avaliação.`
  return 'Quem pode fornecer o laboratório, com que risco e quando volta a ser avaliado.'
})

// --- Assessment panel ---------------------------------------------------------
const assessing = ref(null)
const assess = supplier => { assessing.value = { supplier, assessment: null } }
const edit = (supplier, assessment) => { assessing.value = { supplier, assessment } }

// --- Archive ------------------------------------------------------------------
const pendingArchive = ref(null)
const archiving = ref(false)
const archiveError = ref('')

function confirmArchive() {
  if (archiving.value || !pendingArchive.value) return
  archiveError.value = ''
  const failed = () => { archiveError.value = 'Não foi possível arquivar. A avaliação mantém-se; tente novamente.'; return false }
  router.delete(route('supplier-assessments.destroy', pendingArchive.value.id), {
    preserveScroll: true,
    onStart: () => { archiving.value = true },
    onSuccess: () => { pendingArchive.value = null },
    onHttpException: failed,
    onNetworkError: failed,
    onFinish: () => { archiving.value = false },
  })
}

const reviewNote = supplier => {
  if (!supplier.current?.next_review_at) return 'Sem data'
  if (supplier.isLate) return `Há ${counted(Math.abs(supplier.reviewDays), 'dia')}`
  return supplier.isDue ? (supplier.reviewDays === 0 ? 'Hoje' : `Daqui a ${counted(supplier.reviewDays, 'dia')}`) : ''
}
</script>

<template>
  <div class="pl-page space-y-6" data-template="queue">
    <Head title="Avaliação de fornecedores" />
    <PageHeader :crumbs="[{ title: 'Qualidade' }, { title: 'Avaliação de fornecedores' }]" title="Avaliação de fornecedores" :lede="lede">
      <template #actions>
        <Link v-if="hasPermission('view_isuppliers')" :href="route('isuppliers.index')" class="ds-button ds-button-secondary">Lista de fornecedores</Link>
        <button v-if="hasPermission('add_isuppliers')" type="button" class="ds-button ds-button-primary" @click="assess(null)"><ClipboardCheck aria-hidden="true" /> Avaliar fornecedor</button>
      </template>
    </PageHeader>

    <div>
      <StateCells v-model="scope" :items="cells" label="Filtrar fornecedores" class="border-b-0" />
      <form class="pl-filter" role="search" @submit.prevent>
        <label for="supplier-search" class="pl-filter-prompt"><Search aria-hidden="true" /><span class="sr-only">Pesquisar fornecedores</span></label>
        <BaseInput id="supplier-search" v-model="search" type="search" data-bare class="pl-filter-input" maxlength="100" placeholder="nome do fornecedor" />
        <button v-if="search || scope !== 'all'" type="button" class="ds-chip" @click="search = ''; scope = 'all'">Limpar filtros <X class="h-3.5 w-3.5" aria-hidden="true" /></button>
      </form>
    </div>

    <section class="pl-panel" aria-label="Fornecedores">
      <DataTable v-if="rows.length">
        <thead>
          <tr>
            <th scope="col">Fornecedor</th>
            <th scope="col">Decisão</th>
            <th scope="col">Risco</th>
            <th scope="col" class="text-right">Pontuação</th>
            <th scope="col">Evolução</th>
            <th scope="col">Próxima revisão</th>
            <th scope="col"><span class="sr-only">Acções</span></th>
          </tr>
        </thead>
        <tbody v-for="supplier in rows" :key="supplier.id">
          <tr>
            <td class="max-w-sm !whitespace-normal">
              <span class="font-medium">{{ supplier.name }}</span>
              <span class="block text-xs text-[var(--pl-muted)]">{{ performanceNote(performance[supplier.id]) || (supplier.current ? `Avaliado a ${formatDate(supplier.current.assessment_date)}` : 'Sem entregas nem avaliações') }}</span>
            </td>
            <template v-if="supplier.current">
              <td><StatusChip :tone="decisions[supplier.current.status]?.tone">{{ decisions[supplier.current.status]?.label }}</StatusChip></td>
              <td><StatusChip :tone="risks[supplier.current.risk_level]?.tone">{{ risks[supplier.current.risk_level]?.label }}</StatusChip></td>
              <td class="pl-num text-right text-base font-semibold">{{ supplier.current.total_score }}</td>
              <td>
                <Sparkline v-if="supplier.scores.length > 1" class="ml-auto w-28 sm:ml-0" :values="supplier.scores" :label="`Pontuações de ${supplier.name}: ${supplier.scores.join(', ')}`" />
                <span v-else class="text-xs text-[var(--pl-muted)]">Primeira avaliação</span>
              </td>
              <td :class="{ 'font-medium text-[var(--pl-bad)]': supplier.isLate }">
                <span class="pl-num">{{ supplier.current.next_review_at ? formatDate(supplier.current.next_review_at) : 'Por marcar' }}</span>
                <span v-if="supplier.current.next_review_at && reviewNote(supplier)" class="block text-xs">{{ reviewNote(supplier) }}</span>
              </td>
            </template>
            <template v-else>
              <td><StatusChip>Por avaliar</StatusChip></td>
              <td>—</td><td class="text-right">—</td><td>—</td><td>—</td>
            </template>
            <td class="text-right">
              <div class="flex justify-end gap-1">
                <button v-if="hasPermission('add_isuppliers')" type="button" class="ds-button ds-button-secondary" @click="assess(supplier)">{{ supplier.current ? 'Reavaliar' : 'Avaliar' }}</button>
                <button v-if="supplier.current" type="button" class="ds-table-action" :aria-expanded="expanded === supplier.id" :aria-label="`${expanded === supplier.id ? 'Fechar' : 'Ver'} avaliações de ${supplier.name}`" @click="expanded = expanded === supplier.id ? null : supplier.id">
                  <ChevronDown class="h-4 w-4 transition-transform" :class="{ 'rotate-180': expanded === supplier.id }" aria-hidden="true" />
                </button>
              </div>
            </td>
          </tr>
          <tr v-if="expanded === supplier.id">
            <td colspan="7" class="!whitespace-normal">
              <ol class="pl-history bg-[var(--pl-layer)]">
                <li v-for="assessment in supplier.history" :key="assessment.id" :data-tone="decisions[assessment.status]?.tone">
                  <div class="flex flex-wrap items-start justify-between gap-4">
                    <div class="min-w-0 flex-1 space-y-2">
                      <h3>{{ formatDate(assessment.assessment_date) }} · {{ decisions[assessment.status]?.label }}, {{ assessment.total_score }} em 100</h3>
                      <p class="text-xs text-[var(--pl-muted)]">{{ assessment.assessed_by?.name || 'Sistema' }} · {{ assessment.department?.name || 'Todos os departamentos' }}{{ assessment.evidence_reference ? ` · ${assessment.evidence_reference}` : '' }}</p>
                      <dl class="flex flex-wrap gap-x-6 gap-y-1 text-sm">
                        <div v-for="field in scoreFields" :key="field.key" class="flex gap-2"><dt class="text-[var(--pl-muted)]">{{ field.label }}</dt><dd class="pl-num font-medium">{{ assessment[field.key] ?? '—' }}</dd></div>
                      </dl>
                      <dl class="grid max-w-prose gap-1 text-sm leading-6">
                        <div v-for="[label, text] in [['Pontos fortes', assessment.strengths], ['Lacunas', assessment.gaps], ['Acções correctivas', assessment.corrective_actions], ['Seguimento', assessment.follow_up_actions], ['Notas', assessment.notes]].filter(([, value]) => value)" :key="label"><dt class="inline font-medium">{{ label }}: </dt><dd class="inline whitespace-pre-wrap">{{ text }}</dd></div>
                      </dl>
                    </div>
                    <div class="flex gap-1">
                      <button v-if="hasPermission('edit_isuppliers')" type="button" class="ds-table-action" :aria-label="`Corrigir a avaliação de ${formatDate(assessment.assessment_date)}`" title="Corrigir" @click="edit(supplier, assessment)"><SquarePen class="h-4 w-4" aria-hidden="true" /></button>
                      <button v-if="hasPermission('delete_isuppliers')" type="button" class="ds-table-action ds-table-action-danger" :aria-label="`Arquivar a avaliação de ${formatDate(assessment.assessment_date)}`" title="Arquivar" @click="pendingArchive = assessment"><Trash2 class="h-4 w-4" aria-hidden="true" /></button>
                    </div>
                  </div>
                </li>
              </ol>
            </td>
          </tr>
        </tbody>
      </DataTable>
      <div v-else class="grid justify-items-start gap-3 p-6">
        <h2 class="font-semibold">{{ search || scope !== 'all' ? 'Nenhum fornecedor corresponde' : 'Ainda não há fornecedores' }}</h2>
        <button v-if="search || scope !== 'all'" type="button" class="ds-button ds-button-secondary" @click="search = ''; scope = 'all'">Ver todos</button>
        <Link v-else-if="hasPermission('add_isuppliers')" :href="route('isuppliers.create')" class="ds-button ds-button-primary">Criar fornecedor</Link>
      </div>
    </section>

    <SupplierAssessmentForm
      v-if="assessing"
      :supplier="assessing.supplier"
      :assessment="assessing.assessment"
      :suppliers="suppliers"
      :departments="departments"
      :performance="performance"
      @closed="assessing = null"
    />
    <ConfirmDialog
      v-if="pendingArchive"
      title="Arquivar avaliação?"
      :description="`A avaliação de ${formatDate(pendingArchive.assessment_date)} deixa de contar para a qualificação. O registo fica guardado para auditoria.`"
      confirm="Arquivar"
      cancel="Cancelar"
      variant="warning"
      :keep-open-on-confirm="true"
      :disabled="archiving"
      @canceled="pendingArchive = null; archiveError = ''"
      @confirmed="confirmArchive"
    >
      <p v-if="archiveError" role="alert" class="ds-field-error">{{ archiveError }}</p>
    </ConfirmDialog>
  </div>
</template>
