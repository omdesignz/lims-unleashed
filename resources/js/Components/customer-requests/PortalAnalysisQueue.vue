<script setup>
import { computed, ref, watch } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { ArrowLeft, ArrowRight, Search } from '@lucide/vue'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  queue: { type: Object, required: true },
  query: { type: Object, required: true },
})
const emit = defineEmits(['prefill'])
const search = ref(props.query.portal_search ?? '')
const busy = ref(false)
const filtered = computed(() => Boolean(props.query.portal_search || props.query.portal_stage))
const stages = [
  { id: '', label: 'Todos' },
  { id: 'review', label: 'Por aprovar' },
  { id: 'correction', label: 'Com o cliente' },
  { id: 'receipt', label: 'Por receber' },
]
watch(() => props.query.portal_search, value => { search.value = value ?? '' })

function filter(stage = props.query.portal_stage, page = 1) {
  if (busy.value) return
  const query = {}
  if (search.value.trim()) query.portal_search = search.value.trim()
  if (stage) query.portal_stage = stage
  if (page > 1) query.portal_page = page
  router.get(route('vap_samples.index'), query, {
    only: ['portalQuery', 'portalAnalysisRequests'],
    preserveState: true,
    preserveScroll: true,
    onStart: () => { busy.value = true },
    onFinish: () => { busy.value = false },
  })
}
</script>

<template>
  <section v-if="queue.total || filtered || queue.current_page > 1" class="ds-command-surface p-4 sm:p-6" aria-labelledby="portal-queue" :aria-busy="busy">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <div>
        <p class="ds-kicker">Portal do cliente</p>
        <h2 id="portal-queue" class="ds-heading mt-1 text-base">Pedidos de análises <span class="pl-muted pl-num">({{ queue.total }})</span></h2>
      </div>
      <form class="flex w-full min-w-0 items-center gap-2 sm:max-w-sm" role="search" @submit.prevent="filter()">
        <label for="portal-queue-search" class="sr-only">Pesquisar pedidos por referência, cliente, produto ou lote</label>
        <BaseInput id="portal-queue-search" v-model="search" type="search" class="ds-field min-w-0 flex-1" maxlength="255" placeholder="Referência, cliente, produto ou lote" />
        <button type="submit" class="ds-button ds-button-secondary" :disabled="busy" aria-label="Pesquisar pedidos"><Search aria-hidden="true" /></button>
      </form>
    </div>
    <div class="pl-tabs mt-3" role="group" aria-label="Estado do pedido">
      <button v-for="stage in stages" :key="stage.id" type="button" class="pl-tab" :disabled="busy"
        :aria-pressed="(query.portal_stage || '') === stage.id" @click="filter(stage.id)">{{ stage.label }}</button>
    </div>
    <div class="divide-y divide-[var(--pl-line)]">
      <article v-for="request in queue.data" :key="request.id" class="flex flex-col gap-3 py-4 last:pb-0 sm:flex-row sm:items-center sm:justify-between">
        <div class="min-w-0 text-sm wrap-anywhere">
          <p class="pl-muted text-xs"><span class="pl-num">{{ request.reference || 'REQ-' + request.id }}</span> · {{ [request.customer, request.warehouse].filter(Boolean).join(' · ') || 'Cliente por identificar' }}</p>
          <h3 class="mt-1 font-semibold">{{ request.product || request.title || 'Pedido de análises' }}</h3>
          <p class="pl-muted mt-1">{{ request.requested_profile_names.join(' · ') || 'Perfis a confirmar' }}</p>
          <p class="mt-2 text-xs">
            {{ request.remaining_sample_count }} por receber
            <span v-if="request.preferred_date"> · Data preferencial {{ formatDate(request.preferred_date) }}</span>
          </p>
        </div>
        <div class="flex shrink-0 flex-wrap gap-2 sm:flex-col">
          <Link v-if="request.can_review" :href="route('vap_samples.review', request.id)" class="ds-button ds-button-primary">
            {{ request.awaiting_correction ? 'Aguarda correcção' : request.approved_at ? 'Receber amostras' : 'Rever pedido' }}<ArrowRight aria-hidden="true" />
          </Link>
          <button v-if="!request.requires_review" type="button" class="ds-button ds-button-secondary" @click="emit('prefill', request)">Pré-preencher</button>
          <span v-else-if="!request.can_review" class="pl-muted text-xs">Confirmar conta do cliente</span>
        </div>
      </article>
    </div>
    <p v-if="!queue.data.length" class="pl-muted py-4 text-sm" role="status">Não há pedidos pendentes para esta pesquisa.</p>
    <div v-if="filtered || queue.last_page > 1 || queue.current_page > 1" class="mt-4 flex flex-wrap items-center justify-end gap-3 border-t border-[var(--pl-line)] pt-3">
      <button v-if="filtered" type="button" class="ds-link mr-auto min-h-10 text-sm" :disabled="busy" @click="search = ''; filter('')">Limpar filtros</button>
      <template v-if="queue.last_page > 1 || queue.current_page > 1">
        <span class="pl-muted text-sm" role="status">Página {{ queue.current_page }} de {{ queue.last_page }}</span>
        <button class="ds-icon-button" type="button" aria-label="Página anterior de pedidos" :disabled="busy || !queue.prev_page_url" @click="filter(query.portal_stage, queue.current_page - 1)"><ArrowLeft aria-hidden="true" /></button>
        <button class="ds-icon-button" type="button" aria-label="Página seguinte de pedidos" :disabled="busy || !queue.next_page_url" @click="filter(query.portal_stage, queue.current_page + 1)"><ArrowRight aria-hidden="true" /></button>
      </template>
    </div>
  </section>
</template>
