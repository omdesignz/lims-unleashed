<script setup>
import { computed, ref } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { Plus, SquarePen, Trash2 } from '@lucide/vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import SlideOver from '@/Components/slide-over.vue'
import DataTable from '@/Components/tables/DataTable.vue'
import { usePermission } from '@/Composables/usePermissions'
import Layout from '@/Shared/Layouts/Layout.vue'
import { toNumber } from '@/Support/calibration.mjs'
import { formatMeasure, jobStages } from '@/Support/calibrationJobs.mjs'
import { counted, formatDate, laboratoryDate, shiftCalendarDay } from '@/Utils/presentation.mjs'
import StandardFields from '../partials/StandardFields.vue'

defineOptions({ layout: Layout })

const props = defineProps({
  standard: { type: Object, required: true },
  certificates: { type: Array, default: () => [] },
  jobs: { type: Array, default: () => [] },
  disciplines: { type: Object, default: () => ({}) },
  kinds: { type: Object, default: () => ({}) },
})

const { hasPermission } = usePermission()
const canManage = computed(() => hasPermission('manage_calibration_resources'))
const shown = ref(props.certificates[0]?.id ?? null)
const certificate = computed(() => props.certificates.find(item => item.id === shown.value) ?? props.certificates[0] ?? null)
const certified = computed(() => props.jobs.filter(job => job.certificate).length)
const isSet = computed(() => props.standard.kind === 'set')
const text = value => (value === null || value === undefined ? '' : String(value).replace('.', ','))

const editing = ref(false)
const form = useForm({ ...Object.fromEntries(['code', 'name', 'discipline', 'kind', 'unit', 'manufacturer', 'model', 'serial_number', 'status', 'status_reason', 'notes'].map(key => [key, props.standard[key] ?? ''])), inventory_item_id: props.standard.inventory_item_id })
const submit = () => form.put(route('calibration.standards.update', props.standard.id), { preserveScroll: true, onSuccess: () => { editing.value = false } })

// --- Certificates -----------------------------------------------------------------
const today = laboratoryDate(new Date())
const writing = ref(null)
const paper = useForm({ number: '', issuer: '', accreditation: '', calibrated_at: null, due_at: null, coverage_factor: '2', drift: '', values: [], notes: '' })
function write(existing = null) {
  const source = existing ?? props.certificates[0]
  Object.assign(paper, {
    number: existing?.number ?? '', issuer: source?.issuer ?? '', accreditation: source?.accreditation ?? '', calibrated_at: existing?.calibrated_at ?? null, due_at: existing?.due_at ?? null,
    coverage_factor: text(source?.coverage_factor ?? 2), drift: text(existing?.drift), notes: existing?.notes ?? '',
    // A new certificate usually has the same points: only the values change.
    values: source ? source.values.map(row => ({ nominal: text(row.nominal), mark: row.mark ?? '', value: existing ? text(row.value) : '', uncertainty: text(row.uncertainty) })) : [{ nominal: '', mark: '', value: '', uncertainty: '' }],
  })
  paper.clearErrors()
  writing.value = existing ?? 'new'
}
const addRow = () => paper.values.push({ nominal: '', mark: '', value: '', uncertainty: paper.values.at(-1)?.uncertainty ?? '' })
function pasteRows(event, index) {
  const lines = (event.clipboardData?.getData('text') ?? '').split(/\r?\n/).map(line => line.split('\t').map(cell => cell.trim())).filter(cells => cells.length >= 3 && toNumber(cells[0]) !== null)
  if (!lines.length) return
  event.preventDefault()
  const rows = lines.map(([nominal, value, uncertainty]) => ({ nominal, mark: '', value, uncertainty }))
  paper.values.splice(index, rows.length, ...rows)
}
function suggestDue() {
  if (paper.calibrated_at && !paper.due_at) paper.due_at = shiftCalendarDay(paper.calibrated_at, 0, 12)
}
function savePaper() {
  const options = { preserveScroll: true, onSuccess: () => { writing.value = null; shown.value = props.certificates[0]?.id } }
  if (writing.value === 'new') paper.post(route('calibration.standards.certificates.store', props.standard.id), options)
  else paper.put(route('calibration.standards.certificates.update', [props.standard.id, writing.value.id]), options)
}
const removing = ref(null)
const remove = () => router.delete(route('calibration.standards.certificates.destroy', [props.standard.id, removing.value.id]), { preserveScroll: true, onFinish: () => { removing.value = null } })
const change = row => formatMeasure(Number(row.drift.toPrecision(3)))
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <Head :title="standard.name" />
    <PageHeader :trail="[{ title: 'Padrões', url: route('calibration.standards.index') }, { title: standard.code }]" :title="standard.name" :lede="[standard.manufacturer, standard.model, standard.serial_number && `N.º ${standard.serial_number}`].filter(Boolean).join(' · ')">
      <template #badges><StatusChip :tone="standard.problem ? 'bad' : 'ok'">{{ standard.problem ?? 'Pronto a usar' }}</StatusChip></template>
      <template v-if="canManage" #actions>
        <button type="button" class="ds-button ds-button-secondary" @click="editing = true"><SquarePen aria-hidden="true" /> Editar</button>
        <button type="button" class="ds-button ds-button-primary" @click="write()"><Plus aria-hidden="true" /> Juntar certificado</button>
      </template>
    </PageHeader>

    <p v-if="standard.status === 'suspended' && jobs.length" role="status" class="pl-banner pl-banner-bad text-sm"><span><strong>{{ counted(jobs.length, 'calibração dependeu', 'calibrações dependeram') }} deste padrão,</strong> {{ certified }} com certificado válido. Avalie cada uma e corrija os certificados afectados.</span></p>

    <div class="pl-dossier-grid">
      <div class="min-w-0 space-y-6">
        <section class="pl-panel" aria-labelledby="standard-values">
          <div class="pl-panel-head flex-wrap"><h2 id="standard-values" class="font-semibold">Valores certificados</h2><p v-if="certificate" class="text-sm text-[var(--pl-muted)]">{{ certificate.number }}, k = {{ formatMeasure(certificate.coverage_factor) }}</p></div>
          <DataTable v-if="certificate" :stack="false">
            <thead><tr><th scope="col" class="text-right">Nominal, {{ standard.unit }}</th><th scope="col" class="text-right">Valor certificado</th><th scope="col" class="text-right">Correcção</th><th scope="col" class="text-right">Incerteza U</th><th scope="col" class="text-right">Deriva</th></tr></thead>
            <tbody>
              <tr v-for="(row, index) in certificate.values" :key="index">
                <td class="pl-num text-right">{{ formatMeasure(row.nominal) }}{{ row.mark }}</td><td class="pl-num text-right">{{ formatMeasure(row.value) }}</td>
                <td class="pl-num text-right">{{ row.value - row.nominal > 0 ? '+' : '' }}{{ formatMeasure(Number((row.value - row.nominal).toPrecision(6))) }}</td><td class="pl-num text-right">{{ formatMeasure(row.uncertainty) }}</td><td class="pl-num text-right">{{ change(row) }}</td>
              </tr>
            </tbody>
          </DataTable>
          <div v-else class="grid justify-items-start gap-3 p-4 text-sm"><p>Sem certificado, este padrão não pode ser usado.</p><button v-if="canManage" type="button" class="ds-button ds-button-primary" @click="write()">Juntar o certificado</button></div>
          <p v-if="certificate" class="border-t border-[var(--pl-line)] px-4 py-3 text-sm text-[var(--pl-muted)]">{{ certificate.drift !== null ? 'Deriva indicada pelo laboratório.' : certificates.length > 1 ? 'A deriva é a diferença para o certificado anterior.' : 'A deriva calcula-se com o próximo certificado. Até lá, pode indicá-la à mão.' }}</p>
        </section>

        <section class="pl-panel" aria-labelledby="standard-jobs">
          <div class="pl-panel-head"><h2 id="standard-jobs" class="font-semibold">Onde foi usado</h2><span class="pl-num text-sm text-[var(--pl-muted)]">{{ jobs.length }}</span></div>
          <DataTable v-if="jobs.length">
            <thead><tr><th scope="col">Ordem</th><th scope="col">Instrumento</th><th scope="col">Cliente</th><th scope="col">Calibrado em</th><th scope="col">Certificado</th><th scope="col">Etapa</th></tr></thead>
            <tbody>
              <tr v-for="job in jobs" :key="job.id">
                <td><Link :href="route('calibration.jobs.show', job.id)" class="pl-num font-medium hover:text-[var(--pl-accent-text)]">{{ job.number }}</Link></td><td>{{ job.instrument }}</td><td>{{ job.customer || 'Equipamento próprio' }}</td>
                <td class="pl-num">{{ job.calibrated_at ? formatDate(job.calibrated_at) : '—' }}</td><td class="pl-num">{{ job.certificate?.number ?? '—' }}</td><td><StatusChip :tone="jobStages[job.status].tone">{{ jobStages[job.status].label }}</StatusChip></td>
              </tr>
            </tbody>
          </DataTable>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Ainda não foi usado em nenhuma calibração.</p>
        </section>
      </div>

      <aside class="min-w-0 space-y-6">
        <section class="pl-panel" aria-labelledby="standard-certificates">
          <div class="pl-panel-head"><h2 id="standard-certificates" class="font-semibold">Certificados</h2></div>
          <ul v-if="certificates.length" class="divide-y divide-[var(--pl-line)]">
            <li v-for="item in certificates" :key="item.id" class="grid gap-2 border-l-[3px] px-4 py-3 text-sm" :class="item.id === certificate?.id ? 'border-l-[var(--pl-accent-text)]' : 'border-l-transparent'">
              <button type="button" class="text-left" :aria-pressed="item.id === certificate?.id" @click="shown = item.id"><strong class="pl-num font-medium">{{ item.number }}</strong><span class="block text-xs text-[var(--pl-muted)]">{{ item.issuer }}{{ item.accreditation ? ` · ${item.accreditation}` : '' }}</span><span class="block text-xs text-[var(--pl-muted)]">{{ formatDate(item.calibrated_at) }} a {{ formatDate(item.due_at) }}</span></button>
              <div v-if="canManage && !item.jobs" class="flex gap-2"><button type="button" class="ds-button ds-button-ghost" @click="write(item)">Corrigir</button><button type="button" class="ds-button ds-button-ghost" @click="removing = item">Apagar</button></div>
              <p v-else-if="item.jobs" class="text-xs text-[var(--pl-muted)]">Usado em {{ counted(item.jobs, 'calibração', 'calibrações') }}. Já não pode mudar.</p>
            </li>
          </ul>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Nenhum certificado.</p>
        </section>
        <section class="pl-panel" aria-labelledby="standard-facts">
          <div class="pl-panel-head"><h2 id="standard-facts" class="font-semibold">Dados</h2></div>
          <dl class="pl-facts">
            <div class="pl-fact"><dt>Tipo</dt><dd>{{ kinds[standard.kind] }}</dd></div><div class="pl-fact"><dt>Grandeza</dt><dd>{{ disciplines[standard.discipline] }}</dd></div>
            <div v-if="standard.item" class="pl-fact"><dt>No inventário</dt><dd>{{ standard.item }}</dd></div>
          </dl>
          <p v-if="standard.notes" class="whitespace-pre-wrap border-t border-[var(--pl-line)] px-4 py-3 text-sm leading-6">{{ standard.notes }}</p>
        </section>
      </aside>
    </div>

    <SlideOver v-if="editing" title="Editar padrão" :description="standard.code" :disabled="form.processing" @closed="editing = false">
      <template #content><form id="standard-edit" class="px-6 py-5" @submit.prevent="submit"><StandardFields :form="form" :disciplines="disciplines" :item-name="standard.item ?? ''" /></form></template>
      <template #action_buttons>
        <div class="flex justify-end gap-2"><button type="button" class="ds-button ds-button-secondary" @click="editing = false">Voltar</button><button type="submit" form="standard-edit" class="ds-button ds-button-primary" :disabled="form.processing">Guardar</button></div>
      </template>
    </SlideOver>

    <SlideOver v-if="writing" :title="writing === 'new' ? 'Juntar certificado' : 'Corrigir certificado'" :description="standard.name" :disabled="paper.processing" @closed="writing = null">
      <template #content>
        <form id="standard-certificate" class="grid gap-8 px-6 py-5" @submit.prevent="savePaper">
          <div class="pl-form-grid">
            <BaseInput v-model="paper.number" label="N.º do certificado" :error="paper.errors.number" maxlength="120" required />
            <BaseInput v-model="paper.issuer" label="Laboratório que calibrou" :error="paper.errors.issuer" maxlength="200" required />
            <BaseInput v-model="paper.calibrated_at" type="date" label="Calibrado em" :max="today" :error="paper.errors.calibrated_at" required @update:model-value="suggestDue" />
            <BaseInput v-model="paper.due_at" type="date" label="Válido até" :min="paper.calibrated_at" :error="paper.errors.due_at" required />
            <BaseInput v-model="paper.accreditation" label="Acreditação do laboratório" placeholder="ILAC MRA, n.º" :error="paper.errors.accreditation" maxlength="120" />
            <BaseInput v-model="paper.coverage_factor" label="Factor k" inputmode="decimal" :error="paper.errors.coverage_factor" hint="Vem no certificado. Quase sempre 2." required />
            <BaseInput v-model="paper.drift" :label="`Deriva, ${standard.unit}`" inputmode="decimal" :error="paper.errors.drift" hint="Vazio: calcula-se com o certificado anterior." />
          </div>
          <section aria-labelledby="paper-values">
            <div class="flex items-center justify-between gap-3"><h3 id="paper-values" class="font-semibold">Valores, {{ standard.unit }}</h3><p class="text-xs text-[var(--pl-muted)]">Pode colar três colunas de uma folha de cálculo.</p></div>
            <p v-if="paper.errors.values" class="ds-field-error" role="alert">{{ paper.errors.values }}</p>
            <div class="paper-grid mt-3" :data-set="isSet || undefined" role="group" aria-label="Valores certificados">
              <span>Nominal</span><span v-if="isSet">Marca</span><span>Valor</span><span>Incerteza U</span><span />
              <template v-for="(row, index) in paper.values" :key="index">
                <BaseInput v-model="row.nominal" class="pl-num" inputmode="decimal" :aria-label="`Nominal ${index + 1}`" :aria-invalid="Boolean(paper.errors[`values.${index}.nominal`])" @paste="pasteRows($event, index)" />
                <BaseInput v-if="isSet" v-model="row.mark" class="pl-num" placeholder="*" maxlength="10" :aria-label="`Marca ${index + 1}`" />
                <BaseInput v-model="row.value" class="pl-num" inputmode="decimal" :aria-label="`Valor certificado ${index + 1}`" :aria-invalid="Boolean(paper.errors[`values.${index}.value`])" />
                <BaseInput v-model="row.uncertainty" class="pl-num" inputmode="decimal" :aria-label="`Incerteza ${index + 1}`" :aria-invalid="Boolean(paper.errors[`values.${index}.uncertainty`])" />
                <button type="button" class="ds-icon-button" :aria-label="`Retirar a linha ${index + 1}`" :disabled="paper.values.length === 1" @click="paper.values.splice(index, 1)"><Trash2 aria-hidden="true" /></button>
                <p v-for="message in [paper.errors[`values.${index}.nominal`], paper.errors[`values.${index}.value`], paper.errors[`values.${index}.uncertainty`]].filter(Boolean)" :key="message" class="ds-field-error paper-wide" role="alert">{{ message }}</p>
              </template>
            </div>
            <button type="button" class="ds-button ds-button-ghost mt-3" @click="addRow"><Plus aria-hidden="true" /> Mais um valor</button>
            <p v-if="isSet" class="mt-2 text-xs text-[var(--pl-muted)]">Use a marca quando houver duas peças iguais, como 20 g e 20* g.</p>
          </section>
          <BaseTextarea v-model="paper.notes" label="Notas" :rows="2" :error="paper.errors.notes" maxlength="4000" />
        </form>
      </template>
      <template #action_buttons>
        <div class="flex justify-end gap-2"><button type="button" class="ds-button ds-button-secondary" @click="writing = null">Voltar</button><button type="submit" form="standard-certificate" class="ds-button ds-button-primary" :disabled="paper.processing">Guardar</button></div>
      </template>
    </SlideOver>
    <ConfirmDialog v-if="removing" title="Apagar este certificado?" :description="`${removing.number} ainda não foi usado em nenhuma calibração.`" variant="danger" confirm="Apagar" cancel="Voltar" @canceled="removing = null" @confirmed="remove" />
  </div>
</template>

<style scoped>
.paper-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)) 40px; gap: 8px; align-items: center; }
.paper-grid[data-set] { grid-template-columns: minmax(0, 1fr) 64px minmax(0, 1.4fr) minmax(0, 1fr) 40px; }
.paper-grid > span { color: var(--pl-muted); font-size: var(--type-caption); }
.paper-wide { grid-column: 1 / -1; }
</style>
