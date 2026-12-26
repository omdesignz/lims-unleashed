<script setup>
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import Pagination from '@/Components/pagination.vue'
import {
  FlaskConical as BeakerIcon,
  Landmark as BuildingLibraryIcon,
  Eye as EyeIcon,
  Search as MagnifyingGlassIcon,
  SquarePen as PencilSquareIcon,
  Plus as PlusIcon,
  RotateCcw,
  Trash2 as TrashIcon,
} from '@lucide/vue'
import { Link, router } from '@inertiajs/vue3'
import debounce from 'lodash-es/debounce.js'
import { ref } from 'vue'

const props = defineProps({
  labs: Object,
  stats: { type: Object, default: () => ({}) },
  filters: { type: Object, default: () => ({}) },
  canManage: Boolean,
})

const search = ref(props.filters.search ?? '')
const status = ref(props.filters.status ?? 'active')
const labPendingDeletion = ref(null)
const restoringLabId = ref(null)

const listParameters = () => ({
  search: search.value || undefined,
  status: status.value === 'deleted' ? 'deleted' : undefined,
})

const searchLabs = debounce(() => {
  router.get(route('vap-labs.labs.index'), listParameters(), {
    preserveState: true,
    preserveScroll: true,
    replace: true,
  })
}, 300)

function resetSearch() {
  search.value = ''
  router.get(route('vap-labs.labs.index'), listParameters(), { preserveState: true, replace: true })
}

function setStatus(value) {
  status.value = value
  router.get(route('vap-labs.labs.index'), listParameters(), { preserveState: true, preserveScroll: true, replace: true })
}

function restoreLab(lab) {
  router.post(route('vap-labs.labs.restore', lab.id), {}, {
    preserveScroll: true,
    onStart: () => { restoringLabId.value = lab.id },
    onSuccess: () => {
      search.value = ''
      status.value = 'active'
    },
    onFinish: () => { restoringLabId.value = null },
  })
}

function deleteLab() {
  if (!labPendingDeletion.value) {
    return
  }

  router.delete(route('vap-labs.labs.destroy', labPendingDeletion.value.id), {
    preserveScroll: true,
    onFinish: () => {
      labPendingDeletion.value = null
    },
  })
}
</script>

<template>
  <div class="pl-page space-y-5">
    <PageHeader :title="$t('gestlab.general.labels.vap_labs.title')" :lede="$t('gestlab.general.labels.vap_labs.manage_labs_description')">
      <template #actions>
        <Link v-if="canManage" :href="route('vap-labs.labs.create')" class="ds-button ds-button-primary shrink-0">
          <PlusIcon class="h-4 w-4" />
          {{ $t('gestlab.general.labels.vap_labs.buttons.add_lab') }}
        </Link>
      </template>
    </PageHeader>

    <dl class="pl-cells">
      <div class="pl-cell">
        <dt class="pl-k pl-muted">{{ $t('gestlab.general.labels.vap_labs.stats.total_labs') }}</dt>
        <dd class="pl-cell-text">{{ stats.total ?? 0 }}</dd>
      </div>
      <div class="pl-cell">
        <dt class="pl-k pl-muted">{{ $t('gestlab.general.labels.vap_labs.stats.active_labs') }}</dt>
        <dd class="pl-cell-text">{{ stats.active ?? 0 }}</dd>
      </div>
      <div class="pl-cell">
        <dt class="pl-k pl-muted">{{ $t('gestlab.general.labels.vap_labs.stats.labs_with_supervisor') }}</dt>
        <dd class="pl-cell-text">{{ stats.with_supervisor ?? 0 }}</dd>
      </div>
    </dl>

    <section class="ds-panel overflow-hidden">
      <header class="flex flex-col gap-3 border-b border-[var(--ds-border)] px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
        <div><p class="ds-kicker">{{ $t('gestlab.general.labels.vap_labs.list_title') }}</p><h2 class="ds-heading mt-1 text-base">{{ labs.total }} {{ $t('gestlab.general.labels.vap_labs.items') }}</h2></div>
        <div class="flex w-full flex-wrap gap-2 sm:w-auto">
          <div v-if="canManage" class="pl-segmented" role="group" :aria-label="$t('gestlab.general.labels.vap_labs.filters.label')">
            <button type="button" :aria-pressed="status === 'active'" @click="setStatus('active')">{{ $t('gestlab.general.labels.vap_labs.filters.active') }}</button>
            <button type="button" :aria-pressed="status === 'deleted'" @click="setStatus('deleted')">{{ $t('gestlab.general.labels.vap_labs.filters.deleted') }}</button>
          </div>
          <div class="relative min-w-0 flex-1 sm:w-72"><MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--ds-text-soft)]" aria-hidden="true" /><BaseInput v-model="search" type="search" class="ds-field min-h-10 py-2 pl-10" :aria-label="$t('gestlab.general.labels.vap_labs.search.placeholder')" :placeholder="$t('gestlab.general.labels.vap_labs.search.placeholder')" @input="searchLabs" /></div>
          <button v-if="search" type="button" class="ds-button ds-button-secondary" @click="resetSearch">{{ $t('gestlab.general.labels.vap_labs.buttons.reset') }}</button>
        </div>
      </header>

      <div v-if="labs.data.length" class="overflow-x-auto">
        <DataTable class="min-w-full">
          <thead class="ds-table-head"><tr><th class="ds-table-heading">{{ $t('gestlab.general.labels.vap_labs.table.name') }}</th><th class="ds-table-heading">{{ $t('gestlab.general.labels.vap_labs.table.code') }}</th><th class="ds-table-heading">{{ $t('gestlab.general.labels.vap_labs.table.location') }}</th><th class="ds-table-heading">{{ $t('gestlab.general.labels.vap_labs.table.supervisor') }}</th><th class="ds-table-heading"><span class="sr-only">{{ $t('gestlab.general.labels.vap_labs.table.actions') }}</span></th></tr></thead>
          <tbody class="ds-table-body">
            <tr v-for="lab in labs.data" :key="lab.id" class="ds-table-row">
              <td class="ds-table-cell"><div class="flex items-center gap-3"><span class="grid h-8 w-8 place-items-center rounded-lg bg-[var(--ds-panel-subtle)] text-[rgb(var(--primary-700-rgb))]"><BeakerIcon class="h-4 w-4" /></span><div><p class="text-sm font-bold text-[var(--ds-text)]">{{ lab.name }}</p><p class="text-xs font-semibold text-[var(--ds-text-muted)]">{{ lab.department?.name || $t('gestlab.general.labels.vap_labs.no_department') }}</p></div></div></td>
              <td class="ds-table-cell"><span class="ds-badge bg-cyan-50 font-mono text-cyan-800 ring-1 ring-inset ring-cyan-600/20 dark:bg-cyan-500/10 dark:text-cyan-200">{{ lab.code }}</span></td>
              <td class="ds-table-cell text-sm font-semibold text-[var(--ds-text-muted)]">{{ lab.room_no || $t('gestlab.general.labels.vap_labs.not_specified') }}</td>
              <td class="ds-table-cell text-sm font-semibold text-[var(--ds-text-muted)]">{{ lab.supervisor?.name || $t('gestlab.general.labels.vap_labs.not_assigned') }}</td>
              <td class="ds-table-cell"><div v-if="lab.deleted_at" class="flex justify-end"><button v-if="canManage" type="button" class="ds-table-action" :disabled="restoringLabId === lab.id" @click="restoreLab(lab)"><RotateCcw class="h-4 w-4" aria-hidden="true" />{{ $t('gestlab.general.labels.vap_labs.buttons.restore_lab') }}</button></div><div v-else class="flex justify-end gap-1"><Link :href="route('vap-labs.labs.show', lab.id)" class="ds-icon-button" :title="$t('gestlab.general.labels.vap_labs.buttons.view')"><EyeIcon class="h-4 w-4" /></Link><Link v-if="canManage" :href="route('vap-labs.labs.edit', lab.id)" class="ds-icon-button" :title="$t('gestlab.general.labels.vap_labs.buttons.edit')"><PencilSquareIcon class="h-4 w-4" /></Link><button v-if="canManage" type="button" class="ds-icon-button hover:!text-red-600" :title="$t('gestlab.general.labels.vap_labs.buttons.delete')" @click="labPendingDeletion = lab"><TrashIcon class="h-4 w-4" /></button></div></td>
            </tr>
          </tbody>
        </DataTable>
      </div>
      <div v-else class="px-5 py-12 text-center"><BuildingLibraryIcon class="mx-auto h-9 w-9 text-[var(--ds-text-soft)]" /><h3 class="ds-heading mt-3 text-sm">{{ $t(`gestlab.general.labels.vap_labs.messages.${filters.status === 'deleted' ? 'deleted_labs' : 'empty_labs'}.title`) }}</h3><p class="ds-copy mt-1 text-sm">{{ $t(`gestlab.general.labels.vap_labs.messages.${filters.status === 'deleted' ? 'deleted_labs' : 'empty_labs'}.description`) }}</p></div>
      <Pagination v-if="labs.data.length" v-bind="labs" />
    </section>

    <ConfirmDialog v-if="labPendingDeletion" :title="$t('gestlab.general.labels.vap_labs.modal.delete_lab.title')" :description="$t('gestlab.general.labels.vap_labs.modal.delete_lab.message')" :confirm="$t('gestlab.general.labels.vap_labs.buttons.delete')" :cancel="$t('gestlab.general.labels.vap_labs.buttons.cancel')" @canceled="labPendingDeletion = null" @confirmed="deleteLab" />
  </div>
</template>
