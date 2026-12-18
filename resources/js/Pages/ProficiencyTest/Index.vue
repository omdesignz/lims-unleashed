<template>
  <div class="pl-page space-y-6">
    <PageHeader title="Ensaios de proficiência">
      <template #actions>
        <button v-if="permissions.add" type="button" class="ds-button ds-button-primary" @click="openCreate">
          <PlusIcon class="size-4" aria-hidden="true" /> Novo programa
        </button>
      </template>
    </PageHeader>

    <dl class="pl-cells">
      <div v-for="card in summaryCards" :key="card.label" class="pl-cell">
        <dt class="pl-k pl-muted">{{ card.label }}</dt>
        <dd class="pl-cell-value">{{ card.value }}</dd>
      </div>
    </dl>

    <section class="ds-panel overflow-hidden" aria-label="Programas de proficiência e comparações interlaboratoriais">
      <form class="space-y-3 border-b border-[var(--pl-line)] p-4" role="search" @submit.prevent>
        <div class="flex flex-wrap gap-2">
          <div class="relative min-w-0 flex-[1_1_18rem]">
            <MagnifyingGlassIcon class="pointer-events-none absolute top-3 left-3 size-4 text-[var(--pl-muted)]" aria-hidden="true" />
            <BaseInput v-model="filters.search" type="search" class="ds-field pl-10"
              aria-label="Pesquisar por programa, provedor ou ronda" placeholder="Programa, provedor ou ronda" maxlength="255" />
          </div>
          <button type="button" class="ds-button ds-button-secondary" :aria-expanded="expanded" aria-controls="round-filters" @click="expanded = !expanded">
            <ListFilter class="size-4" aria-hidden="true" /> Filtros
            <span v-if="filterCount" class="ds-badge ds-badge-info">{{ filterCount }}</span>
          </button>
          <button type="button" class="ds-button" :class="filters.filter === 'trashed' ? 'ds-button-primary' : 'ds-button-secondary'"
            :aria-pressed="filters.filter === 'trashed'" @click="toggleArchived">
            <ArchiveBoxIcon class="size-4" aria-hidden="true" /> Arquivados
          </button>
          <button v-if="filterCount || filters.search" type="button" class="ds-button ds-button-ghost" @click="clearFilters">Limpar</button>
        </div>
        <div :hidden="!expanded" id="round-filters" class="grid gap-3 sm:grid-cols-2">
          <BaseSelect v-model="filters.scheme_type" label="Tipo de ensaio" :options="schemeFilterOptions" />
          <BaseSelect v-model="filters.status" label="Estado" :options="statusFilterOptions" />
        </div>
      </form>

      <div v-if="records.length" class="overflow-x-auto">
        <DataTable class="w-full">
          <thead>
            <tr>
              <th scope="col">Programa</th><th scope="col">Provedor</th><th scope="col">Prazo</th>
              <th scope="col">Estado</th><th scope="col">Resultado</th><th scope="col" class="text-right">Acções</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in records" :key="item.id" class="ds-table-row">
              <td class="max-w-sm">
                <div class="space-y-1 sm:py-3">
                  <span v-if="item.deleted" class="font-semibold wrap-anywhere">{{ item.name }}</span>
                  <Link v-else :href="route('proficiency_tests.show', item.id)" class="font-semibold wrap-anywhere text-[var(--pl-accent-text)] hover:underline">{{ item.name }}</Link>
                  <p v-if="item.round_reference" class="pl-muted text-sm wrap-anywhere">{{ item.round_reference }}</p>
                  <p class="pl-muted text-xs">{{ roundLabels[item.scheme_type] }} · {{ roundLabels[item.role] }}</p>
                </div>
              </td>
              <td class="wrap-anywhere">{{ item.provider_name || '—' }}</td>
              <td>
                <span class="tabular-nums">{{ formatDate(item.deadline_date || item.date) }}</span>
                <p :class="deadlineTextClass(item.deadline_state)" class="text-xs font-semibold">{{ deadlineLabel(item) }}</p>
              </td>
              <td><span class="ds-badge" :class="statusBadgeClass(item.status)">{{ roundLabels[item.status] || '—' }}</span></td>
              <td>
                {{ roundLabels[item.outcome] || '—' }}
                <span v-if="item.z_score != null && item.z_score !== ''" class="pl-muted text-xs sm:block">z-score {{ item.z_score }}</span>
              </td>
              <td>
                <div class="flex justify-end gap-1">
                  <button v-if="permissions.edit && !item.deleted" type="button" class="ds-table-action" title="Editar"
                    :aria-label="`Editar ${item.name}`" @click="openEdit(item)"><Pencil class="size-4" aria-hidden="true" /></button>
                  <button v-if="permissions.delete && !item.deleted" type="button" class="ds-table-action ds-table-action-danger" title="Arquivar"
                    :aria-label="`Arquivar ${item.name}`" @click="archiveTarget = item"><ArchiveBoxIcon class="size-4" aria-hidden="true" /></button>
                  <button v-if="permissions.restore && item.deleted" type="button" class="ds-table-action" title="Reactivar"
                    :aria-label="`Reactivar ${item.name}`" @click="archiveTarget = item"><ArchiveRestore class="size-4" aria-hidden="true" /></button>
                </div>
              </td>
            </tr>
          </tbody>
        </DataTable>
      </div>
      <div v-else class="ds-empty-state p-6 text-center" role="status">
        <h2 class="text-base font-semibold">{{ filters.search || filterCount ? 'Nenhum programa corresponde à pesquisa' : filters.filter ? 'Sem programas arquivados' : 'Sem programas registados' }}</h2>
        <button v-if="filters.search || filterCount || filters.filter" type="button" class="ds-button ds-button-ghost mt-2" @click="clearFilters">Limpar filtros</button>
      </div>
      <Pagination v-if="record.meta.last_page > 1" v-bind="record.meta" />
    </section>

    <section v-if="record.meta.total" class="grid gap-4 xl:grid-cols-3" aria-label="Indicadores das rondas">
      <article class="pl-panel min-w-0">
        <header class="pl-panel-head"><h2 class="pl-k">Estado das rondas</h2></header>
        <div class="p-4">
          <PlanoChart kind="bar" label="Rondas por estado" :categories="charts?.status?.labels ?? []" :series="[{ name: 'Rondas', data: charts?.status?.series ?? [] }]" :height="220" />
        </div>
      </article>
      <article class="pl-panel min-w-0">
        <header class="pl-panel-head"><h2 class="pl-k">Resultados</h2></header>
        <div class="p-4">
          <PlanoChart kind="donut" label="Rondas por resultado" :categories="charts?.outcome?.labels ?? []" :series="[{ name: 'Rondas', data: charts?.outcome?.series ?? [] }]" :tones="{ Pendente: 'neutral', Satisfatório: 'ok', Questionável: 'warn', Insatisfatório: 'bad' }" />
        </div>
      </article>
      <article class="pl-panel min-w-0">
        <header class="pl-panel-head"><h2 class="pl-k">Papel do laboratório</h2></header>
        <dl class="pl-cells border-0">
          <div v-for="(label, index) in charts?.role?.labels ?? []" :key="label" class="pl-cell">
            <dt class="pl-k pl-muted">{{ label }}</dt>
            <dd class="pl-cell-value">{{ charts?.role?.series?.[index] ?? 0 }}</dd>
          </div>
        </dl>
      </article>
    </section>

    <TransitionRoot as="template" :show="showEditor">
      <Dialog as="div" class="relative z-50" @close="requestClose">
        <div class="ds-modal-backdrop fixed inset-0" aria-hidden="true" />
        <div class="fixed inset-0 overflow-y-auto">
          <div class="flex min-h-full items-center justify-center p-4">
            <DialogPanel class="ds-modal-panel flex max-h-[calc(100dvh-2rem)] w-full max-w-5xl flex-col overflow-hidden">
              <div class="shrink-0 border-b border-[var(--ds-border)] px-5 py-4 sm:px-6">
                <p class="ds-kicker hidden sm:block">Programa de proficiência</p>
                <DialogTitle class="ds-heading mt-1 text-xl">{{ editorTitle }}</DialogTitle>
                <p class="ds-copy mt-1 hidden text-sm sm:block">Registe os prazos, o resultado e as acções correctivas da ronda.</p>
              </div>

              <form class="flex min-h-0 flex-col" @submit.prevent="submit">
                <div class="min-h-0 overflow-y-auto overscroll-contain">
                  <fieldset class="min-w-0 space-y-5 p-4 sm:p-6" :disabled="form.processing">
                    <p v-if="form.hasErrors" ref="errorSummary" tabindex="-1" class="ds-field-error" role="alert">{{ Object.values(form.errors)[0] }}</p>
                    <div class="grid gap-5 md:grid-cols-2">
                      <BaseInput v-model="form.name" label="Nome" :error="form.errors.name" required />
                      <BaseInput v-model="form.provider_name" label="Provedor" :error="form.errors.provider_name" required />
                      <BaseSelect :disabled="form.processing" v-model="form.scheme_type" label="Tipo" :options="schemeFormOptions" :error="form.errors.scheme_type" />
                      <BaseSelect :disabled="form.processing" v-model="form.role" label="Papel do laboratório" :options="roleFormOptions" :error="form.errors.role" />
                      <BaseInput v-model="form.round_reference" label="Referência da ronda" :error="form.errors.round_reference" required />
                      <BaseSelect :disabled="form.processing" v-model="form.status" label="Estado" :options="statusFormOptions" :error="form.errors.status" />
                      <DateTimePicker v-model="form.date" label="Data da ronda" type="date" :error="form.errors.date" required />
                      <DateTimePicker v-model="form.scheduled_at" label="Data prevista" type="date" :error="form.errors.scheduled_at" />
                      <DateTimePicker v-model="form.enrollment_deadline_at" label="Prazo de inscrição" type="date" :error="form.errors.enrollment_deadline_at" />
                      <DateTimePicker v-model="form.submission_deadline_at" label="Prazo de submissão" type="date" :error="form.errors.submission_deadline_at" />
                      <DateTimePicker v-model="form.closed_at" label="Data de fecho" type="date" :min="form.date" :error="form.errors.closed_at" />
                      <BaseInput v-if="form.role === 'organizer'" v-model="form.organizer_name" label="Organizador responsável" :error="form.errors.organizer_name" />
                      <BaseSelect :disabled="form.processing" v-model="form.outcome" label="Resultado global" :options="outcomeFormOptions" :error="form.errors.outcome" />
                      <BaseInput v-model="form.z_score" label="z-score global" type="number" min="-10" max="10" step="any" :error="form.errors.z_score" />
                    </div>

                    <ProficiencyRoster v-if="form.role === 'organizer' || form.conflict" :form="form" />

                    <div class="grid gap-5 md:grid-cols-2">
                      <BaseTextarea v-model="form.scope" label="Âmbito" :rows="3" :error="form.errors.scope" />
                      <BaseTextarea v-model="form.corrective_actions" label="Acções correctivas" :rows="3" :error="form.errors.corrective_actions" />
                    </div>

                    <BaseTextarea v-model="form.notes" label="Notas e evidências" :rows="3" :error="form.errors.notes" />
                  </fieldset>
                </div>
                <div class="flex shrink-0 flex-wrap justify-end gap-2 border-t border-[var(--pl-line)] p-4">
                  <button type="button" class="ds-button ds-button-secondary" @click="requestClose">Cancelar</button>
                  <button type="submit" class="ds-button ds-button-primary" :disabled="form.processing || form.conflict">
                    {{ form.processing ? 'A guardar...' : 'Guardar programa' }}
                  </button>
                </div>
              </form>
              <ConfirmDialog v-if="discard" title="Descartar alterações?" description="Os dados por guardar serão perdidos."
                confirm="Descartar" cancel="Continuar a editar" @canceled="discard = false" @confirmed="closeEditor" />
            </DialogPanel>
          </div>
        </div>
      </Dialog>
    </TransitionRoot>
    <ConfirmDialog v-if="archiveTarget" :title="archiveTarget.deleted ? 'Reactivar o programa?' : 'Arquivar o programa?'"
      :description="archiveTarget.name" :confirm="archiveTarget.deleted ? 'Reactivar' : 'Arquivar'"
      :variant="archiveTarget.deleted ? 'question' : 'danger'"
      @canceled="archiveTarget = null" @confirmed="archiveTarget.deleted ? restore(archiveTarget) : destroy(archiveTarget)" />
  </div>
</template>

<script setup>
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import Pagination from '@/Components/pagination.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import PlanoChart from '@/Components/plano/PlanoChart.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import ProficiencyRoster from '@/Components/ProficiencyRoster.vue'
import { formatDate } from '@/Utils/presentation.mjs'
import { deadlineLabel, outcomes, roundDraft, roundLabels, roundPayload } from '@/Utils/proficiencyRound.mjs'
import Layout from '@/Shared/Layouts/Layout.vue'
import {
  Archive as ArchiveBoxIcon,
  ArchiveRestore,
  ListFilter,
  Pencil,
  Search as MagnifyingGlassIcon,
  Plus as PlusIcon,
} from '@lucide/vue'
import { Dialog, DialogPanel, DialogTitle, TransitionRoot } from '@headlessui/vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { computed, nextTick, ref, watch } from 'vue'

defineOptions({
  layout: Layout,
})

const props = defineProps({
  record: { type: Object, required: true },
  summary: { type: Object, required: true },
  editor: { type: Object, default: null },
  query: { type: Object, default: () => ({}) },
  statusOptions: { type: Array, default: () => [] },
  schemeOptions: { type: Array, default: () => [] },
  roleOptions: { type: Array, default: () => [] },
  charts: { type: Object, default: () => ({}) },
  permissions: { type: Object, default: () => ({}) },
})

const records = computed(() => props.record?.data ?? [])

const filters = useForm({
  search: props.query?.search || '',
  status: props.query?.status || '',
  scheme_type: props.query?.scheme_type || '',
  filter: props.query?.filter || '',
})

const filterCount = computed(() => [filters.scheme_type, filters.status].filter(Boolean).length)
const expanded = ref(filterCount.value > 0)

watch(() => [filters.search, filters.status, filters.scheme_type, filters.filter], (_, __, onCleanup) => {
  const timer = window.setTimeout(() => {
    router.get(route('proficiency_tests.index'), filters.data(), {
      preserveState: true,
      preserveScroll: true,
      replace: true,
    })
  }, 250)
  onCleanup(() => window.clearTimeout(timer))
})

const options = values => values.map(value => ({ value, label: roundLabels[value] || value }))
const schemeFormOptions = computed(() => options(props.schemeOptions))
const roleFormOptions = computed(() => options(props.roleOptions))
const statusFormOptions = computed(() => options(props.statusOptions))
const outcomeFormOptions = options(outcomes)
const schemeFilterOptions = computed(() => [{ value: '', label: 'Todos os tipos' }, ...schemeFormOptions.value])
const statusFilterOptions = computed(() => [{ value: '', label: 'Todos os estados' }, ...statusFormOptions.value])

const summaryCards = computed(() => [
  { label: filters.filter ? 'Arquivados' : 'Programas', value: props.record.meta.total },
  { label: 'Encerrados', value: props.summary.closed },
  { label: 'Requer atenção', value: props.summary.attention },
  { label: 'Interlaboratoriais', value: props.summary.interlaboratory },
])

const errorSummary = ref(null)
const showEditor = ref(false)
const editingRecordId = ref(null)
const archiveTarget = ref(null)
const discard = ref(false)
const form = useForm(programme())
form.transform(roundPayload)
const editorTitle = computed(() => editingRecordId.value ? 'Editar programa' : 'Novo programa')

function programme(item = {}) {
  return {
    ...roundDraft(item),
    name: item.name || '',
    scheme_type: item.scheme_type || 'proficiency',
    role: item.role || 'participant',
    provider_name: item.provider_name || '',
    organizer_name: item.organizer_name || '',
    round_reference: item.round_reference || '',
    status: item.status || 'planned',
    date: item.date || '',
    scheduled_at: item.scheduled_at || '',
    enrollment_deadline_at: item.enrollment_deadline_at || '',
    submission_deadline_at: item.submission_deadline_at || '',
    closed_at: item.closed_at || '',
    scope: item.scope || '',
  }
}

function statusBadgeClass(status) {
  return {
    planned: 'ds-badge-neutral',
    in_progress: 'ds-badge-info',
    completed: 'ds-badge-success',
    reviewed: 'ds-badge-warning',
    closed: 'ds-badge-success',
  }[status] || 'ds-badge-neutral'
}

function deadlineTextClass(state) {
  return {
    overdue: 'text-[var(--pl-bad)]',
    due_soon: 'text-[var(--pl-accent-text)]',
    on_track: 'text-[var(--pl-ok)]',
    closed: 'text-[var(--ds-text-soft)]',
  }[state] || 'text-[var(--ds-text-soft)]'
}

if (props.editor) openEdit(props.editor)

function openCreate() {
  openEdit({})
}

function openEdit(item) {
  editingRecordId.value = item.id ?? null
  form.defaults(programme(item))
  form.resetAndClearErrors()
  showEditor.value = true
}

function requestClose() {
  if (form.processing) return
  if (form.isDirty) discard.value = true
  else closeEditor()
}

function closeEditor() {
  discard.value = false
  showEditor.value = false
  if (props.editor) {
    router.replace({
      url: route('proficiency_tests.index', props.query),
      props: current => ({ ...current, editor: null }),
      preserveScroll: true,
      preserveState: true,
    })
  }
}

function submit() {
  if (form.processing || form.conflict) return
  const options = {
    preserveScroll: true,
    onSuccess: closeEditor,
    onError: () => nextTick(() => errorSummary.value?.focus()),
    onNetworkError: () => form.setError('request', 'Ligação interrompida. Os dados foram preservados.'),
    onHttpException: () => form.setError('request', 'Não foi possível guardar o programa.'),
  }
  if (editingRecordId.value) {
    form.put(route('proficiency_tests.update', { test: editingRecordId.value }), options)
  } else {
    form.post(route('proficiency_tests.store'), options)
  }
}

function destroy(item) {
  archiveTarget.value = null
  router.post(item.links.delete_path, { recordIds: [item.id] }, { preserveScroll: true })
}

function restore(item) {
  archiveTarget.value = null
  router.post(item.links.restore_path, { recordIds: [item.id] }, { preserveScroll: true })
}

function toggleArchived() {
  filters.filter = filters.filter === 'trashed' ? '' : 'trashed'
}

function clearFilters() {
  filters.search = ''
  filters.status = ''
  filters.scheme_type = ''
  filters.filter = ''
}

</script>
