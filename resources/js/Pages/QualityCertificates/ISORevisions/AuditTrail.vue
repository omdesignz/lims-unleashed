<script setup>
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import Pagination from '@/Components/pagination.vue'
import { auditValues, fieldLabels, revisionValue } from './revisionPresentation.mjs'
import { formatDate } from '@/Utils/presentation.mjs'
import { Link, useForm } from '@inertiajs/vue3'
import { ChevronDown, Download, ListFilter, RefreshCw } from '@lucide/vue'
import { computed } from 'vue'

defineOptions({ layout: Layout })
const props = defineProps({
  certificate: { type: Object, required: true },
  logs: { type: Object, required: true },
  filters: { type: Object, required: true },
  options: { type: Object, required: true },
})
const url = route('qualitycertificates.iso-revisions.audit-trail', props.certificate.id)
const form = useForm({
  date_from: props.filters.date_from ?? '',
  date_to: props.filters.date_to ?? '',
  causer_id: Number(props.filters.causer_id) || '',
  change_type: props.filters.change_type ?? '',
  entity_type: props.filters.entity_type ?? '',
})
const events = { CREATED: 'Criação', UPDATED: 'Alteração', DELETED: 'Arquivo', RESTORED: 'Reposição', REVISED: 'Revisão', APPROVED: 'Aprovação', REJECTED: 'Rejeição' }
const entities = { qualitycertificate: 'Boletim', qualitycertificaterevision: 'Revisão', result: 'Resultado', collectionproduct: 'Amostra' }
const eventLabel = event => events[event?.toUpperCase()] ?? event ?? 'Registo'
const entityLabel = type => entities[type.split('\\').pop().replaceAll('_', '').toLowerCase()] ?? type
const auditMetrics = computed(() => [
  { label: 'Eventos encontrados', value: props.logs.total },
  { label: 'Intervenientes no histórico', value: props.options.users.length },
  { label: 'Filtros aplicados', value: Object.values(props.filters).filter(Boolean).length },
  { label: 'Página', value: props.logs.current_page + ' de ' + props.logs.last_page },
])
function applyFilters() {
  if (form.processing) return
  form.clearErrors()
  if (form.date_from && form.date_to && form.date_to < form.date_from) {
    form.setError('date_to', 'Escolha uma data igual ou posterior ao início.')
    return
  }
  form.transform(data => Object.fromEntries(Object.entries(data).filter(([, value]) => value !== '')))
    .get(url, { replace: true, preserveScroll: true, preserveState: true })
}
</script>

<template>
  <div class="pl-page space-y-6">
    <PageHeader :trail="[{ title: 'Revisões', url: route('qualitycertificates.iso-revisions.index', certificate.id) }, { title: 'Auditoria' }]" title="Trilho de auditoria" :lede="certificate.code">
      <template #actions>
        <Link :href="route('qualitycertificates.iso-revisions.index', certificate.id)" class="ds-button ds-button-secondary">Ver revisões</Link>
        <a class="ds-button ds-button-secondary" :href="route('qualitycertificates.iso-revisions.export', certificate.id)">
          <Download class="size-4" aria-hidden="true" />Revisões PDF
        </a>
      </template>
    </PageHeader>

    <dl class="pl-cells">
      <div v-for="metric in auditMetrics" :key="metric.label" class="pl-cell">
        <dt class="pl-k pl-muted">{{ metric.label }}</dt>
        <dd class="pl-cell-value">{{ metric.value }}</dd>
      </div>
    </dl>

    <section class="ds-card">
      <details class="group">
        <summary class="flex cursor-pointer list-none items-center gap-2 p-4 text-sm font-semibold sm:px-6">
          <ListFilter class="size-4" aria-hidden="true" />Filtrar histórico
          <ChevronDown class="ml-auto size-4 group-open:rotate-180" aria-hidden="true" />
        </summary>
        <form class="grid items-start gap-3 border-t border-[var(--pl-line)] p-4 sm:grid-cols-2 sm:p-6 xl:grid-cols-3" @submit.prevent="applyFilters">
          <BaseInput v-model="form.date_from" type="date" label="Desde" :error="form.errors.date_from" />
          <BaseInput v-model="form.date_to" type="date" label="Até" :min="form.date_from" :error="form.errors.date_to" />
          <BaseSelect v-model="form.causer_id" label="Interveniente">
            <option value="">Todos</option>
            <option v-for="user in options.users" :key="user.id" :value="user.id">{{ user.name }}</option>
          </BaseSelect>
          <BaseSelect v-model="form.change_type" label="Acção">
            <option value="">Todas</option>
            <option v-for="event in options.events" :key="event" :value="event">{{ eventLabel(event) }}</option>
          </BaseSelect>
          <BaseSelect v-model="form.entity_type" label="Registo">
            <option value="">Todos</option>
            <option v-for="type in options.entities" :key="type" :value="type">{{ entityLabel(type) }}</option>
          </BaseSelect>
          <div class="flex flex-wrap items-center justify-end gap-2 self-end">
            <Link :href="url" class="ds-button ds-button-secondary">Limpar</Link>
            <button type="submit" class="ds-button ds-button-primary" :disabled="form.processing">{{ form.processing ? 'A filtrar…' : 'Aplicar filtros' }}</button>
          </div>
        </form>
      </details>

      <header class="flex flex-wrap items-center justify-between gap-3 border-y border-[var(--pl-line)] bg-[var(--ds-panel-subtle)] px-4 py-3 sm:px-6">
        <h2 class="font-semibold" aria-live="polite">Eventos · {{ logs.total }}</h2>
        <div class="flex flex-wrap items-center gap-2">
          <Link v-if="Object.values(filters).some(Boolean)" :href="url" class="ds-table-action">Limpar filtros</Link>
          <button class="ds-table-action" type="button" :disabled="form.processing" @click="applyFilters"><RefreshCw class="size-4" aria-hidden="true" />Actualizar</button>
        </div>
      </header>
      <p v-if="!logs.total" class="p-5 text-sm text-[var(--pl-muted)]">Sem eventos para os critérios seleccionados.</p>
      <details v-for="log in logs.data" :key="log.id" class="group border-b border-[var(--pl-line)]">
        <summary class="flex cursor-pointer list-none items-start gap-3 p-4 sm:px-6">
          <ChevronDown class="mt-1 size-4 shrink-0 group-open:rotate-180" aria-hidden="true" />
          <span class="grid min-w-0 flex-1 gap-2 text-sm sm:grid-cols-[minmax(0,1fr)_auto]">
            <span class="min-w-0 space-y-2">
              <span class="flex flex-wrap items-center gap-2"><strong>{{ entityLabel(log.subject_type) }}</strong><span class="ds-badge">{{ eventLabel(log.event) }}</span></span>
              <span class="block wrap-anywhere text-[var(--pl-muted)]">{{ log.description }}</span>
            </span>
            <span class="min-w-0 text-[var(--pl-muted)] sm:text-right">
              <span class="block wrap-anywhere">{{ log.causer?.name || 'Sistema' }}</span>
              <time class="text-xs tabular-nums" :datetime="log.created_at">{{ formatDate(log.created_at, true) }}</time>
            </span>
          </span>
        </summary>
        <dl class="space-y-2 bg-[var(--ds-panel-subtle)] p-4 text-sm sm:px-6">
          <div class="flex gap-2"><dt>Evento</dt><dd class="font-medium">#{{ log.id }}</dd></div>
          <div v-for="(value, key) in auditValues(log)" :key="key" class="grid gap-1 sm:grid-cols-[12rem_minmax(0,1fr)]">
            <dt class="wrap-anywhere text-[var(--pl-muted)]">{{ fieldLabels[key] || key }}</dt>
            <dd class="whitespace-pre-wrap wrap-anywhere">{{ revisionValue(String(key), value) }}</dd>
          </div>
        </dl>
      </details>
      <Pagination v-if="logs.total" :links="logs.links" :from="logs.from" :to="logs.to" :total="logs.total" :current_page="logs.current_page" :last_page="logs.last_page" />
    </section>
  </div>
</template>
