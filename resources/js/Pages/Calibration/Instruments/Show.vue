<script setup>
import { computed, ref } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { PackagePlus, SquarePen } from '@lucide/vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import EquipmentStatusNotice from '../partials/EquipmentStatusNotice.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import PlanoChart from '@/Components/plano/PlanoChart.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import SlideOver from '@/Components/slide-over.vue'
import DataTable from '@/Components/tables/DataTable.vue'
import { usePermission } from '@/Composables/usePermissions'
import Layout from '@/Shared/Layouts/Layout.vue'
import { conformities, dueState, formatMeasure, formatRange, formatTolerance, instrumentValues, jobStages } from '@/Support/calibrationJobs.mjs'
import { daysUntil, formatDate } from '@/Utils/presentation.mjs'
import InstrumentFields from '../partials/InstrumentFields.vue'

defineOptions({ layout: Layout })

const props = defineProps({
  instrument: { type: Object, required: true },
  jobs: { type: Array, default: () => [] },
  trend: { type: Array, default: () => [] },
  disciplines: { type: Object, default: () => ({}) },
  procedures: { type: Array, default: () => [] },
})

const { hasPermission } = usePermission()
const due = computed(() => dueState(props.instrument.next_calibration_at, daysUntil, formatDate))
const facts = computed(() => [
  ['De quem é', props.instrument.customer ?? props.instrument.item ?? 'Laboratório'],
  ['Marca e modelo', props.instrument.make], ['N.º de série', props.instrument.serial_number], ['Código do cliente', props.instrument.customer_tag], ['Onde está', props.instrument.location],
  ['Grandeza', props.disciplines[props.instrument.discipline]], ['Gama', formatRange(props.instrument)],
  ['Resolução', props.instrument.resolution ? `${formatMeasure(props.instrument.resolution)} ${props.instrument.unit}` : null],
  ['Classe', props.instrument.accuracy_class], ['Erro máximo', formatTolerance(props.instrument.tolerance, props.instrument.unit)],
  ['Periodicidade', props.instrument.interval_months ? `${props.instrument.interval_months} meses` : null], ['Procedimento', props.instrument.procedure],
].filter(([, value]) => value))

// --- Drift: the error at one point through the years -----------------------------------
const key = point => `${point.nominal}|${point.direction}`
const points = computed(() => {
  const found = new Map()
  props.trend.forEach(item => item.points.forEach(point => found.set(key(point), point)))
  return [...found.entries()].map(([id, point]) => ({ id, label: `${formatMeasure(point.nominal)} ${props.instrument.unit}${point.direction === 'down' ? ', a descer' : ''}`, nominal: point.nominal })).sort((a, b) => a.nominal - b.nominal)
})
const chosen = ref(points.value.at(-1)?.id ?? null)
const series = computed(() => props.trend.map(item => ({ ...item, point: item.points.find(point => key(point) === chosen.value) })).filter(item => item.point))
const tolerance = computed(() => series.value.at(-1)?.point.tolerance ?? null)
const reference = computed(() => (tolerance.value ? [{ value: tolerance.value, label: 'Tolerância', tone: 'bad' }, { value: -tolerance.value, label: '', tone: 'bad' }] : null))
// How much of the tolerance the instrument uses up between calibrations.
const worstUse = computed(() => {
  const last = props.trend.at(-1)
  const shares = (last?.points ?? []).filter(point => point.tolerance && point.error !== null).map(point => Math.abs(point.error) / point.tolerance)
  return shares.length ? Math.round(Math.max(...shares) * 100) : null
})

const editing = ref(false)
const removing = ref(false)
const form = useForm(instrumentValues(props.instrument))
const submit = () => form.put(route('calibration.instruments.update', props.instrument.id), { preserveScroll: true, onSuccess: () => { editing.value = false } })
const remove = () => router.delete(route('calibration.instruments.destroy', props.instrument.id), { onFinish: () => { removing.value = false } })
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <Head :title="instrument.name" />
    <PageHeader :trail="[{ title: 'Instrumentos', url: route('calibration.instruments.index') }, { title: instrument.code }]" :title="instrument.name" :lede="[instrument.make, instrument.serial_number && `N.º ${instrument.serial_number}`].filter(Boolean).join(' · ')">
      <template #badges>
        <StatusChip v-if="instrument.status === 'retired'">Retirado</StatusChip>
        <StatusChip v-else-if="instrument.own_equipment && !instrument.own_equipment.status.ready" tone="wait">{{ instrument.own_equipment.status.label }}</StatusChip>
        <StatusChip v-else-if="due" :tone="due.tone">{{ due.label }}</StatusChip>
        <StatusChip v-else>Por calibrar</StatusChip>
      </template>
      <template #actions>
        <button v-if="hasPermission('edit_calibrations')" type="button" class="ds-button ds-button-secondary" @click="editing = true"><SquarePen aria-hidden="true" /> Editar</button>
        <Link v-if="hasPermission('add_calibrations') && instrument.status === 'active' && !['retired', 'maintenance', 'calibrating'].includes(instrument.own_equipment?.status.key)" :href="route('calibration.jobs.create', { instrument: instrument.id })" class="ds-button ds-button-primary"><PackagePlus aria-hidden="true" /> Receber para calibrar</Link>
      </template>
    </PageHeader>
    <EquipmentStatusNotice v-if="instrument.own_equipment" :equipment="instrument.own_equipment" />

    <div class="pl-dossier-grid">
      <div class="min-w-0 space-y-6">
        <section class="pl-panel" aria-labelledby="instrument-trend">
          <div class="pl-panel-head flex-wrap">
            <h2 id="instrument-trend" class="font-semibold">Como tem evoluído</h2>
            <div v-if="points.length > 1" class="w-56 max-w-full"><BaseSelect v-model="chosen" aria-label="Ponto da escala"><option v-for="point in points" :key="point.id" :value="point.id">{{ point.label }}</option></BaseSelect></div>
          </div>
          <div v-if="series.length" class="p-4">
            <PlanoChart
              kind="line" :label="`Erro encontrado em cada calibração, ${instrument.unit}`" :categories="series.map(item => formatDate(item.calibrated_at))"
              :series="[{ name: 'Erro à chegada', data: series.map(item => item.point.error) }]" :reference="reference" :unit="instrument.unit" :format="value => formatMeasure(Number(Number(value).toPrecision(3)))" :points="true" :height="260"
            />
          </div>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Com o primeiro certificado começa a ver-se o erro à chegada, calibração após calibração.</p>
          <p v-if="worstUse !== null" class="border-t border-[var(--pl-line)] px-4 py-3 text-sm text-[var(--pl-muted)]">Na última calibração chegou a usar <strong class="text-[var(--pl-fg)]">{{ worstUse }} %</strong> da tolerância. {{ worstUse > 100 ? 'Passou dela antes de voltar: encurte a periodicidade.' : worstUse < 30 && series.length > 2 ? 'Há margem para alargar a periodicidade.' : '' }}</p>
        </section>

        <section class="pl-panel" aria-labelledby="instrument-jobs">
          <div class="pl-panel-head"><h2 id="instrument-jobs" class="font-semibold">Calibrações</h2></div>
          <DataTable v-if="jobs.length">
            <thead><tr><th scope="col">Ordem</th><th scope="col">Calibrado em</th><th scope="col">Etapa</th><th scope="col">Certificado</th><th scope="col">Resultado</th></tr></thead>
            <tbody>
              <tr v-for="job in jobs" :key="job.id">
                <td><Link :href="route('calibration.jobs.show', job.id)" class="pl-num font-medium hover:text-[var(--pl-accent-text)]">{{ job.number }}</Link></td>
                <td class="pl-num">{{ job.calibrated_at ? formatDate(job.calibrated_at) : '—' }}</td>
                <td><StatusChip :tone="jobStages[job.status].tone">{{ jobStages[job.status].label }}</StatusChip></td>
                <td><span v-if="job.certificate?.held" class="pl-num">{{ job.certificate.number }}</span><a v-else-if="job.certificate" :href="route('calibration.certificates.pdf', job.certificate.id)" class="pl-num hover:text-[var(--pl-accent-text)]">{{ job.certificate.number }}</a><template v-else>—</template></td>
                <td><StatusChip v-if="job.certificate?.held" tone="bad">Rastreabilidade suspensa</StatusChip><StatusChip v-else-if="job.conformity" :tone="conformities[job.conformity].tone">{{ conformities[job.conformity].label }}</StatusChip><template v-else>—</template></td>
              </tr>
            </tbody>
          </DataTable>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Ainda não foi calibrado aqui.</p>
        </section>
      </div>

      <aside class="min-w-0 space-y-6">
        <section class="pl-panel" aria-labelledby="instrument-facts">
          <div class="pl-panel-head"><h2 id="instrument-facts" class="font-semibold">Dados</h2></div>
          <dl class="pl-facts"><div v-for="[label, value] in facts" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd>{{ value }}</dd></div></dl>
          <p v-if="instrument.notes" class="whitespace-pre-wrap border-t border-[var(--pl-line)] px-4 py-3 text-sm leading-6">{{ instrument.notes }}</p>
        </section>
        <button v-if="hasPermission('edit_calibrations') && !jobs.length" type="button" class="ds-button ds-button-ghost" @click="removing = true">Apagar instrumento</button>
      </aside>
    </div>

    <SlideOver v-if="editing" title="Editar instrumento" :description="instrument.code" :disabled="form.processing" @closed="editing = false">
      <template #content><form id="instrument-edit" class="px-6 py-5" @submit.prevent="submit"><InstrumentFields :form="form" :disciplines="disciplines" :procedures="procedures" :customer-name="instrument.customer ?? ''" :item-name="instrument.item ?? ''" /></form></template>
      <template #action_buttons>
        <div class="flex justify-end gap-2">
          <button type="button" class="ds-button ds-button-secondary" :disabled="form.processing" @click="editing = false">Voltar</button>
          <button type="submit" form="instrument-edit" class="ds-button ds-button-primary" :disabled="form.processing">Guardar</button>
        </div>
      </template>
    </SlideOver>
    <ConfirmDialog v-if="removing" title="Apagar este instrumento?" description="Só é possível porque ainda não tem calibrações." variant="danger" confirm="Apagar" cancel="Voltar" @canceled="removing = false" @confirmed="remove" />
  </div>
</template>
