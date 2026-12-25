<script setup>
import { computed, ref, watch } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { Kanban, List, PackagePlus, Search, Tag } from '@lucide/vue'
import LaneBoard from '@/Components/plano/LaneBoard.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import RecordTicket from '@/Components/plano/RecordTicket.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import DataTable from '@/Components/tables/DataTable.vue'
import Pagination from '@/Components/pagination.vue'
import { usePermission } from '@/Composables/usePermissions'
import Layout from '@/Shared/Layouts/Layout.vue'
import { conformities, jobStages } from '@/Support/calibrationJobs.mjs'
import { formatDate } from '@/Utils/presentation.mjs'
import LabelDialog from '../partials/LabelDialog.vue'

defineOptions({ layout: Layout })

const props = defineProps({
  jobs: { type: Object, required: true },
  board: { type: Array, default: () => [] },
  stats: { type: Object, default: () => ({}) },
  filters: { type: Object, default: () => ({}) },
  setup: { type: Object, default: () => ({}) },
})

const { hasPermission } = usePermission()
const search = ref(props.filters.search)
const view = ref(props.filters.search || props.filters.stage || (props.jobs.meta?.current_page ?? 1) > 1 ? 'list' : 'board')
const cells = computed(() => [
  { key: '', label: 'Todas', value: props.stats.total },
  ...Object.entries(jobStages).filter(([key]) => key !== 'cancelled' || props.stats.cancelled).map(([key, stage]) => ({ key, label: stage.plural ?? stage.label, value: props.stats[key] })),
  { key: 'overdue', label: 'Fora do prazo', value: props.stats.overdue, tone: props.stats.overdue ? 'bad' : undefined },
])
const lanes = computed(() => props.board.map(lane => ({ ...lane, ...jobStages[lane.key] })))
// Without a procedure and a standard nothing can be measured: the page says so before the first instrument comes in.
const missingSetup = computed(() => [
  !props.setup.procedures && { title: 'Aprove um procedimento', text: 'Há modelos prontos para balanças, termómetros, manómetros, pipetas e outros. Ajuste-os ao que o laboratório faz.', href: route('calibration.procedures.index'), action: 'Ver procedimentos' },
  !props.setup.standards && { title: 'Registe os padrões', text: 'Cada padrão com o certificado, os valores e as incertezas.', href: route('calibration.standards.index'), action: 'Ver padrões' },
].filter(Boolean))

function visit(changes) {
  view.value = 'list'
  const query = { search: search.value, stage: props.filters.stage, ...changes }
  router.get(route('calibration.jobs.index'), Object.fromEntries(Object.entries(query).filter(([, value]) => value)), { preserveState: true, preserveScroll: true, replace: true })
}
let timer
watch(search, value => { clearTimeout(timer); timer = setTimeout(() => visit({ search: value }), 300) })

const rows = computed(() => props.jobs.data ?? [])
const picked = ref([])
const printable = computed(() => rows.value.filter(job => job.certificate && !job.certificate.held))
const toggle = id => { picked.value = picked.value.includes(id) ? picked.value.filter(item => item !== id) : [...picked.value, id] }
const labelling = ref(false)
</script>

<template>
  <div class="pl-page space-y-6">
    <Head title="Calibrações" />
    <PageHeader :trail="[{ title: 'Calibrações' }]" title="Calibrações" lede="Instrumentos de clientes e do laboratório, da recepção à entrega com certificado.">
      <template v-if="hasPermission('add_calibrations')" #actions>
        <Link :href="route('calibration.jobs.create')" class="ds-button ds-button-primary"><PackagePlus aria-hidden="true" /> Receber instrumentos</Link>
      </template>
    </PageHeader>

    <section v-if="missingSetup.length" class="pl-panel" aria-labelledby="calibration-setup">
      <div class="pl-panel-head"><h2 id="calibration-setup" class="font-semibold">Antes da primeira calibração</h2></div>
      <ul class="divide-y divide-[var(--pl-line)]">
        <li v-for="item in missingSetup" :key="item.title" class="flex flex-wrap items-center justify-between gap-4 p-4">
          <div class="max-w-prose text-sm"><h3 class="font-semibold">{{ item.title }}</h3><p class="mt-1 text-[var(--pl-muted)]">{{ item.text }}</p></div>
          <Link :href="item.href" class="ds-button ds-button-secondary">{{ item.action }}</Link>
        </li>
      </ul>
    </section>

    <StateCells :model-value="filters.stage" :items="cells" label="Filtrar por etapa" @update:model-value="visit({ stage: $event })" />

    <div class="pl-tabs" role="group" aria-label="Modo de leitura">
      <button type="button" class="pl-tab" :aria-pressed="view === 'board'" @click="view = 'board'"><Kanban aria-hidden="true" /> Quadro</button>
      <button type="button" class="pl-tab" :aria-pressed="view === 'list'" @click="view = 'list'"><List aria-hidden="true" /> Registo</button>
    </div>

    <LaneBoard v-if="view === 'board'" :lanes="lanes" label="Calibrações por etapa" empty="Nenhum instrumento nesta etapa." @more="visit({ stage: $event.key })">
      <template #default="{ record: job, lane }">
        <RecordTicket :href="route('calibration.jobs.show', job.id)" :title="job.instrument" :reference="job.number" :tone="job.is_overdue ? 'bad' : undefined">
          <template #badge><StatusChip v-if="job.certificate?.held" tone="bad">Rastreabilidade suspensa</StatusChip><StatusChip v-else-if="lane.key === 'issued' && job.conformity" :tone="conformities[job.conformity].tone">{{ conformities[job.conformity].label }}</StatusChip><StatusChip v-else-if="job.amending" tone="wait">Correcção</StatusChip></template>
          {{ job.customer || 'Equipamento próprio' }}<template v-if="job.serial_number"> · {{ job.serial_number }}</template>
          <template #meta>
            <span>{{ job.technician || 'Sem técnico' }}</span>
            <span v-if="lane.key === 'issued'" class="pl-num">{{ job.certificate?.number }}</span>
            <span v-else :class="{ 'font-medium text-[var(--pl-bad)]': job.is_overdue }">{{ job.due_at ? `Até ${formatDate(job.due_at)}` : `Desde ${formatDate(job.received_at)}` }}</span>
          </template>
        </RecordTicket>
      </template>
    </LaneBoard>

    <section v-else class="pl-panel" aria-label="Registo de calibrações">
      <header class="pl-panel-head flex-wrap gap-3">
        <div class="relative min-w-[16rem] flex-1">
          <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--pl-faint)]" aria-hidden="true" />
          <BaseInput v-model="search" type="search" class="ds-field pl-10" placeholder="Ordem, certificado, cliente, instrumento ou n.º de série" aria-label="Pesquisar calibrações" />
        </div>
        <button type="button" class="ds-button ds-button-secondary" :disabled="!picked.length" @click="labelling = true"><Tag aria-hidden="true" /> Etiquetas{{ picked.length ? ` (${picked.length})` : '' }}</button>
      </header>
      <DataTable v-if="rows.length">
        <thead><tr><th scope="col">Ordem</th><th scope="col">Instrumento</th><th scope="col">Cliente</th><th scope="col">Etapa</th><th scope="col">Prazo</th><th scope="col">Certificado</th><th scope="col"><span class="sr-only">Escolher para etiquetas</span></th></tr></thead>
        <tbody>
          <tr v-for="job in rows" :key="job.id">
            <td><Link :href="route('calibration.jobs.show', job.id)" class="pl-num font-medium hover:text-[var(--pl-accent-text)]">{{ job.number }}</Link></td>
            <td>{{ job.instrument }}<span class="block text-xs text-[var(--pl-muted)]">{{ [job.customer_tag, job.serial_number].filter(Boolean).join(' · ') || job.instrument_code }}</span></td>
            <td>{{ job.customer || 'Equipamento próprio' }}</td>
            <td><StatusChip :tone="jobStages[job.status].tone">{{ jobStages[job.status].label }}</StatusChip></td>
            <td class="pl-num" :class="{ 'font-medium text-[var(--pl-bad)]': job.is_overdue }">{{ job.due_at ? formatDate(job.due_at) : '—' }}</td>
            <td><template v-if="job.certificate?.held"><span class="pl-num block">{{ job.certificate.number }}</span><StatusChip tone="bad">Rastreabilidade suspensa</StatusChip></template><template v-else-if="job.certificate"><a :href="route('calibration.certificates.pdf', job.certificate.id)" class="pl-num hover:text-[var(--pl-accent-text)]">{{ job.certificate.number }}</a><span v-if="job.conformity" class="mt-1 block"><StatusChip :tone="conformities[job.conformity].tone">{{ conformities[job.conformity].label }}</StatusChip></span></template><template v-else>—</template></td>
            <td><CheckboxInput v-if="job.certificate && !job.certificate.held" :checked="picked.includes(job.id)" :aria-label="`Imprimir etiqueta de ${job.number}`" @change="toggle(job.id)" /></td>
          </tr>
        </tbody>
      </DataTable>
      <p v-else class="px-4 py-12 text-center text-sm text-[var(--pl-muted)]">{{ filters.search || filters.stage ? 'Nenhuma calibração corresponde a esta pesquisa.' : 'Ainda não há calibrações.' }}</p>
      <Pagination v-if="jobs.meta?.last_page > 1" v-bind="jobs.meta" preserve-state />
      <p v-if="printable.length && !picked.length" class="border-t border-[var(--pl-line)] px-4 py-3 text-sm text-[var(--pl-muted)]">Marque as ordens com certificado para imprimir as etiquetas de uma vez.</p>
    </section>

    <LabelDialog v-if="labelling" :jobs="picked" @close="labelling = false" />
  </div>
</template>
