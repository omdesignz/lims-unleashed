<script setup>
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import Pagination from '@/Components/pagination.vue'
import RestoreRevisionModal from './Partials/RestoreRevisionModal.vue'
import { revisionValue } from './revisionPresentation.mjs'
import { formatDate } from '@/Utils/presentation.mjs'
import { Link, router } from '@inertiajs/vue3'
import { ArrowRight, Download, GitCompareArrows, History, Plus, Undo2 } from '@lucide/vue'
import { computed, ref } from 'vue'

defineOptions({ layout: Layout })
const props = defineProps({
  certificate: { type: Object, required: true },
  revisions: { type: Object, required: true },
  evidence: { type: Object, required: true },
  activityLogs: { type: Array, required: true },
  approvers: { type: Array, required: true },
  revisionAccess: { type: Object, required: true },
})

const selectedRevisions = ref([])
const restoring = ref(null)
const activeRevision = computed(() => props.certificate.current_revision)
const revisionMetrics = computed(() => [
  { label: 'Versão em vigor', value: activeRevision.value ? 'v' + activeRevision.value.version : 'Original' },
  { label: 'Revisões', value: props.revisions.total },
  { label: 'Com justificação', value: props.evidence.with_reason },
  { label: 'Eventos registados', value: props.evidence.activity_count },
])

function compare(ids) {
  const [revision_a, revision_b] = [...ids].sort((a, b) => a - b)
  router.visit(route('qualitycertificates.iso-revisions.compare-two', { certificate: props.certificate.id, revision_a, revision_b }))
}
</script>

<template>
  <div class="pl-page space-y-6">
    <PageHeader title="Controlo de revisões" :trail="[{ title: 'Boletim', url: route('qualitycertificates.show', certificate.id) }, { title: 'Revisões' }]">
      <template #lede>
        <Link :href="route('qualitycertificates.show', certificate.id)" class="font-medium wrap-anywhere text-[var(--pl-accent-text)] hover:underline">{{ certificate.code }}</Link>
        <span v-if="certificate.customer?.name"> · {{ certificate.customer.name }}</span>
      </template>
      <template #actions>
        <a :href="route('qualitycertificates.iso-revisions.export', certificate.id)" class="ds-button ds-button-secondary">
          <Download class="size-4" aria-hidden="true" />Histórico PDF
        </a>
        <Link v-if="approvers.length" :href="route('qualitycertificates.iso-revisions.create', certificate.id)" class="ds-button ds-button-primary">
          <Plus class="size-4" aria-hidden="true" />Nova revisão
        </Link>
      </template>
    </PageHeader>

    <p v-if="activeRevision?.change_type === 'WITHDRAWN'" class="ds-card p-4 font-medium text-[var(--pl-bad)]">Boletim retirado. A entrega ao cliente está suspensa até à reemissão.</p>
    <dl class="pl-cells">
      <div v-for="metric in revisionMetrics" :key="metric.label" class="pl-cell">
        <dt class="pl-k pl-muted">{{ metric.label }}</dt>
        <dd class="pl-cell-value">{{ metric.value }}</dd>
      </div>
    </dl>

    <div class="grid items-start gap-5 xl:grid-cols-[minmax(0,1fr)_19rem]">
      <section class="ds-card">
        <header class="flex flex-wrap items-center justify-between gap-3 p-4 sm:px-6">
          <div>
            <h2 class="pl-d3">Histórico do boletim</h2>
            <p v-if="revisions.total > 1" role="status" class="mt-1 text-sm text-[var(--pl-muted)]">
              {{ selectedRevisions.length === 2 ? 'Duas versões seleccionadas' : selectedRevisions.length ? 'Seleccione mais uma versão' : 'Seleccione duas versões para comparar' }}
            </p>
          </div>
          <button v-if="revisions.total > 1" class="ds-button ds-button-secondary" type="button" :disabled="selectedRevisions.length !== 2" @click="compare(selectedRevisions)">
            <GitCompareArrows class="size-4" aria-hidden="true" />Comparar
          </button>
        </header>

        <article v-for="revision in revisions.data" :key="revision.id" class="flex gap-3 border-t border-[var(--pl-line)] p-4 sm:gap-4 sm:p-6"
          :class="{ 'bg-[var(--ds-panel-subtle)]': selectedRevisions.includes(revision.id) }">
          <CheckboxInput v-if="revisions.total > 1" v-model="selectedRevisions" :value="revision.id"
            :aria-label="'Comparar versão ' + revision.version" class="mt-1 shrink-0"
            :disabled="selectedRevisions.length >= 2 && !selectedRevisions.includes(revision.id)" />
          <div class="min-w-0 flex-1 space-y-3">
            <div class="flex flex-wrap items-center gap-2">
              <h3 class="text-base font-semibold">
                <Link :href="route('qualitycertificates.iso-revisions.show', [certificate.id, revision.id])" class="text-[var(--pl-accent-text)] hover:underline">
                  v{{ revision.version }} · {{ revisionValue('change_type', revision.change_type) }}
                </Link>
              </h3>
              <span v-if="revision.is_current" class="ds-badge" :class="revision.change_type === 'WITHDRAWN' ? 'ds-badge-danger' : 'ds-badge-success'">
                {{ revision.change_type === 'WITHDRAWN' ? 'Retirado' : 'Em vigor' }}
              </span>
              <span class="text-xs tabular-nums text-[var(--pl-muted)] sm:ml-auto">{{ formatDate(revision.effective_date || revision.created_at, true) }}</span>
            </div>
            <p class="whitespace-pre-wrap text-sm wrap-anywhere">{{ revision.change_reason || 'Justificação não registada' }}</p>
            <p class="text-sm wrap-anywhere text-[var(--pl-muted)]">
              {{ revision.created_by?.name || 'Autor não registado' }}
              <span v-if="revision.approved_by && revision.approved_by.id !== revision.created_by?.id"> · Aprovada por {{ revision.approved_by.name }}</span>
            </p>
            <div class="flex flex-wrap items-center gap-2">
              <Link :href="route('qualitycertificates.iso-revisions.show', [certificate.id, revision.id])" class="ds-table-action">
                Abrir<span class="sr-only"> versão {{ revision.version }}</span><ArrowRight class="size-4" aria-hidden="true" />
              </Link>
              <template v-if="activeRevision && !revision.is_current">
                <button type="button" class="ds-table-action" @click="compare([activeRevision.id, revision.id])">Comparar com a actual</button>
                <button v-if="approvers.length && Object.keys(revision.historical).length" type="button" class="ds-table-action" @click="restoring = revision">
                  <Undo2 class="size-4" aria-hidden="true" />Repor<span class="sr-only"> versão {{ revision.version }}</span>
                </button>
              </template>
            </div>
          </div>
        </article>
        <p v-if="!revisions.total" class="border-t border-[var(--pl-line)] p-5 text-sm text-[var(--pl-muted)]">Este boletim conserva a versão original. Ainda não há revisões para comparar.</p>
        <Pagination v-else :links="revisions.links" :from="revisions.from" :to="revisions.to" :total="revisions.total" :current_page="revisions.current_page" :last_page="revisions.last_page" />
      </section>

      <aside class="ds-card">
        <header class="flex items-center gap-2 border-b border-[var(--pl-line)] p-4 font-semibold">
          <History class="size-4 text-[var(--pl-accent-text)]" aria-hidden="true" /><h2>Actividade recente</h2>
        </header>
        <ol v-if="activityLogs.length" class="space-y-4 p-4">
          <li v-for="event in activityLogs.slice(0, 5)" :key="event.id" class="border-l-2 border-[var(--pl-line)] pl-3 text-sm wrap-anywhere">
            <p class="font-medium">{{ event.description || 'Evento registado' }}</p>
            <p class="mt-1 text-xs text-[var(--pl-muted)]">{{ event.causer?.name || 'Sistema' }} · {{ formatDate(event.created_at, true) }}</p>
          </li>
        </ol>
        <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Sem eventos registados.</p>
        <Link :href="route('qualitycertificates.iso-revisions.audit-trail', certificate.id)" class="pl-row border-t border-[var(--pl-line)] px-4">
          Trilho de auditoria<ArrowRight class="size-4" aria-hidden="true" />
        </Link>
      </aside>
    </div>
    <RestoreRevisionModal v-if="restoring" :revision="restoring" :certificate="certificate" :approvers="approvers" :revision-access="revisionAccess" @close="restoring = null" />
  </div>
</template>
