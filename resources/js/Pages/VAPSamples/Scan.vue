<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { Head, Link, useForm, useHttp, usePage } from '@inertiajs/vue3'
import { ArrowRight, Check, CircleCheck, QrCode, ScanLine, X } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import DraftGuard from '@/Components/DraftGuard.vue'
import ReceiptFields from '@/Components/customer-requests/ReceiptFields.vue'
import SampleLabelCamera from '@/Components/customer-requests/SampleLabelCamera.vue'
import { intakeSummary } from '@/Support/analysisRequest.mjs'
import { deliveryLimit, deliveryProgress, normalizeSampleCode, scanEntryIssue, scanIssue, scannedDelivery } from '@/Support/sampleLabels.mjs'

defineOptions({ layout: Layout })

const props = defineProps({ sampleTypes: { type: Object, required: true }, selectedRequest: Object })
const page = usePage()
const lastDelivery = computed(() => page.flash?.delivery)
const input = ref(null)
const camera = ref(null)
const deliveryHeading = ref(null)
const typed = ref('')
const waiting = ref([])
const samples = ref([])
const ticket = ref(null)
const issue = ref('')
const notice = ref('')
const clearing = ref(false)
const lookup = useHttp({ code: '' })
const receipt = useForm({
  sample_type: 'ROTINA', collection_type: 'direct', conditioning_status: 'accepted',
  integrity_observations: '', chain_of_custody_notes: '',
})
const busy = computed(() => waiting.value.length > 0 || receipt.processing)
const full = computed(() => samples.value.length >= deliveryLimit)
const progress = computed(() => deliveryProgress(ticket.value, samples.value))
const ready = computed(() => samples.value.length && !progress.value.conflicts.length && !busy.value && !typed.value.trim() && receipt.conditioning_status
  && (receipt.conditioning_status !== 'restricted' || receipt.integrity_observations.trim()))
let disposed = false

function focusReader() {
  nextTick(() => input.value?.focus())
}

function submitTyped() {
  const code = typed.value
  typed.value = ''
  enqueue(code)
  focusReader()
}

function enqueue(raw) {
  const code = normalizeSampleCode(raw)
  if (receipt.processing || clearing.value || !code) return
  notice.value = ''
  issue.value = scanEntryIssue(code, waiting.value, samples.value)
  if (issue.value) return
  waiting.value.push(code)
  if (waiting.value.length === 1) readPending()
}

async function readPending() {
  while (!disposed && waiting.value.length) {
    lookup.code = waiting.value[0]
    lookup.clearErrors()
    try {
      const result = await lookup.post(route('vap_samples.labels.lookup'))
      if (disposed) return
      const problem = scanIssue(ticket.value ?? props.selectedRequest, samples.value, result)
      if (problem) {
        issue.value = problem
      } else {
        if (!ticket.value) receipt.collection_type = result.ticket.collection_type
        ticket.value = result.ticket
        samples.value.unshift(result.sample)
        receipt.clearErrors()
        notice.value = 'Amostra ' + (result.sample.index + 1) + ' adicionada à entrega.'
      }
    } catch (error) {
      if (disposed) return
      const status = error?.response?.status ?? error?.status
      issue.value = lookup.errors.code || ({
        403: 'Não tem autorização ou qualificação para esta recepção.',
        404: 'Etiqueta não reconhecida neste laboratório.',
        429: 'Aguarde alguns instantes e volte a ler a etiqueta.',
      })[status] || 'Não foi possível verificar a etiqueta. Confirme a ligação e volte a tentar.'
    } finally {
      waiting.value.shift()
    }
  }
}

function reviewDelivery() {
  camera.value?.stop()
  nextTick(() => {
    deliveryHeading.value?.focus({ preventScroll: true })
    deliveryHeading.value?.scrollIntoView({ block: 'start' })
  })
}

function clearDelivery() {
  if (busy.value) return
  clearing.value = false
  typed.value = ''
  samples.value = []
  ticket.value = null
  issue.value = ''
  notice.value = ''
  receipt.reset()
  receipt.clearErrors()
  focusReader()
}

function removeSample(index) {
  if (busy.value) return
  samples.value = samples.value.filter(sample => sample.index !== index)
  if (!samples.value.length) {
    clearDelivery()
    return
  }
  issue.value = ''
  receipt.clearErrors()
  notice.value = 'Amostra ' + (index + 1) + ' retirada da entrega.'
  focusReader()
}

function removeReceived() {
  if (busy.value) return
  const conflicts = progress.value.conflicts
  samples.value = samples.value.filter(sample => !conflicts.includes(sample))
  if (!samples.value.length) {
    clearDelivery()
    return
  }
  receipt.clearErrors()
  issue.value = ''
  notice.value = 'Só ficaram na lista as amostras por receber.'
}

function confirmDelivery() {
  if (!ready.value || !ticket.value) return
  receipt.transform(data => scannedDelivery(data, ticket.value, samples.value))
    .post(route('vap_samples.receive', ticket.value.id), {
      preserveState: 'errors', preserveScroll: 'errors',
      onError: errors => {
        for (const sample of samples.value) {
          if (errors['received.' + sample.index]) ticket.value.received_indexes.push(sample.index)
        }
      },
    })
}

onMounted(() => {
  if (window.matchMedia('(pointer: fine)').matches) focusReader()
})
onBeforeUnmount(() => {
  disposed = true
  lookup.cancel()
})
</script>

<template>
  <div class="pl-page min-w-0 space-y-6 wrap-anywhere">
    <Head title="Ler etiquetas QR" />
    <PageHeader :crumbs="[{ title: 'Recepção', url: route('vap_samples.index') }, { title: 'Etiquetas QR' }]"
      title="Ler etiquetas QR" lede="Leia apenas as amostras presentes. Confirme uma entrega de cada vez, com até 50 amostras do mesmo pedido.">
      <template #actions>
        <Link :href="selectedRequest ? route('vap_samples.review', selectedRequest.id) : route('vap_samples.index')" class="ds-button ds-button-secondary">
          {{ selectedRequest ? 'Voltar ao pedido' : 'Entrada de amostras' }}
        </Link>
      </template>
    </PageHeader>

    <section v-if="lastDelivery && !ticket" role="status" class="space-y-2 border-l-2 border-[var(--pl-ok)] bg-[var(--pl-layer)] p-4 text-sm">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <strong class="inline-flex items-center gap-2"><CircleCheck class="size-5 text-[var(--pl-ok)]" aria-hidden="true" />Recepção registada · {{ lastDelivery.reference }}</strong>
        <Link :href="route('vap_samples.review', lastDelivery.id)" class="ds-link inline-flex min-h-10 items-center gap-2">Ver pedido<ArrowRight class="size-4" aria-hidden="true" /></Link>
      </div>
      <p>{{ intakeSummary(lastDelivery.progress) }} · {{ lastDelivery.progress.received === lastDelivery.progress.total ? 'Recepção concluída' : (lastDelivery.progress.total - lastDelivery.progress.received) + ' por receber' }}</p>
      <details>
        <summary class="ds-link cursor-pointer py-2">Códigos desta entrega ({{ lastDelivery.samples.length }})</summary>
        <ul class="space-y-2">
          <li v-for="sample in lastDelivery.samples" :key="sample.code">{{ sample.position }}. {{ sample.name }} · <span class="pl-num">{{ sample.code }}</span></li>
        </ul>
      </details>
    </section>
    <div class="grid min-w-0 items-start gap-5 xl:grid-cols-[minmax(0,1fr)_23rem]">
      <div class="min-w-0 space-y-5">
        <section class="pl-panel space-y-4 p-4 sm:p-6" aria-labelledby="reader-heading">
          <h2 id="reader-heading" class="pl-d3 flex items-center gap-2"><ScanLine class="size-5 text-[var(--pl-accent)]" aria-hidden="true" />Leitor de etiquetas</h2>
          <p v-if="selectedRequest" class="pl-muted text-sm">Pedido seleccionado · {{ selectedRequest.reference }}</p>
          <form class="space-y-2" @submit.prevent="submitTyped">
            <label for="label-code" class="ds-field-label">Código da etiqueta</label>
            <div class="flex flex-wrap gap-2">
              <BaseInput id="label-code" ref="input" v-model="typed" class="ds-field min-w-0 flex-1 font-mono" maxlength="80"
                :disabled="receipt.processing || clearing" autocomplete="off" autocapitalize="characters" :spellcheck="false"
                placeholder="L1-…" @keydown.enter.prevent="submitTyped" />
              <button type="submit" class="ds-button ds-button-secondary" :disabled="!typed.trim() || receipt.processing">Adicionar</button>
            </div>
            <p class="ds-field-hint">Use o leitor de bancada ou introduza o código e prima Enter.</p>
          </form>
          <SampleLabelCamera ref="camera" :disabled="receipt.processing || clearing || full" @scan="enqueue">
            <div v-if="waiting.length || issue || notice || ticket" class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-sm">
              <div class="min-w-0 space-y-1">
                <p v-if="waiting.length" class="pl-muted" role="status">A verificar etiquetas ({{ waiting.length }})…</p>
                <p v-if="issue" class="ds-field-error" role="alert">{{ issue }}</p>
                <p v-if="notice" class="font-medium text-[var(--pl-ok)]" role="status">{{ notice }}</p>
              </div>
              <button v-if="ticket" type="button" class="ds-link min-h-10" :disabled="busy" @click="reviewDelivery">
                Rever entrega ({{ samples.length }})
              </button>
            </div>
          </SampleLabelCamera>
        </section>

        <section v-if="ticket" class="pl-panel min-w-0 px-4 sm:px-6" aria-labelledby="delivery-heading">
          <header class="space-y-2 border-b border-[var(--pl-line)] py-5">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <h2 id="delivery-heading" ref="deliveryHeading" tabindex="-1" class="pl-d3 scroll-mt-24">{{ ticket.customer }}</h2>
              <span class="pl-num text-xs font-semibold">{{ ticket.reference }}</span>
            </div>
            <p class="pl-muted text-sm">{{ [ticket.site, ticket.product].filter(Boolean).join(' · ') }}</p>
            <p v-if="ticket.notes" class="whitespace-pre-line text-sm"><strong>Nota do cliente · </strong>{{ ticket.notes }}</p>
            <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
              <span>{{ progress.received }} {{ progress.received === 1 ? 'recebida' : 'recebidas' }} · <strong>{{ progress.incoming }} nesta entrega</strong> · {{ progress.remaining }} em falta</span>
              <button type="button" class="ds-link min-h-10" :disabled="busy" @click="clearing = true">Limpar entrega</button>
            </div>
          </header>
          <ol class="max-h-96 divide-y divide-[var(--pl-line)] overflow-y-auto">
            <li v-for="sample in samples" :key="sample.index" class="flex items-center gap-3 py-3 text-sm">
              <span class="pl-num min-w-8 font-bold">{{ sample.index + 1 }}</span>
              <div class="min-w-0 flex-1">
                <strong>{{ sample.name }}</strong>
                <span v-if="progress.conflicts.includes(sample)" class="ds-field-error ml-2">Já recebida</span>
                <p class="pl-muted mt-1">{{ [sample.lot && 'Lote ' + sample.lot, sample.quantity, sample.packaging].filter(Boolean).join(' · ') }}</p>
                <p v-if="sample.notes && sample.notes !== ticket.notes" class="mt-1 whitespace-pre-line">{{ sample.notes }}</p>
              </div>
              <button type="button" class="ds-icon-button shrink-0" :aria-label="'Remover amostra ' + (sample.index + 1)" :disabled="busy" @click="removeSample(sample.index)">
                <X class="size-4" aria-hidden="true" />
              </button>
            </li>
          </ol>
        </section>
      </div>
      <form v-if="ticket" class="pl-panel min-w-0 space-y-4 p-4 sm:p-6" @submit.prevent="confirmDelivery">
        <h2 class="pl-d3">Recepção física</h2>
        <ReceiptFields :receipt="receipt" :sample-types="sampleTypes" :busy="receipt.processing" scanning />
        <div v-if="progress.conflicts.length" class="space-y-2">
          <p role="alert" class="ds-field-error">{{ progress.conflicts.length === 1
            ? 'A amostra ' + (progress.conflicts[0].index + 1) + ' já foi recebida.'
            : 'Já foram recebidas as amostras ' + progress.conflicts.map(row => row.index + 1).join(', ') + '.' }}</p>
          <button type="button" class="ds-button ds-button-secondary w-full" :disabled="busy" @click="removeReceived">
            Retirar da lista ({{ progress.conflicts.length }})
          </button>
        </div>
        <p v-else-if="receipt.hasErrors" role="alert" class="ds-field-error">{{ Object.values(receipt.errors)[0] }}</p>
        <p v-if="typed.trim()" class="ds-field-hint">Adicione ou apague o código por ler antes de confirmar.</p>
        <p class="ds-copy text-sm">Confirme apenas as amostras que recebeu nestas condições. As restantes continuam por receber.</p>
        <button type="submit" class="ds-button ds-button-primary w-full" :disabled="!ready">
          {{ receipt.processing ? 'A registar…' : 'Confirmar recepção (' + samples.length + ')' }}<Check aria-hidden="true" />
        </button>
      </form>
      <section v-else class="border-t border-[var(--pl-line)] py-5 text-sm">
        <QrCode class="mb-3 size-8 text-[var(--pl-accent)]" aria-hidden="true" />
        <h2 class="pl-d3">Pronto para a próxima entrega</h2>
        <p class="ds-copy mt-2">A primeira etiqueta identifica o pedido. Pode receber as restantes amostras noutro dia.</p>
      </section>
    </div>

    <DraftGuard :dirty="Boolean(samples.length || waiting.length || typed.trim())"
      description="As etiquetas lidas e as notas desta entrega serão perdidas. A recepção ainda não foi registada." />
    <ConfirmDialog v-if="clearing" title="Limpar esta entrega?" description="As etiquetas serão retiradas da lista. Nenhuma destas amostras será registada."
      confirm="Limpar entrega" cancel="Voltar" @confirmed="clearDelivery" @canceled="clearing = false" />
  </div>
</template>
