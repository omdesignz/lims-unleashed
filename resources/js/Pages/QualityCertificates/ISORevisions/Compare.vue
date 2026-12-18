<script setup>
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import { revisionValue } from './revisionPresentation.mjs'
import { formatDate } from '@/Utils/presentation.mjs'
import { Link } from '@inertiajs/vue3'
import { ChevronDown, Download } from '@lucide/vue'
import { computed } from 'vue'

defineOptions({ layout: Layout })
const props = defineProps({
  certificate: { type: Object, required: true },
  revisionA: { type: Object, required: true },
  revisionB: { type: Object, required: true },
  differences: { type: Array, required: true },
})
const historyUrl = route('qualitycertificates.iso-revisions.index', props.certificate.id)
const differenceGroups = computed(() => props.differences.filter(group => group.items.length))
const flattenedDifferences = computed(() => differenceGroups.value.flatMap(group => group.items))
const changeLabels = { ADDED: 'Adicionado', REMOVED: 'Removido', MODIFIED: 'Alterado' }
</script>

<template>
  <div class="pl-page space-y-6">
    <PageHeader :trail="[{ title: 'Revisões', url: historyUrl }, { title: 'Comparação' }]" title="Comparar revisões" :lede="certificate.code">
      <template #actions>
        <Link :href="historyUrl" class="ds-button ds-button-secondary">Escolher versões</Link>
        <a class="ds-button ds-button-primary" :href="route('iso-revisions.export-comparison', [certificate.id, revisionA.id, revisionB.id])">
          <Download class="size-4" aria-hidden="true" />Comparação PDF
        </a>
      </template>
    </PageHeader>

    <section class="ds-card grid divide-y divide-[var(--pl-line)] sm:grid-cols-2 sm:divide-x sm:divide-y-0" aria-label="Versões seleccionadas">
      <article v-for="revision in [revisionA, revisionB]" :key="revision.id" class="min-w-0 space-y-3 p-4 sm:p-6">
        <header class="flex flex-wrap items-center justify-between gap-2">
          <h2 class="pl-d3"><Link class="text-[var(--pl-accent-text)] hover:underline" :href="route('qualitycertificates.iso-revisions.show', [certificate.id, revision.id])">v{{ revision.version }}</Link></h2>
          <span class="ds-badge">{{ revisionValue('change_type', revision.change_type) }}</span>
        </header>
        <p class="text-sm wrap-anywhere">{{ revision.change_reason || 'Justificação não registada.' }}</p>
        <dl class="space-y-2 text-sm">
          <div v-for="[label, value] in [
            ['Data', formatDate(revision.effective_date || revision.created_at, true)],
            ['Autor', revision.created_by?.name], ['Aprovação', revision.approved_by?.name],
            ['Risco', revisionValue('risk_assessment', revision.compliance_metadata?.risk_assessment)]
          ]" :key="label" class="grid grid-cols-[5rem_1fr] gap-3">
            <dt class="text-[var(--pl-muted)]">{{ label }}</dt><dd class="font-medium wrap-anywhere">{{ value || '—' }}</dd>
          </div>
        </dl>
      </article>
    </section>

    <section class="space-y-3">
      <h2 class="pl-d3">{{ flattenedDifferences.length }} {{ flattenedDifferences.length === 1 ? 'diferença' : 'diferenças' }}</h2>
      <p v-if="!differenceGroups.length" class="ds-card p-5 text-sm">Os campos conservados nas duas versões são iguais.</p>
      <details v-for="group in differenceGroups" :key="group.category" open class="ds-card group">
        <summary class="flex cursor-pointer list-none items-center gap-3 p-4 text-sm font-semibold sm:px-6">
          <ChevronDown class="size-4 group-open:rotate-180" aria-hidden="true" />
          {{ group.label }}<span class="ml-auto tabular-nums text-[var(--pl-muted)]">{{ group.count }}</span>
        </summary>
        <DataTable>
          <thead><tr><th scope="col">Campo</th><th scope="col">v{{ revisionA.version }}</th><th scope="col">v{{ revisionB.version }}</th></tr></thead>
          <tbody>
            <tr v-for="item in group.items" :key="item.field">
              <td class="wrap-anywhere">
                <strong class="block font-semibold">{{ item.label }}</strong>
                <span class="mt-1 block text-xs text-[var(--pl-muted)]">{{ changeLabels[item.change_type] }}</span>
              </td>
              <td class="whitespace-pre-wrap wrap-anywhere">{{ revisionValue(item.field, item.valueA) }}</td>
              <td class="whitespace-pre-wrap font-medium wrap-anywhere">{{ revisionValue(item.field, item.valueB) }}</td>
            </tr>
          </tbody>
        </DataTable>
      </details>
    </section>
  </div>
</template>
