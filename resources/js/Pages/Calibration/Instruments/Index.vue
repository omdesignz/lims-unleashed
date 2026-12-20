<script setup>
import { computed, ref, watch } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { PackagePlus, Plus, Search } from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import Pagination from '@/Components/pagination.vue'
import SlideOver from '@/Components/slide-over.vue'
import DataTable from '@/Components/tables/DataTable.vue'
import { usePermission } from '@/Composables/usePermissions'
import Layout from '@/Shared/Layouts/Layout.vue'
import { dueState, formatRange, instrumentValues } from '@/Support/calibrationJobs.mjs'
import { counted, daysUntil, formatDate } from '@/Utils/presentation.mjs'
import InstrumentFields from '../partials/InstrumentFields.vue'

defineOptions({ layout: Layout })

const props = defineProps({
  instruments: { type: Object, required: true },
  stats: { type: Object, default: () => ({}) },
  filters: { type: Object, default: () => ({}) },
  disciplines: { type: Object, default: () => ({}) },
  procedures: { type: Array, default: () => [] },
})

const { hasPermission } = usePermission()
const cells = computed(() => [
  { key: '', label: 'Em serviço', value: props.stats.total },
  { key: 'overdue', label: 'Vencidos', value: props.stats.overdue, tone: props.stats.overdue ? 'bad' : undefined },
  { key: 'due', label: 'Vencem em 60 dias', value: props.stats.due },
  { key: 'never', label: 'Por calibrar', value: props.stats.never },
  { key: 'customers', label: 'De clientes', value: props.stats.customers },
  { key: 'own', label: 'Do laboratório', value: props.stats.own },
  ...(props.stats.retired ? [{ key: 'retired', label: 'Retirados', value: props.stats.retired }] : []),
])
const search = ref(props.filters.search)
let timer
watch(search, value => { clearTimeout(timer); timer = setTimeout(() => visit({ search: value }), 300) })
function visit(changes) {
  const query = { search: search.value, view: props.filters.view, ...changes }
  router.get(route('calibration.instruments.index'), Object.fromEntries(Object.entries(query).filter(([, value]) => value)), { preserveState: true, preserveScroll: true, replace: true })
}

const creating = ref(false)
const form = useForm(instrumentValues())
const submit = () => form.post(route('calibration.instruments.store'), { preserveScroll: true })
</script>

<template>
  <div class="pl-page space-y-6">
    <Head title="Instrumentos" />
    <PageHeader :trail="[{ title: 'Instrumentos' }]" title="Instrumentos" :lede="stats.overdue ? `${counted(stats.overdue, 'instrumento passou', 'instrumentos passaram')} a data de calibração. Bom motivo para contactar o cliente.` : 'Tudo o que o laboratório calibra, com a data em que volta a ser preciso.'">
      <template v-if="hasPermission('add_calibrations')" #actions><button type="button" class="ds-button ds-button-primary" @click="creating = true"><Plus aria-hidden="true" /> Novo instrumento</button></template>
    </PageHeader>

    <StateCells :model-value="filters.view" :items="cells" label="Filtrar instrumentos" @update:model-value="visit({ view: $event })" />

    <section class="pl-panel" aria-label="Instrumentos">
      <header class="pl-panel-head flex-wrap">
        <div class="relative min-w-0 flex-1">
          <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--pl-faint)]" aria-hidden="true" />
          <BaseInput v-model="search" type="search" class="ds-field pl-10" placeholder="Nome, código, n.º de série, marca ou cliente" aria-label="Pesquisar instrumentos" />
        </div>
      </header>
      <DataTable v-if="instruments.data.length">
        <thead><tr><th scope="col">Instrumento</th><th scope="col">De quem é</th><th scope="col">Gama</th><th scope="col">Última</th><th scope="col">Próxima</th><th scope="col"><span class="sr-only">Acções</span></th></tr></thead>
        <tbody>
          <tr v-for="instrument in instruments.data" :key="instrument.id">
            <td><Link :href="route('calibration.instruments.show', instrument.id)" class="font-medium hover:text-[var(--pl-accent-text)]">{{ instrument.name }}</Link><span class="block text-xs text-[var(--pl-muted)]">{{ [instrument.code, instrument.make, instrument.serial_number, instrument.customer_tag].filter(Boolean).join(' · ') }}</span></td>
            <td>{{ instrument.customer || 'Laboratório' }}</td>
            <td class="pl-num">{{ formatRange(instrument) || '—' }}</td>
            <td class="pl-num">{{ instrument.last_calibrated_at ? formatDate(instrument.last_calibrated_at) : 'Nunca' }}</td>
            <td><StatusChip v-if="instrument.next_calibration_at" :tone="dueState(instrument.next_calibration_at, daysUntil, formatDate).tone">{{ dueState(instrument.next_calibration_at, daysUntil, formatDate).label }}</StatusChip><template v-else>—</template></td>
            <td>
              <StatusChip v-if="instrument.open_jobs" tone="run">No laboratório</StatusChip>
              <Link v-else-if="hasPermission('add_calibrations') && instrument.status === 'active'" :href="route('calibration.jobs.create', { instrument: instrument.id })" class="ds-table-action" :aria-label="`Receber ${instrument.name}`" title="Receber para calibrar"><PackagePlus class="h-4 w-4" aria-hidden="true" /></Link>
            </td>
          </tr>
        </tbody>
      </DataTable>
      <p v-else class="px-4 py-12 text-center text-sm text-[var(--pl-muted)]">{{ filters.search || filters.view ? 'Nenhum instrumento corresponde a esta pesquisa.' : 'Ainda não há instrumentos. Pode registá-los aqui ou ao receber a primeira entrega.' }}</p>
      <Pagination v-if="instruments.last_page > 1" v-bind="instruments" preserve-state />
    </section>

    <SlideOver v-if="creating" title="Novo instrumento" :disabled="form.processing" @closed="creating = false">
      <template #content><form id="instrument-create" class="px-6 py-5" @submit.prevent="submit"><InstrumentFields :form="form" :disciplines="disciplines" :procedures="procedures" /></form></template>
      <template #action_buttons>
        <div class="flex justify-end gap-2">
          <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="creating = false">Voltar</button>
          <button type="submit" form="instrument-create" class="ds-button ds-button-primary" :disabled="form.processing">Registar</button>
        </div>
      </template>
    </SlideOver>
  </div>
</template>
