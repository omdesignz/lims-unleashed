<script setup>
import { computed, ref } from 'vue'
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3'
import { FileDown, Plus, SquarePen } from '@lucide/vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import SlideOver from '@/Components/slide-over.vue'
import DataTable from '@/Components/tables/DataTable.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import { formatMeasure } from '@/Support/calibrationJobs.mjs'
import { decisionLabel, decisionTone, focusCertificate } from '@/Support/calibrationTrace.mjs'
import { formatDate } from '@/Utils/presentation.mjs'
import ReferenceCertificateForm from '../partials/ReferenceCertificateForm.vue'
import ReferenceChain from '../partials/ReferenceChain.vue'
import ReferenceReview from '../partials/ReferenceReview.vue'
import ReferenceUsage from '../partials/ReferenceUsage.vue'
import StandardFields from '../partials/StandardFields.vue'
import TraceInvestigation from '../partials/TraceInvestigation.vue'

defineOptions({ layout: Layout })

const props = defineProps({
  standard: { type: Object, required: true },
  contextLabId: { type: Number, required: true },
  today: { type: String, required: true },
  can: { type: Object, required: true },
  certificates: { type: Array, required: true },
  jobs: { type: Array, required: true },
  usage: { type: Object, required: true },
  disciplines: { type: Object, required: true },
  kinds: { type: Object, required: true },
  decisions: { type: Object, required: true },
  origins: { type: Object, required: true },
  sources: { type: Array, required: true },
  people: { type: Array, required: true },
})

const page = usePage()
const shown = computed({
  get() {
    const url = new URL(page.url, 'https://localhost')
    return Number(url.searchParams.get('certificate')) || focusCertificate(props.standard, 'all')
  },
  set(id) {
    if (!id) return
    const url = new URL(page.url, 'https://localhost')
    if (url.searchParams.get('certificate') === String(id)) return
    url.searchParams.set('certificate', String(id))
    router.replace({ url: url.pathname + url.search + url.hash, preserveState: true, preserveScroll: true })
  },
})
const certificate = computed(() => props.certificates.find(item => item.id === shown.value) ?? props.certificates[0] ?? null)
const current = computed(() => certificate.value?.id === props.standard.certificate?.id)
const draft = computed(() => ['pending', 'returned'].includes(certificate.value?.decision))
const change = row => formatMeasure(Number(row.drift.toPrecision(3)))
const editing = ref(false)
const reviewing = ref(false)
const writing = ref(null)
const removing = ref(false)
const problem = ref('')
const form = useForm({
  context_lab_id: props.contextLabId, revision: props.standard.revision,
  ...Object.fromEntries(['code', 'name', 'discipline', 'kind', 'unit', 'manufacturer', 'model', 'serial_number', 'status', 'status_reason', 'notes'].map(key => [key, props.standard[key] ?? ''])),
  inventory_item_id: props.standard.inventory_item_id,
})
function edit() {
  form.reset()
  form.clearErrors()
  form.revision = props.standard.revision
  editing.value = true
}
function submit() {
  form.put(route('calibration.standards.update', props.standard.id), {
    preserveScroll: true, onSuccess: () => { editing.value = false; form.defaults() },
  })
}
function saved(number) {
  writing.value = null
  shown.value = props.certificates.find(item => item.number === number.trim())?.id
}
function cancel() {
  router.delete(route('calibration.standards.certificates.destroy', [props.standard.id, certificate.value.id]), {
    data: { revision: certificate.value.revision, context_lab_id: props.contextLabId }, preserveScroll: true,
    onError: errors => { problem.value = Object.values(errors)[0] }, onFinish: () => { removing.value = false },
  })
}
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <Head :title="standard.name" />
    <PageHeader :trail="[{ title: 'Padrões', url: route('calibration.standards.index') }, { title: standard.code }]" :title="standard.name"
      :lede="[standard.code, standard.manufacturer, standard.model, standard.serial_number && 'N.º ' + standard.serial_number].filter(Boolean).join(' · ')">
      <template #badges><StatusChip :tone="standard.problem ? 'wait' : 'ok'">{{ standard.problem ? 'Indisponível' : 'Pronto a usar' }}</StatusChip></template>
      <template v-if="can.manage" #actions>
        <button type="button" class="ds-button ds-button-secondary" @click="edit"><SquarePen aria-hidden="true" /> Editar</button>
        <button v-if="standard.status !== 'retired'" type="button" class="ds-button ds-button-primary" @click="writing = 'new'"><Plus aria-hidden="true" /> Juntar certificado</button>
      </template>
    </PageHeader>

    <p v-if="problem" role="alert" class="pl-banner pl-banner-bad">{{ problem }}</p>
    <div v-if="standard.problem || (certificate && !current)" class="pl-banner pl-banner-warn flex-wrap text-sm" role="status">
      <p v-if="standard.problem">{{ standard.problem }}.</p>
      <p v-if="certificate && !current">Está a consultar {{ certificate.number }}.</p>
      <button v-if="standard.certificate && !current" type="button" class="ds-link" @click="shown = standard.certificate.id">Ver certificado actual · {{ standard.certificate.number }}</button>
    </div>

    <div class="pl-dossier-grid">
      <div v-if="certificate" :key="certificate.id" class="min-w-0 space-y-5">
        <section class="pl-panel min-w-0" aria-labelledby="chain-title">
          <div class="pl-panel-head flex-wrap">
            <h2 id="chain-title" class="font-semibold">Cadeia de rastreabilidade</h2>
            <div class="flex flex-wrap items-center gap-3">
              <StatusChip :tone="decisionTone(certificate)">{{ decisionLabel(certificate, decisions) }}</StatusChip>
              <a :href="route('calibration.standards.pdf', [standard.id, certificate.id])" class="ds-link inline-flex items-center gap-1.5 text-sm" aria-label="Descarregar ficha de rastreabilidade em PDF">
                <FileDown class="size-4" aria-hidden="true" /> Ficha PDF
              </a>
            </div>
          </div>
          <div class="grid min-w-0 gap-4 p-4 sm:p-5">
            <div v-if="certificates.length > 1" class="lg:hidden">
              <BaseSelect v-model="shown" label="Certificado em consulta">
                <option v-for="paper in certificates" :key="paper.id" :value="paper.id">{{ paper.number }} · {{ formatDate(paper.calibrated_at) }}</option>
              </BaseSelect>
            </div>
            <p v-if="certificate.blocked" class="pl-banner pl-banner-bad text-sm">Cadeia suspensa. Verifique a origem antes de utilizar estes valores.</p>
            <ReferenceChain :nodes="certificate.chain" :here="certificate.id" :blocked="certificate.blocked_nodes" />
            <p v-if="certificate.evidence_reference" class="text-sm wrap-anywhere"><span class="pl-muted">Cópia controlada · </span>{{ certificate.evidence_reference }}</p>
            <a v-if="certificate.source_certificate_id && !certificate.blocked" class="ds-link text-sm" :href="route('calibration.certificates.pdf', certificate.source_certificate_id)" target="_blank" rel="noopener">Consultar certificado interno</a>
            <p v-if="certificate.notes" class="text-sm wrap-anywhere whitespace-pre-wrap">{{ certificate.notes }}</p>
            <p v-if="certificate.review_note" class="text-sm wrap-anywhere whitespace-pre-wrap"><strong>{{ certificate.decision === 'returned' ? 'Pedido de correcção' : 'Revisão técnica' }}</strong><br />{{ certificate.review_note }}</p>
            <p v-if="certificate.otherReviewer" class="text-sm pl-muted">Aguarda revisão por outra pessoa autorizada.</p>
            <div v-if="draft" class="flex flex-wrap gap-2">
              <button v-if="can.approve && !certificate.otherReviewer && certificate.decision === 'pending'" type="button" class="ds-button ds-button-primary" @click="reviewing = true">Rever certificado</button>
              <button v-if="can.manage" type="button" class="ds-button ds-button-secondary" @click="writing = certificate">Corrigir</button>
              <button v-if="can.manage" type="button" class="ds-button ds-button-ghost" @click="removing = true">Cancelar envio</button>
            </div>
          </div>
        </section>

        <TraceInvestigation :certificate="certificate" :can="can" :lab="contextLabId" :today="today" :people="people" />

        <section class="pl-panel" aria-labelledby="standard-values">
          <div class="pl-panel-head flex-wrap"><h2 id="standard-values" class="font-semibold">Valores certificados</h2><p v-if="certificate" class="text-sm text-[var(--pl-muted)]">{{ certificate.number }}, k = {{ formatMeasure(certificate.coverage_factor) }}</p></div>
          <DataTable v-if="certificate">
            <thead><tr><th scope="col" class="text-right">Nominal, {{ standard.unit }}</th><th scope="col" class="text-right">Valor certificado</th><th scope="col" class="text-right">Correcção</th><th scope="col" class="text-right">Incerteza U</th><th scope="col" class="text-right">Deriva</th></tr></thead>
            <tbody>
              <tr v-for="(row, index) in certificate.values" :key="index">
                <td class="pl-num text-right"><span class="sm:hidden">Nominal · </span>{{ formatMeasure(row.nominal) }}{{ row.mark }}<span class="sm:hidden">&nbsp;{{ standard.unit }}</span></td><td class="pl-num text-right">{{ formatMeasure(row.value) }}</td>
                <td class="pl-num text-right">{{ row.value - row.nominal > 0 ? '+' : '' }}{{ formatMeasure(Number((row.value - row.nominal).toPrecision(6))) }}</td><td class="pl-num text-right">{{ formatMeasure(row.uncertainty) }}</td><td class="pl-num text-right">{{ certificate.drift === null && !row.derived ? '—' : change(row) }}</td>
              </tr>
            </tbody>
          </DataTable>
          <p v-if="certificate" class="border-t border-[var(--pl-line)] px-4 py-3 text-sm text-[var(--pl-muted)]">
            <template v-if="certificate.drift !== null">Deriva indicada pelo laboratório.</template>
            <template v-else-if="certificate.drift_source">Deriva estimada nos pontos comparáveis com o certificado
              <button type="button" class="ds-link" @click="shown = certificate.drift_source.id">{{ certificate.drift_source.number }}</button>.
            </template>
            <template v-else>O registo anterior não inclui uma avaliação de deriva.</template>
          </p>
        </section>


        <ReferenceUsage :primary="certificate.id" :jobs="jobs" :usage="usage" :decisions="decisions" />
      </div>
      <div v-else class="pl-panel grid justify-items-start gap-3 p-6 text-sm">
        <h2 class="font-semibold">Documentar a origem</h2>
        <p>Junte os pontos certificados, a incerteza e a evidência de calibração. Uma pessoa autorizada revê estes dados antes da utilização.</p>
      </div>

      <aside class="min-w-0 space-y-5">
        <section v-if="certificates.length" class="pl-panel" aria-labelledby="standard-certificates">
          <div class="pl-panel-head"><h2 id="standard-certificates" class="font-semibold">Certificados</h2><span class="pl-num text-sm pl-muted">{{ certificates.length }}</span></div>
          <ul class="max-h-96 divide-y divide-[var(--pl-line)] overflow-y-auto">
            <li v-for="item in certificates" :key="item.id">
              <button type="button" class="grid w-full gap-1 border-l-[3px] px-4 py-3 text-left text-sm wrap-anywhere hover:bg-[var(--pl-layer)]"
                :class="item.id === certificate.id ? 'border-l-[var(--pl-accent-text)] bg-[var(--pl-layer)]' : 'border-l-transparent'" :aria-pressed="item.id === certificate.id" @click="shown = item.id">
                <span class="flex flex-wrap items-center justify-between gap-2"><strong class="font-medium">{{ item.number }}</strong>
                  <StatusChip :tone="decisionTone(item)">{{ decisionLabel(item, decisions) }}</StatusChip>
                </span>
                <span class="text-xs pl-muted">{{ formatDate(item.calibrated_at) }} a {{ formatDate(item.due_at) }}</span>
                <span v-if="item.id === standard.certificate?.id" class="text-xs text-[var(--pl-accent-text)]">Actual</span>
              </button>
            </li>
          </ul>
        </section>

        <section class="pl-panel" aria-labelledby="standard-facts">
          <div class="pl-panel-head"><h2 id="standard-facts" class="font-semibold">Ficha do padrão</h2></div>
          <dl class="pl-facts">
            <div class="pl-fact"><dt>Tipo</dt><dd>{{ kinds[standard.kind] }}</dd></div>
            <div class="pl-fact"><dt>Grandeza</dt><dd>{{ disciplines[standard.discipline] }} · {{ standard.unit }}</dd></div>
            <div v-if="standard.equipment" class="pl-fact"><dt>Equipamento</dt><dd><Link :href="standard.equipment.url" class="ds-link">{{ standard.item }}</Link><br />{{ standard.equipment.status.label }}</dd></div>
          </dl>
          <div v-if="can.calibrate && standard.equipment && standard.equipment.status.key !== 'retired'" class="px-4 pb-4 text-sm">
            <Link :href="route('calibration.jobs.create', { item: standard.inventory_item_id })" class="ds-link">Abrir ordem de calibração</Link>
          </div>
          <p v-if="standard.notes" class="border-t border-[var(--pl-line)] px-4 py-3 text-sm leading-6 wrap-anywhere whitespace-pre-wrap">{{ standard.notes }}</p>
        </section>

        <section v-if="certificate?.events?.length" class="pl-panel" aria-labelledby="reference-history">
          <div class="pl-panel-head"><h2 id="reference-history" class="font-semibold">Histórico e documentos</h2></div>
          <ol class="divide-y divide-[var(--pl-line)] text-sm">
            <li v-for="(event, index) in [...certificate.events].reverse()" :key="index" class="grid min-w-0 gap-1 p-4 wrap-anywhere">
              <strong class="font-medium">{{ event.title }}</strong>
              <p class="text-xs pl-muted">{{ event.by }} · {{ formatDate(event.at, true) }}</p>
              <p v-if="event.note">{{ event.note }}</p>
              <a v-for="file in event.files" :key="file.id" :href="route('calibration.standards.certificates.evidence', [standard.id, certificate.id, file.id])" class="ds-link mt-1 flex items-center gap-2">
                <FileDown class="size-4 shrink-0" aria-hidden="true" />{{ file.name }}
              </a>
            </li>
          </ol>
        </section>
      </aside>
    </div>
    <SlideOver v-if="editing" title="Editar padrão" :description="standard.code" :disabled="form.processing" @closed="editing = false">
      <template #content><form id="standard-edit" class="px-6 py-5" @submit.prevent="submit"><StandardFields :form="form" :disciplines="disciplines" :locked="standard.locked" :can-equipment="can.equipment" :item-name="standard.item ?? ''" /></form></template>
      <template #action_buttons>
        <div class="flex justify-end gap-2"><button type="button" class="ds-button ds-button-secondary" @click="editing = false">Voltar</button><button type="submit" form="standard-edit" class="ds-button ds-button-primary" :disabled="form.processing">Guardar</button></div>
      </template>
    </SlideOver>
    <ReferenceCertificateForm v-if="writing" :existing="writing === 'new' ? null : writing" :previous="certificate" :standard="standard" :lab="contextLabId" :today="today" :sources="sources" :origins="origins" @close="writing = null" @saved="saved" />
    <ReferenceReview v-if="reviewing" :standard="standard" :lab="contextLabId" :certificate="certificate" @close="reviewing = false" />
    <ConfirmDialog v-if="removing" title="Cancelar o envio?" :description="certificate.number + ' deixa de aguardar revisão. O registo e os documentos ficam no histórico.'" variant="danger" confirm="Cancelar envio" cancel="Voltar" @canceled="removing = false" @confirmed="cancel" />
  </div>
</template>
