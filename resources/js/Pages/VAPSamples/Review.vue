<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3'
import { ArrowRight, Check, CircleCheck, MessagesSquare, ScanLine } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import { formatDate } from '@/Utils/presentation.mjs'
import ReceiptFields from '@/Components/customer-requests/ReceiptFields.vue'
import SampleList from '@/Components/customer-requests/SampleList.vue'
import { parameterCoverage } from '@/Support/analysisRequest.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  ticket: { type: Object, required: true },
  review: Object,
  qualified: Boolean,
  blocker: String,
  department: String,
  sampleTypes: Object,
  productId: Number,
  productOptions: Array,
  canContact: Boolean,
  canViewProfiles: Boolean,
  correctionRevision: String,
  feedback: Object,
  entries: Array,
})
const page = usePage()
const notice = computed(() => page.flash?.intake?.id === props.ticket.id ? page.flash.intake : null)
const scope = computed(() => props.review?.scope)
const coverage = computed(() => parameterCoverage(scope.value?.profiles ?? []))
const open = computed(() => ['pending', 'in_progress'].includes(props.ticket.status))
const outstanding = computed(() => props.ticket.rows.flatMap((row, index) => row.received ? [] : [index]))
const complete = computed(() => !outstanding.value.length)
const canReceive = computed(() => open.value && !complete.value && props.qualified && props.review?.approved)
const awaitingCorrection = computed(() => props.ticket.progress.awaiting_correction)
const needsConfirmation = computed(() => props.review?.changed || awaitingCorrection.value)
const asking = ref(false)
const message = ref(null)
const correction = useForm({ body: '', correction: { revision: props.correctionRevision, row: null } })
const approval = useForm({ product_id: props.productId, revision: props.review?.revision, confirm_changes: false })
const receipt = useForm({
  revision: props.review?.revision,
  rows: outstanding.value.length === 1 ? [...outstanding.value] : [],
  received: false,
  sample_type: 'ROTINA',
  collection_type: props.ticket.details.collection_required ? 'programmed' : 'direct',
  conditioning_status: '',
  integrity_observations: '',
  chain_of_custody_notes: '',
})
watch(() => receipt.rows, () => { receipt.received = false })
const errors = computed(() => [...Object.values(approval.errors), ...Object.values(receipt.errors), ...Object.values(correction.errors)])
const ready = computed(() => receipt.received && receipt.rows.length && receipt.rows.length <= 50
  && receipt.conditioning_status && (receipt.conditioning_status !== 'restricted' || receipt.integrity_observations.trim()))
const submitting = computed(() => approval.processing || receipt.processing || correction.processing)
const steps = computed(() => [
  { title: 'Pedido recebido', date: props.ticket.submitted_at, done: true },
  { title: 'Aprovação', note: awaitingCorrection.value ? 'Aguarda correcção do cliente' : null, date: props.review?.approved ? props.ticket.progress.approved_at : null, done: props.review?.approved },
  { title: 'Recepção', note: props.ticket.progress.received + ' de ' + props.ticket.progress.total + (props.ticket.progress.total === 1 ? ' amostra' : ' amostras'), done: complete.value },
])

function matchProduct(id) {
  router.get(route('vap_samples.review', props.ticket.id), id ? { product_id: id } : {}, { preserveScroll: true, replace: true })
}
function askForCorrection(index = null) {
  if (submitting.value || !props.correctionRevision || asking.value) return
  const row = index === null ? null : props.ticket.rows[index]
  const identity = row && [row.sample_name, row.lot && 'lote ' + row.lot].filter(Boolean).join(' · ')
  correction.clearErrors()
  correction.correction.row = index
  correction.body = row
    ? 'Confirme a identificação e o lote da amostra ' + (index + 1) + (identity ? ' (' + identity + ')' : '') + '.'
    : ''
  asking.value = true
  nextTick(() => message.value?.focus())
}
function sendCorrection() {
  if (!correction.body.trim() || !props.correctionRevision || submitting.value) return
  correction.post(route('customerrequests.messages.store', props.ticket.id), { preserveState: 'errors' })
}
function approve() {
  if (!props.review || props.review.approved || !props.qualified || submitting.value) return
  approval.post(route('vap_samples.approve', props.ticket.id), { preserveState: 'errors' })
}
function receive() {
  if (!canReceive.value || !ready.value || submitting.value) return
  receipt.post(route('vap_samples.receive', props.ticket.id), { preserveState: 'errors' })
}
</script>

<template>
  <div class="pl-page">
    <Head title="Rever pedido de análises" />
    <PageHeader :crumbs="[{ title: 'Amostras', url: route('vap_samples.index') }, { title: ticket.reference || 'Pedido' }]"
      :title="ticket.customer" :lede="[ticket.site, ticket.reference].filter(Boolean).join(' · ')">
      <template #actions>
        <Link v-if="canReceive" :href="route('vap_samples.scan', { request_id: ticket.id })" class="ds-button ds-button-primary">
          <ScanLine aria-hidden="true" />Ler etiquetas QR
        </Link>
        <Link v-if="canContact" :href="route('customerrequests.conversation', ticket.id)" class="ds-button ds-button-secondary">
          <MessagesSquare aria-hidden="true" />Conversa com o cliente
        </Link>
        <Link :href="route('vap_samples.index')" class="ds-button ds-button-secondary">Entrada de amostras</Link>
      </template>
    </PageHeader>

    <div v-if="notice" role="status" class="mb-5 flex items-start gap-3 border-l-2 border-[var(--pl-ok)] bg-[var(--pl-layer)] p-4 text-sm">
      <CircleCheck class="size-5 shrink-0 text-[var(--pl-ok)]" aria-hidden="true" />
      <p><strong class="mr-2">{{ notice.title }}</strong>{{ notice.message }}</p>
    </div>
    <ol class="mb-6 grid gap-4 border-y border-[var(--pl-line)] py-5 sm:grid-cols-3">
      <li v-for="(step, index) in steps" :key="step.title" class="flex items-center gap-3">
        <CircleCheck v-if="step.done" class="size-6 shrink-0 text-[var(--pl-ok)]" aria-hidden="true" />
        <span v-else class="pl-num grid size-6 shrink-0 place-items-center rounded-full border border-[var(--pl-line)] text-xs">{{ index + 1 }}</span>
        <div>
          <strong class="text-sm">{{ step.title }}</strong>
          <p class="pl-muted text-xs">{{ step.date ? formatDate(step.date, true) : step.note || (open ? 'Aguarda revisão' : 'Pedido fechado') }}</p>
        </div>
      </li>
    </ol>

    <div v-if="errors.length" role="alert" class="ds-panel mb-5 p-4 text-sm">
      <p v-for="message in errors" :key="message" class="ds-field-error">{{ message }}</p>
      <Link :href="route('vap_samples.review', ticket.id)" class="ds-link mt-2 inline-block">Actualizar pedido</Link>
    </div>
    <div class="grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_23rem]">
      <div class="min-w-0 space-y-6">
        <section class="pl-panel space-y-4 p-5 sm:p-6">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="pl-d3">Pedido do cliente</h2>
            <span class="ds-chip">{{ ticket.details.collection_required ? 'Recolha solicitada' : 'Entrega pelo cliente' }}</span>
          </div>
          <p v-if="ticket.version > 1" class="border-l-2 border-[var(--pl-accent)] pl-3 text-sm">
            Versão {{ ticket.version }} · Actualizada pelo cliente em {{ formatDate(ticket.revised_at, true) }}
          </p>
          <dl class="grid gap-4 text-sm sm:grid-cols-2">
            <div><dt class="ds-field-label">Produto declarado</dt><dd class="mt-1 font-semibold wrap-anywhere">{{ ticket.details.product_name || 'Por identificar' }}</dd></div>
            <div><dt class="ds-field-label">Matriz</dt><dd class="mt-1 font-semibold">{{ ticket.details.matrix || 'Por identificar' }}</dd></div>
            <div><dt class="ds-field-label">Data preferencial</dt><dd class="mt-1">{{ ticket.preferred_date ? formatDate(ticket.preferred_date) : 'Por combinar' }}</dd></div>
            <div><dt class="ds-field-label">Prioridade solicitada</dt><dd class="mt-1">{{ { low: 'Baixa', normal: 'Normal', high: 'Alta' }[ticket.priority] || 'Normal' }}</dd></div>
          </dl>
          <div class="border-t border-[var(--pl-line)] pt-3 text-sm wrap-anywhere">
            <p class="font-semibold">{{ ticket.title }}</p>
            <p class="pl-muted mt-1 whitespace-pre-wrap">{{ ticket.description }}</p>
            <p v-if="ticket.notes" class="mt-2 whitespace-pre-wrap">{{ ticket.notes }}</p>
          </div>
        </section>

        <section class="pl-panel space-y-4 p-5 sm:p-6">
          <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="pl-d3">Perfis e parâmetros</h2>
            <span v-if="department" class="ds-chip">{{ department }}</span>
          </div>
          <div v-if="productOptions?.length && !review?.approved && open && !complete">
            <RecordSelect :model-value="productId" label="Corresponder ao produto do catálogo" :records="productOptions"
              placeholder="Escolher produto compatível" @update:model-value="matchProduct" />
            <p class="ds-field-hint mt-2">A selecção mantém os perfis pedidos e o registo original do cliente.</p>
          </div>
          <p v-else-if="productOptions && !review && !complete" class="ds-copy text-sm">
            Não há um produto compatível com todos os perfis pedidos. Confirme a selecção com o cliente ou verifique a configuração do catálogo.
          </p>
          <p v-if="blocker" class="ds-field-error" role="alert">{{ blocker }}</p>
          <div v-if="review?.changed && ticket.previous_scope" class="border-l-2 border-[var(--pl-accent)] pl-4 text-sm">
            <strong>O catálogo mudou desde a última confirmação.</strong>
            <p class="mt-2 font-semibold">Selecção anterior · {{ ticket.previous_scope.product_name }} · {{ ticket.previous_scope.matrix }}</p>
            <p v-for="profile in ticket.previous_scope.profiles" :key="profile.id" class="pl-muted mt-1">
              {{ profile.name }} · {{ profile.parameters.map(item => item.name).join(', ') }}
            </p>
          </div>
          <p v-else-if="review?.configuration_changed" role="status" class="border-l-2 border-[var(--pl-accent)] pl-4 text-sm">
            A configuração técnica dos ensaios mudou desde a aprovação. Verifique os parâmetros dos perfis antes de voltar a aprovar.
          </p>
          <template v-if="scope">
            <p class="text-sm font-semibold">Catálogo actual · {{ scope.product_name }} · {{ scope.matrix }}</p>
            <div v-for="profile in scope.profiles" :key="profile.id" class="border-t border-[var(--pl-line)] pt-3">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <strong class="text-sm">{{ profile.name }}</strong>
                <Link v-if="canViewProfiles" :href="route('profiles.show', profile.id)" class="ds-link text-sm" :aria-label="'Ver perfil ' + profile.name">Ver perfil</Link>
              </div>
              <p class="ds-copy mt-1 text-sm wrap-anywhere">{{ profile.parameters.map(item => item.name).join(' · ') }}</p>
            </div>
            <p class="pl-muted text-sm">{{ coverage.parameters.length }} {{ coverage.parameters.length === 1 ? 'parâmetro' : 'parâmetros distintos' }}<span v-if="coverage.overlap"> · Os parâmetros comuns contam uma só vez.</span></p>
          </template>
          <p v-else class="text-sm">Pedido original · {{ ticket.profile_names.join(', ') || 'Perfis a confirmar' }}</p>
        </section>

        <section class="pl-panel p-5 sm:p-6">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="pl-d3">{{ canReceive ? 'Assinalar amostras recebidas' : 'Amostras declaradas' }}</h2>
          </div>
          <p v-if="canReceive" class="ds-copy mt-2 text-sm">Agrupe apenas amostras entregues nas mesmas condições. As restantes continuam pendentes.</p>
          <SampleList :samples="ticket.rows" :busy="submitting" :selected="canReceive ? receipt.rows : undefined"
            @update:selected="receipt.rows = $event">
            <template #default="{ sample: row, index }">
              <component :is="canReceive && !row.received ? 'label' : 'div'" class="flex items-start gap-3 py-4 text-sm"
                :class="{ 'cursor-pointer': canReceive && !row.received }">
                <CheckboxInput v-if="canReceive && !row.received" v-model="receipt.rows" :value="index"
                  :disabled="submitting || (receipt.rows.length >= 50 && !receipt.rows.includes(index))"
                  class="ds-checkbox mt-1" />
                <span v-else class="pl-num pl-muted">{{ index + 1 }}</span>
                <span class="min-w-0 flex-1 wrap-anywhere">
                  <strong>{{ row.sample_name || row.product_name || scope?.product_name || 'Amostra ' + (index + 1) }}</strong>
                  <span class="pl-muted mt-1 block">{{ [row.lot && 'Lote ' + row.lot, row.quantity, row.packaging].filter(Boolean).join(' · ') }}</span>
                  <span v-if="row.notes && row.notes !== ticket.notes" class="mt-1 block">{{ row.notes }}</span>
                </span>
                <button v-if="correctionRevision && row.batch_index != null" class="ds-link min-h-10 shrink-0" type="button"
                  :aria-label="'Pedir correcção da amostra ' + (index + 1)" :disabled="submitting || asking" @click="askForCorrection(index)">
                  Corrigir
                </button>
                <span v-if="row.received" class="inline-flex items-center gap-1 text-[var(--pl-ok)]"><Check class="size-4" aria-hidden="true" />Recebida</span>
              </component>
            </template>
          </SampleList>
        </section>
      </div>

      <aside class="min-w-0 space-y-5">
        <section class="pl-panel space-y-4 p-5 sm:p-6">
          <form v-if="asking" class="space-y-4" @submit.prevent="sendCorrection">
            <h2 class="pl-d3">Pedir correcção</h2>
            <p class="ds-copy text-sm">O cliente recebe a mensagem no portal e pode actualizar este pedido sem perder a referência.</p>
            <div class="ds-field-group">
              <label for="correction-body" class="ds-field-label">
                {{ correction.correction.row == null ? 'O que precisa de ser revisto?' : 'Mensagem sobre a amostra ' + (correction.correction.row + 1) }}
              </label>
              <textarea id="correction-body" ref="message" v-model="correction.body" class="ds-field" rows="5"
                placeholder="Indique o dado a corrigir e como o confirmar." required maxlength="3000" :disabled="submitting" />
            </div>
            <button type="submit" class="ds-button ds-button-primary w-full" :disabled="!correction.body.trim() || submitting">Enviar pedido de correcção</button>
            <button type="button" class="ds-button ds-button-secondary w-full" :disabled="submitting" @click="asking = false">Voltar à revisão</button>
          </form>
          <template v-else-if="complete">
            <h2 class="pl-d3">Recepção concluída</h2>
            <p class="ds-copy text-sm">Todas as amostras deste pedido foram registadas. Acompanhe o trabalho na fila de amostras.</p>
            <Link :href="route('vap_samples.queue')" class="ds-button ds-button-primary w-full">Fila de amostras<ArrowRight aria-hidden="true" /></Link>
          </template>
          <h2 v-else-if="!open" class="pl-d3">Pedido fechado</h2>
          <template v-else-if="!scope">
            <h2 class="pl-d3">Confirmar o catálogo</h2>
            <p class="ds-copy text-sm">Verifique o produto, a matriz e os perfis do pedido com o cliente antes de aprovar.</p>
          </template>
          <p v-else-if="!qualified" class="ds-copy text-sm">A aprovação e a recepção exigem qualificação activa para o departamento {{ department }}.</p>
          <form v-else-if="!review.approved" class="space-y-4" @submit.prevent="approve">
            <h2 class="pl-d3">Decisão do laboratório</h2>
            <p class="ds-copy text-sm">A aprovação confirma os perfis pedidos. As amostras só serão registadas na entrega física.</p>
            <div v-if="awaitingCorrection" class="border-l-2 border-[var(--pl-accent)] pl-3 text-sm">
              <strong>Correcção solicitada</strong>
              <p v-if="feedback" class="mt-1 whitespace-pre-wrap wrap-anywhere">{{ feedback.body }}</p>
              <p class="ds-copy mt-2">Aguarde a actualização ou confirme os dados com o cliente na conversa.</p>
            </div>
            <label v-if="needsConfirmation" class="flex items-start gap-3 text-sm">
              <CheckboxInput v-model="approval.confirm_changes" class="ds-checkbox mt-1" />
              {{ awaitingCorrection ? 'Confirmei com o cliente que os dados actuais estão correctos.' : ticket.previous_scope ? 'Confirmei com o cliente as alterações ao pedido.' : 'Confirmei com o cliente a correspondência do produto e dos perfis.' }}
            </label>
            <button type="submit" class="ds-button ds-button-primary w-full" :disabled="submitting || (needsConfirmation && !approval.confirm_changes)">
              {{ approval.processing ? 'A aprovar…' : 'Aprovar pedido' }}<Check aria-hidden="true" />
            </button>
          </form>
          <form v-else class="space-y-4" @submit.prevent="receive">
            <h2 class="pl-d3">Recepção física</h2>
            <details v-if="ticket.rows.length > 10 && receipt.rows.length" class="text-sm">
              <summary class="ds-link cursor-pointer py-2">Conferir selecção ({{ receipt.rows.length }})</summary>
              <ol class="max-h-60 divide-y divide-[var(--pl-line)] overflow-y-auto">
                <li v-for="index in receipt.rows" :key="index" class="py-2 wrap-anywhere">
                  {{ index + 1 }}. {{ [ticket.rows[index].sample_name, ticket.rows[index].lot].filter(Boolean).join(' · ') || scope.product_name }}
                </li>
              </ol>
            </details>
            <ReceiptFields :receipt="receipt" :sample-types="sampleTypes" :busy="submitting" />
            <label class="flex items-start gap-3 text-sm font-medium">
              <CheckboxInput v-model="receipt.received" class="ds-checkbox mt-1" :disabled="!receipt.rows.length || submitting" />
              Confirmo a recepção física das amostras seleccionadas.
            </label>
            <button type="submit" class="ds-button ds-button-primary w-full" :disabled="!ready || submitting">
              {{ receipt.processing ? 'A registar…' : 'Registar recepção (' + receipt.rows.length + ')' }}
            </button>
          </form>
          <button v-if="correctionRevision && !asking" class="ds-button ds-button-secondary w-full" type="button" :disabled="submitting" @click="askForCorrection()">
            Pedir correcção<MessagesSquare aria-hidden="true" />
          </button>
        </section>
        <section v-if="entries.length" class="pl-panel p-5 sm:p-6">
          <h2 class="pl-d3">Registos emitidos</h2>
          <div v-for="entry in entries" :key="entry.id" class="mt-4 border-t border-[var(--pl-line)] pt-3 text-sm wrap-anywhere">
            <strong class="pl-num">{{ entry.code }}</strong><p>{{ entry.name }}</p>
            <p class="pl-muted text-xs">{{ formatDate(entry.received_at, true) }}</p>
          </div>
        </section>
      </aside>
    </div>
  </div>
</template>
