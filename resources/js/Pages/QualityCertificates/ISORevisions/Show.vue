<script setup>
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import RestoreRevisionModal from './Partials/RestoreRevisionModal.vue'
import { fieldLabels, revisionValue } from './revisionPresentation.mjs'
import { formatDate } from '@/Utils/presentation.mjs'
import { Link } from '@inertiajs/vue3'
import { Download, GitCompareArrows, History, Undo2 } from '@lucide/vue'
import { computed, ref } from 'vue'

defineOptions({ layout: Layout })
const props = defineProps({
  certificate: { type: Object, required: true },
  revision: { type: Object, required: true },
  snapshot: { type: Object, required: true },
  relatedLogs: { type: Array, default: () => [] },
  differences: { type: Array, default: () => [] },
  approvers: { type: Array, required: true },
  revisionAccess: { type: Object, required: true },
})

const activeTab = ref('certificate')
const restoring = ref(false)
const historyUrl = route('qualitycertificates.iso-revisions.index', props.certificate.id)
const snapshotTabs = computed(() => {
  const relations = props.snapshot.relations ?? {}
  return [
    { key: 'certificate', label: 'Boletim', data: props.snapshot.certificate ?? props.snapshot },
    { key: 'results', label: 'Resultados', data: relations.results },
    { key: 'sample', label: 'Amostra', data: relations.collection_product ?? relations.collection },
    { key: 'customer', label: 'Cliente', data: relations.customer },
    { key: 'product', label: 'Produto', data: relations.product },
    { key: 'warehouse', label: 'Local', data: relations.warehouse },
  ].filter(tab => tab.key === 'certificate' || (tab.data && Object.keys(tab.data).length))
})
const activeObjectEntries = computed(() => {
  const current = snapshotTabs.value.find(tab => tab.key === activeTab.value)
  return Object.entries(current?.data ?? {}).filter(([key, value]) => value !== null && value !== '' && key in fieldLabels)
})
const restorableVersion = computed(() => ({
  ...props.revision,
  historical: props.snapshot.certificate,
}))
</script>

<template>
  <div class="pl-page space-y-6">
    <PageHeader :trail="[{ title: 'Revisões', url: historyUrl }, { title: 'Versão ' + revision.version }]" :title="'Revisão v' + revision.version" :lede="certificate.code">
      <template #badges>
        <span class="ds-badge">{{ revision.is_current ? 'Actual' : 'Histórica' }}</span>
        <span class="ds-badge">{{ revisionValue('change_type', revision.change_type) }}</span>
      </template>
      <template #actions>
        <a :href="route('qualitycertificates.iso-revisions.snapshot', [certificate.id, revision.id])" class="ds-button ds-button-secondary" :download="'revisao-' + revision.version + '.json'">
          <Download class="size-4" aria-hidden="true" />Descarregar JSON
        </a>
        <Link v-if="certificate.current_revision && !revision.is_current" class="ds-button ds-button-primary"
          :href="route('qualitycertificates.iso-revisions.compare-two', [certificate.id, revision.id, certificate.current_revision.id])">
          <GitCompareArrows class="size-4" aria-hidden="true" />Comparar com a actual
        </Link>
      </template>
    </PageHeader>

    <div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_18rem]">
      <div class="min-w-0 space-y-5">
        <section class="ds-card space-y-3 p-5 sm:p-6">
          <h2 class="pl-d3">Justificação da revisão</h2>
          <p class="whitespace-pre-wrap wrap-anywhere">{{ revision.change_reason || 'Justificação não registada.' }}</p>
          <p class="text-sm wrap-anywhere text-[var(--pl-muted)]">{{ revision.created_by?.name || 'Autor não registado' }} · {{ formatDate(revision.effective_date || revision.created_at, true) }}</p>
        </section>
        <section v-if="differences.length" class="ds-card">
          <h2 class="pl-d3 p-4 sm:px-6">Diferenças face ao boletim actual</h2>
          <DataTable>
            <thead><tr><th scope="col">Campo</th><th scope="col">v{{ revision.version }}</th><th scope="col">Actual</th></tr></thead>
            <tbody>
              <tr v-for="change in differences" :key="change.field">
                <td>{{ change.label }}</td>
                <td class="wrap-anywhere">{{ revisionValue(change.field, change.valueA) }}</td>
                <td class="wrap-anywhere">{{ revisionValue(change.field, change.valueB) }}</td>
              </tr>
            </tbody>
          </DataTable>
        </section>
        <section class="ds-card">
          <header class="space-y-3 p-4 sm:px-6">
            <h2 class="pl-d3">Dados conservados</h2>
            <div class="flex flex-wrap gap-2" role="group" aria-label="Secção da versão">
              <button v-for="tab in snapshotTabs" :key="tab.key" type="button" class="ds-button"
                :aria-pressed="activeTab === tab.key" :class="activeTab === tab.key ? 'ds-button-primary' : 'ds-button-secondary'" @click="activeTab = tab.key">
                {{ tab.label }}
              </button>
            </div>
          </header>
          <DataTable v-if="activeTab === 'results'">
            <thead><tr><th scope="col">Parâmetro</th><th scope="col">Resultado</th><th scope="col">Aprovação</th></tr></thead>
            <tbody>
              <tr v-for="result in snapshot.relations.results" :key="result.id">
                <td>{{ result.parameter_label || result.parameter?.name || result.parameter_id || '—' }}</td>
                <td class="pl-num">{{ result.approved_value ?? result.verified_value ?? result.inserted_value ?? '—' }}</td>
                <td>{{ result.approved_by || 'Por aprovar' }}</td>
              </tr>
            </tbody>
          </DataTable>
          <dl v-else-if="activeObjectEntries.length">
            <div v-for="[key, value] in activeObjectEntries" :key="key" class="grid gap-1 border-t border-[var(--pl-line)] px-4 py-3 text-sm sm:grid-cols-[10rem_1fr] sm:px-6">
              <dt class="text-[var(--pl-muted)]">{{ fieldLabels[key] }}</dt>
              <dd class="whitespace-pre-wrap wrap-anywhere">{{ revisionValue(key, value) }}</dd>
            </div>
          </dl>
          <p v-else class="px-4 pb-4 text-sm">Sem dados guardados nesta versão.</p>
        </section>
      </div>

      <aside class="ds-card space-y-4 p-5">
        <h2 class="font-semibold">Controlo documental</h2>
        <dl class="space-y-3 text-sm">
          <div><dt class="text-[var(--pl-muted)]">Aprovação</dt><dd class="font-medium wrap-anywhere">{{ revision.approved_by?.name || 'Não registada' }}</dd></div>
          <div v-for="key in ['iso_section', 'risk_assessment', 'change_category', 'restored_from_revision']" v-show="revision.compliance_metadata?.[key]" :key="key">
            <dt class="text-[var(--pl-muted)]">{{ fieldLabels[key] }}</dt>
            <dd class="font-medium wrap-anywhere">{{ revisionValue(key, revision.compliance_metadata?.[key]) }}</dd>
          </div>
        </dl>
        <template v-if="!revision.is_current && approvers.length">
          <button v-if="snapshot.certificate?.id === certificate.id" class="ds-button ds-button-secondary w-full" type="button" @click="restoring = true">
            <Undo2 class="size-4" aria-hidden="true" />Repor esta versão
          </button>
          <p v-else class="text-sm text-[var(--pl-muted)]">Só para consulta. Esta versão não conserva os dados necessários para uma reposição.</p>
        </template>
        <div class="space-y-3 border-t border-[var(--pl-line)] pt-4 text-sm">
          <h3 class="font-semibold">Eventos associados</h3>
          <p v-if="!relatedLogs.length" class="text-[var(--pl-muted)]">Não há eventos ligados à revisão.</p>
          <p v-for="log in relatedLogs" :key="log.id" class="wrap-anywhere">{{ log.description }} · {{ formatDate(log.created_at, true) }}</p>
          <Link :href="historyUrl" class="inline-flex min-h-10 items-center gap-2 font-semibold text-[var(--pl-accent-text)]">
            <History class="size-4" aria-hidden="true" />Ver todas as revisões
          </Link>
        </div>
      </aside>
    </div>

    <RestoreRevisionModal v-if="restoring" :certificate="certificate" :revision="restorableVersion" :approvers="approvers" :revision-access="revisionAccess" @close="restoring = false" />
  </div>
</template>
