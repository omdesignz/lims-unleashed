<script setup>
import { computed, ref, watch } from 'vue'
import { Head, Link, router, useForm, useHttp } from '@inertiajs/vue3'
import { ArrowRight, ArrowUpRight, Inbox, Mail, MailPlus, Plus, TrendingUp } from '@lucide/vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import { useConfirmation } from '@/Composables/useConfirmation'
import FormPanel from '@/Components/plano/FormPanel.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import PlanoChart from '@/Components/plano/PlanoChart.vue'
import Pagination from '@/Components/pagination.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import { counted, formatDate } from '@/Utils/presentation.mjs'
import { displayScore, stages, subjects } from '@/Support/satisfaction.mjs'
import SatisfactionTrends from './SatisfactionTrends.vue'

defineOptions({ layout: Layout })
const props = defineProps({
  ratings: { type: Object, default: null }, filters: { type: [Object, Array], required: true },
  satisfaction: { type: Object, default: null }, stats: { type: Object, required: true },
  queues: { type: Object, required: true }, today: { type: String, required: true },
  eligible: { type: Object, default: null },
  canInvite: Boolean, canSetTarget: Boolean, invitations: { type: Array, required: true },
  invitePages: { type: Object, default: null }, subjectTypes: { type: Array, required: true },
  objectives: { type: Array, required: true },
})
const { decision, confirm } = useConfirmation()
const inviting = ref(false)
const filtersOpen = ref(false)
const tabs = [
  { key: 'responses', label: 'Respostas', icon: Inbox },
  { key: 'trends', label: 'Tendências', icon: TrendingUp },
  { key: 'invitations', label: 'Convites', icon: Mail },
  ...(props.canInvite && props.subjectTypes.includes('customer_request') ? [{ key: 'eligible', label: 'Por convidar', icon: MailPlus }] : []),
]
const scopes = {
  all: 'Todos os clientes', pending: 'Por acompanhar', mine: 'A meu cargo', open: 'Por atribuir',
  overdue: 'Em atraso', waiting: 'Aguardam cliente', accepted: 'Cliente confirmou', escalated: 'Com reclamação',
  low: 'Pontuação baixa', low_pending: 'Notas baixas por acompanhar', low_closed: 'Notas baixas encerradas', low_overdue: 'Notas baixas em atraso',
  requested: 'Pediram resposta', linked: 'Reclamações associadas', unsatisfied: 'Abaixo do critério', recheck: 'Rever encerramento', closed: 'Encerradas', internal: 'Avaliações internas',
}
const tab = computed(() => props.filters.tab || 'responses')
const scope = computed(() => props.filters.scope || 'all')
const cells = computed(() => [
  { key: 'all', label: 'Do portal', value: props.stats.portal },
  { key: 'low', label: 'Pontuação baixa', value: props.queues.low },
  { key: 'pending', label: 'Por acompanhar', value: props.queues.pending },
  { key: 'open', label: 'Por atribuir', value: props.queues.open },
  { key: 'overdue', label: 'Em atraso', value: props.queues.overdue, tone: 'bad' },
  ...(props.queues.recheck ? [{ key: 'recheck', label: 'Rever encerramento', value: props.queues.recheck, tone: 'bad' }] : []),
])
const series = computed(() => [
  { name: 'Satisfeitos', tone: 'ok', data: props.satisfaction.trend.map(row => row.satisfied) },
  { name: 'Intermédios', tone: 'neutral', data: props.satisfaction.trend.map(row => row.total - row.satisfied - row.low) },
  { name: 'Pontuação baixa', tone: 'bad', data: props.satisfaction.trend.map(row => row.low) },
])
const lede = computed(() => {
  if (tab.value === 'trends') return 'Compare as avaliações do portal, identifique os critérios com notas baixas e acompanhe as metas de qualidade.'
  if (tab.value === 'eligible') return 'Convide os clientes a avaliar um pedido concluído. A conta e o serviço já estão identificados.'
  if (tab.value === 'invitations') return 'Consulte os convites enviados, confirme as respostas ou revogue um convite pendente.'
  return props.queues.pending
    ? counted(props.queues.pending, 'avaliação por acompanhar', 'avaliações por acompanhar') + '. Comece pelos prazos vencidos e pelas avaliações sem responsável.'
    : 'Acompanhe as respostas dos clientes e descubra quais os aspectos do serviço que precisam de atenção.'
})
const search = ref(props.filters.search || '')
const type = ref(props.filters.type || '')
const start = ref(props.filters.start_date || (tab.value === 'trends' ? props.satisfaction.from : ''))
const end = ref(props.filters.end_date || (tab.value === 'trends' ? props.satisfaction.to : ''))
const status = ref(props.filters.invitation_status || '')
const selectedScope = ref(scope.value)
const error = ref('')
const invitationStates = { pending: 'Pendentes', completed: 'Respondidos', revoked: 'Revogados', expired: 'Expirados' }
const filtered = computed(() => props.filters.start_date || props.filters.type || props.filters.search || props.filters.criterion || props.filters.invitation_status || scope.value !== 'all')
const state = row => stages[row.outdated ? 'recheck' : row.status]
const late = row => row.due_on && row.due_on < props.today

function go(params) {
  router.get(route('ratings.index'), params, {
    preserveScroll: true, preserveState: 'errors',
    onError: errors => { error.value = Object.values(errors)[0] },
  })
}
function switchTab(key) {
  if (key === tab.value) return
  go(key === 'eligible' ? { tab: key } : { tab: key, type: props.filters.type, start_date: props.filters.start_date, end_date: props.filters.end_date })
}
function apply() {
  error.value = ''
  if (tab.value === 'eligible') return go({ tab: tab.value, search: search.value || undefined })
  if (Boolean(start.value) !== Boolean(end.value) || (start.value && end.value < start.value)) {
    error.value = 'Indique o início e o fim do período por ordem cronológica.'
    return
  }
  go({
    tab: tab.value, start_date: start.value || undefined, end_date: end.value || undefined,
    type: selectedScope.value === 'internal' ? undefined : type.value || undefined,
    ...(tab.value === 'responses' && { scope: selectedScope.value, search: search.value || undefined }),
    ...(props.filters.criterion && selectedScope.value === 'low' && type.value === props.filters.type
      && { criterion: props.filters.criterion, criterion_label: props.filters.criterion_label }),
    ...(tab.value === 'invitations' && { invitation_status: status.value || undefined }),
  })
}

const invitationForm = useForm({ recipient_email: '', rateable_type: 'service', rateable_id: 0, return_to: 'invitations' })
const revokeForm = useForm({ return_to: 'invitations' })
const ticketForm = useForm({ return_to: 'eligible', search: props.filters.search || '' })

async function inviteTicket(ticket) {
  if (ticketForm.processing || !await confirm({
    title: 'Enviar convite de avaliação?',
    description: 'O convite para ' + ticket.reference + ' será enviado à conta de ' + ticket.site + ' e ficará disponível durante 30 dias.',
    confirm: 'Enviar convite',
  })) return
  ticketForm.post(route('ratings.requests.invite', ticket.id), {
    preserveState: 'errors', preserveScroll: true,
    onHttpException: () => { ticketForm.setError('request', 'Este pedido já não está disponível. Actualize a lista.'); return false },
    onNetworkError: () => { ticketForm.setError('request', 'Ligação interrompida. Confirme o estado em Convites.'); return false },
  })
}

function issueInvitation() {
  if (invitationForm.processing) return
  invitationForm.post(route('ratings.invitations.store'), {
    preserveState: 'errors', onSuccess: () => invitationForm.reset(),
    onHttpException: () => { invitationForm.setError('request', 'Confirme se o serviço e a conta ainda estão disponíveis.'); return false },
    onNetworkError: () => { invitationForm.setError('request', 'Ligação interrompida. Confirme se o convite foi enviado antes de repetir.'); return false },
  })
}

async function revokeInvitation(invitation) {
  if (revokeForm.processing || !await confirm({
    title: 'Revogar convite?', description: 'O destinatário deixará de poder responder.', confirm: 'Revogar convite', variant: 'danger',
  })) return
  revokeForm.post(route('ratings.invitations.revoke', { invitation: invitation.invitation }), {
    preserveState: 'errors',
    onHttpException: () => { revokeForm.setError('request', 'Confirme se o convite ainda está pendente.'); return false },
    onNetworkError: () => { revokeForm.setError('request', 'Ligação interrompida. Actualize a lista antes de repetir.'); return false },
  })
}

function invitationStatus(status) {
  return { pending: 'Pendente', completed: 'Respondido', expired: 'Expirado', revoked: 'Revogado' }[status] || status
}

const subjectQuery = useHttp({ email: '', type: '', search: '' })
const choices = ref(null)
const loadError = ref('')
const specific = computed(() => invitationForm.rateable_type !== 'service')
watch(() => [invitationForm.recipient_email, invitationForm.rateable_type], () => {
  invitationForm.rateable_id = specific.value ? '' : 0
  choices.value = null
  loadError.value = ''
  subjectQuery.reset()
  invitationForm.clearErrors()
})
watch(() => subjectQuery.search, () => {
  if (!specific.value) return
  invitationForm.rateable_id = ''
  choices.value = null
  loadError.value = ''
})
function closeInvite() {
  inviting.value = false
  invitationForm.reset()
  invitationForm.clearErrors()
}
async function findSubjects() {
  if (subjectQuery.processing) return
  const email = invitationForm.recipient_email.trim()
  const type = invitationForm.rateable_type
  const query = subjectQuery.search
  if (!email) return invitationForm.setError('recipient_email', 'Indique primeiro o email do cliente.')
  loadError.value = ''
  invitationForm.clearErrors()
  invitationForm.rateable_id = ''
  subjectQuery.email = email
  subjectQuery.type = type
  const results = await subjectQuery.post(route('ratings.subjects')).catch(() => null)
  if (query !== subjectQuery.search || email !== invitationForm.recipient_email.trim() || type !== invitationForm.rateable_type) return
  choices.value = results
  if (!results) loadError.value = Object.values(subjectQuery.errors)[0] || 'Não foi possível consultar os registos. Tente novamente.'
  if (results?.length === 1) invitationForm.rateable_id = results[0].id
}
function sendInvitation() {
  if (specific.value && !invitationForm.rateable_id) return invitationForm.setError('rateable_id', 'Pesquise e seleccione o serviço que o cliente vai avaliar.')
  issueInvitation()
}
</script>

<template>
  <div class="pl-page min-w-0 space-y-6" data-template="queue">
    <Head title="Satisfação dos clientes" />
    <ConfirmDialog v-if="decision" v-bind="decision" />
    <PageHeader class="rating-heading" :crumbs="[{ title: 'Qualidade' }, { title: 'Satisfação dos clientes' }]" title="Satisfação dos clientes" :lede="lede">
      <template v-if="tab === 'responses' || (canInvite && tab === 'invitations')" #actions>
        <Link v-if="tab === 'responses'" :href="route('rating.create', { rateableType: 'service' })" class="ds-button ds-button-secondary">Avaliação interna</Link>
        <button v-if="canInvite" type="button" class="ds-button ds-button-primary" @click="inviting = true"><Plus aria-hidden="true" />Convidar cliente</button>
      </template>
    </PageHeader>

    <div class="pl-tabs flex-wrap" role="group" aria-label="Satisfação">
      <button v-for="item in tabs" :key="item.key" type="button" class="pl-tab" :aria-pressed="item.key === tab" @click="switchTab(item.key)">
        <component :is="item.icon" aria-hidden="true" class="hidden size-4 sm:inline" />{{ item.label }}
      </button>
    </div>
        <StateCells v-if="tab === 'responses'" :items="cells" label="Todas as avaliações do portal, sem limite de data" :model-value="tab === 'responses' && !filters.start_date && !filters.type && !filters.search ? scope : null" @update:model-value="key => go({ scope: key })" />

    <div v-if="tab === 'trends'" class="flex flex-wrap gap-x-4 gap-y-1 text-sm" role="group" aria-label="Períodos de análise">
      <button v-for="preset in satisfaction.presets" :key="preset.label" type="button" class="ds-link min-h-9 aria-pressed:underline"
        :aria-pressed="satisfaction.from === preset.from && satisfaction.to === preset.to"
        @click="go({ tab: 'trends', type: type || undefined, start_date: preset.from, end_date: preset.to })">{{ preset.label }}</button>
    </div>
    <button v-if="tab !== 'eligible'" type="button" class="rating-filter-toggle ds-link" :aria-expanded="filtersOpen" aria-controls="rating-filters" @click="filtersOpen = !filtersOpen">
      {{ filtersOpen ? 'Ocultar filtros' : filtered ? 'Ver filtros activos' : 'Filtrar avaliações' }}
    </button>
    <form id="rating-filters" class="rating-filters" :data-collapsed="!filtersOpen && tab !== 'eligible' && !error" aria-label="Filtrar avaliações" @submit.prevent="apply">
      <BaseInput v-if="tab === 'eligible'" v-model="search" label="Pesquisar pedidos concluídos" placeholder="Cliente, unidade, referência ou assunto" type="search" maxlength="150" />
      <BaseInput v-if="tab === 'responses'" v-model="search" label="Pesquisar" placeholder="Cliente, SAT ou texto" type="search" maxlength="150" />
      <BaseSelect v-if="tab === 'responses'" v-model="selectedScope" label="Mostrar">
        <option v-for="(label, value) in scopes" :key="value" :value="value">{{ label }}</option>
      </BaseSelect>
      <BaseSelect v-if="tab === 'invitations'" v-model="status" label="Estado"><option value="">Todos</option><option v-for="(label, key) in invitationStates" :key="key" :value="key">{{ label }}</option></BaseSelect>
      <BaseSelect v-if="tab !== 'eligible' && (tab !== 'responses' || selectedScope !== 'internal')" v-model="type" label="Serviço">
        <option value="">Todos os serviços</option>
        <option v-for="(label, key) in subjects" :key="key" :value="key">{{ label }}</option>
      </BaseSelect>
      <BaseInput v-if="tab !== 'eligible'" v-model="start" type="date" :label="tab === 'invitations' ? 'Emitidos de' : 'Respostas de'" :max="end || undefined" />
      <BaseInput v-if="tab !== 'eligible'" v-model="end" type="date" label="Até" :min="start || undefined" />
      <div class="flex flex-wrap gap-2">
        <button type="submit" class="ds-button ds-button-secondary">Aplicar</button>
        <button v-if="filtered" type="button" class="ds-button ds-button-ghost" @click="go({ tab })">Limpar</button>
      </div>
    </form>
    <p v-if="error" role="alert" class="ds-field-error">{{ error }}</p>

    <section v-if="tab === 'responses'" class="pl-panel min-w-0" aria-labelledby="ratings-list">
      <header class="pl-panel-head">
        <h2 id="ratings-list" class="font-semibold">{{ scopes[scope] }} · {{ ratings.total }}</h2>
        <span v-if="scope === 'internal'" class="pl-muted text-xs">Fora dos indicadores dos clientes</span>
        <span v-else-if="filters.criterion" class="pl-muted text-xs">Notas 1 ou 2 · {{ filters.criterion_label || 'Critério #' + filters.criterion }}</span>
        <span v-else-if="scope === 'low'" class="pl-muted text-xs">Pelo menos uma nota de 1 ou 2</span>
        <span v-else class="pl-muted text-xs">Seguimento por prazo</span>
      </header>
      <div v-if="ratings.data.length" class="divide-y divide-[var(--pl-line)]">
        <Link v-for="row in ratings.data" :key="row.id" :href="route('ratings.show', row.id)" class="rating-row group">
          <div class="rating-score">
            <strong class="pl-num text-xl">{{ displayScore(row.average) }}</strong>
            <span class="pl-muted text-xs"> / 5</span>
            <span v-if="row.low" class="mt-1 block text-xs font-semibold text-[var(--pl-bad)]">Mínimo {{ row.minimum }}/5</span>
          </div>
          <div class="min-w-0 wrap-anywhere">
            <p class="pl-k pl-muted mb-1">{{ row.reference }} · {{ formatDate(row.created_at) }}</p>
            <h3 class="font-semibold group-hover:underline">{{ [row.recipient, row.subject].filter(Boolean).join(' · ') }}</h3>
            <p v-if="row.low_criteria?.length" class="mt-1 text-sm font-medium text-[var(--pl-bad)]">{{ row.low_criteria.join('  /  ') }}</p>
            <p v-if="row.review" class="pl-muted mt-1 line-clamp-2 text-sm">{{ row.review }}</p>
            <span v-if="row.reply_requested" class="pl-acc mt-1 block text-xs">Pediu resposta</span>
          </div>
          <div class="rating-owner grid min-w-0 justify-items-start gap-1">
            <StatusChip v-if="scope !== 'internal'" :tone="state(row)[1]">{{ state(row)[0] }}</StatusChip>
            <span v-else class="pl-muted text-sm">Interna</span>
            <span v-if="row.owner" class="text-sm wrap-anywhere">{{ row.owner }}</span>
            <span v-if="row.due_on" class="text-xs" :class="late(row) ? 'font-semibold text-[var(--pl-bad)]' : 'pl-muted'">{{ late(row) ? 'Em atraso · ' : 'Até ' }}{{ formatDate(row.due_on) }}</span>
          </div>
          <ArrowUpRight aria-hidden="true" class="pl-acc size-4" />
        </Link>
      </div>
      <div v-else class="grid justify-items-start gap-3 p-6 text-sm">
        <strong>{{ filtered ? 'Sem avaliações para estes filtros.' : 'Ainda não há respostas no portal.' }}</strong>
        <p v-if="!filtered" class="pl-muted">Envie um convite ou abra um pedido concluído para pedir a opinião do cliente.</p>
        <button v-if="filtered" type="button" class="ds-link" @click="go({ scope: 'all' })">Mostrar todas as respostas do portal</button>
        <button v-else type="button" class="ds-link" @click="switchTab('invitations')">Consultar convites</button>
      </div>
      <Pagination v-if="ratings.total" v-bind="ratings" />
    </section>
    <SatisfactionTrends v-else-if="tab === 'trends'" :report="satisfaction" :type="filters.type" :objectives="objectives" :can-set-target="canSetTarget">
      <PlanoChart kind="column" label="Respostas por nível de satisfação" :height="260" :categories="satisfaction.trend.map(row => row.bucket)" :series="series" stacked />
    </SatisfactionTrends>
    <section v-else-if="tab === 'eligible' && eligible" class="pl-panel min-w-0" aria-labelledby="eligible-tickets">
      <header class="pl-panel-head"><h2 id="eligible-tickets" class="font-semibold">Pedidos por convidar · {{ eligible.total }}</h2></header>
      <p class="pl-muted px-5 pt-4 text-sm">Pedidos concluídos com conta verificada e sem convite anterior. Abra o pedido para conferir o serviço antes de enviar.</p>
      <p v-if="ticketForm.hasErrors" role="alert" class="ds-field-error p-5">{{ Object.values(ticketForm.errors)[0] }}</p>
      <div class="divide-y divide-[var(--pl-line)]">
        <article v-for="ticket in eligible.data" :key="ticket.id" class="flex flex-wrap items-center justify-between gap-4 p-5 text-sm">
          <div class="grid min-w-0 gap-1 wrap-anywhere">
            <p class="pl-k pl-muted">{{ ticket.reference }}<template v-if="ticket.completed"> · Concluído em {{ formatDate(ticket.completed) }}</template></p>
            <Link :href="ticket.url" class="ds-link justify-self-start">{{ ticket.title || 'Ver pedido' }} <ArrowUpRight class="inline size-4" aria-hidden="true" /></Link>
            <p>{{ ticket.customer }} · {{ ticket.site }}</p>
          </div>
          <button type="button" class="ds-button ds-button-secondary" :disabled="ticketForm.processing" @click="inviteTicket(ticket)"><MailPlus aria-hidden="true" />Convidar a avaliar</button>
        </article>
        <p v-if="!eligible.total" class="pl-muted p-5 text-sm">{{ filters.search ? 'Não há pedidos por convidar nesta pesquisa.' : 'Não há pedidos concluídos por convidar.' }}</p>
      </div>
      <nav v-if="eligible.last_page > 1" class="flex flex-wrap justify-between gap-3 border-t border-[var(--pl-line)] p-4 text-sm" aria-label="Pedidos por convidar">
        <Link v-if="eligible.prev_page_url" :href="eligible.prev_page_url" class="ds-link">Anteriores</Link>
        <span>{{ eligible.current_page }} / {{ eligible.last_page }}</span>
        <Link v-if="eligible.next_page_url" :href="eligible.next_page_url" class="ds-link">Seguintes</Link>
      </nav>
    </section>
    <section v-else class="pl-panel min-w-0" aria-labelledby="survey-invitations">
      <header class="pl-panel-head"><h2 id="survey-invitations" class="font-semibold">Convites · {{ invitePages.total }}</h2><span class="pl-muted text-xs">Validade de 30 dias</span></header>
      <p v-if="revokeForm.hasErrors" role="alert" class="ds-field-error p-4">{{ Object.values(revokeForm.errors).join(' ') }}</p>
      <div class="divide-y divide-[var(--pl-line)]">
        <article v-for="item in invitations" :key="item.invitation" class="flex flex-wrap items-center justify-between gap-4 p-5 text-sm">
          <div class="min-w-0 wrap-anywhere">
            <div class="flex flex-wrap items-center gap-3"><strong>{{ item.recipient }}</strong><StatusChip :tone="item.status === 'completed' ? 'ok' : item.status === 'pending' ? 'wait' : 'neutral'">{{ invitationStatus(item.status) }}</StatusChip></div>
            <p class="mt-2">{{ item.subject }} · {{ formatDate(item.created_at) }}</p>
            <p v-if="item.status === 'pending'" class="pl-muted mt-1">Disponível até {{ formatDate(item.expires_at, true) }}</p>
          </div>
          <Link v-if="item.response" :href="route('ratings.show', item.response)" class="ds-link">Ver resposta <ArrowRight class="inline size-4" aria-hidden="true" /></Link>
          <button v-if="canInvite && item.status === 'pending'" type="button" class="ds-button ds-button-secondary" :disabled="revokeForm.processing" @click="revokeInvitation(item)">Revogar convite</button>
        </article>
        <p v-if="!invitations.length" class="pl-muted p-5 text-sm">Não há convites para mostrar.</p>
      </div>
      <nav v-if="invitePages.previous || invitePages.next" class="flex justify-between gap-4 border-t border-[var(--pl-line)] p-4 text-sm">
        <Link v-if="invitePages.previous" :href="invitePages.previous" class="ds-link">Anteriores</Link>
        <Link v-if="invitePages.next" :href="invitePages.next" class="ds-link">Seguintes</Link>
      </nav>
    </section>

    <FormPanel v-if="inviting" :form="invitationForm" title="Convidar cliente" description="Um convite privado, válido por 30 dias. O cliente pode responder uma vez." save="Enviar convite" :general="['request']" @submit="sendInvitation" @closed="closeInvite">
      <BaseInput v-model="invitationForm.recipient_email" type="email" label="Email da conta do portal" maxlength="255" required :error="invitationForm.errors.recipient_email" />
      <BaseSelect v-model="invitationForm.rateable_type" label="Serviço a avaliar" required :error="invitationForm.errors.rateable_type">
        <option value="service">{{ subjects.service }}</option>
        <option v-for="key in subjectTypes" :key="key" :value="key">{{ subjects[key] }}</option>
      </BaseSelect>
      <template v-if="specific">
        <BaseInput v-model="subjectQuery.search" label="Referência (opcional)" placeholder="Deixe vazio para ver os mais recentes" maxlength="100" @keydown.enter.prevent="findSubjects" />
        <button type="button" class="ds-button ds-button-secondary" :disabled="subjectQuery.processing" @click="findSubjects">{{ subjectQuery.processing ? 'A consultar…' : 'Procurar nesta conta' }}</button>
        <p v-if="loadError" role="alert" class="ds-field-error">{{ loadError }}</p>
        <p v-if="choices && !choices.length" role="status" class="pl-muted text-sm">Sem registos disponíveis. Verifique a conta e a referência.</p>
        <BaseSelect v-if="choices?.length" v-model="invitationForm.rateable_id" label="Escolha o registo" required>
          <option value="">Seleccione</option><option v-for="row in choices" :key="row.id" :value="row.id">{{ row.label }}</option>
        </BaseSelect>
        <p v-if="invitationForm.errors.rateable_id" role="alert" class="ds-field-error">{{ invitationForm.errors.rateable_id }}</p>
      </template>
      <p class="pl-muted text-sm">Um convite que ainda esteja válido para o mesmo serviço não será duplicado.</p>
    </FormPanel>
  </div>
</template>

<style scoped>
.rating-filter-toggle { display: none; }
.rating-filters { display: flex; flex-wrap: wrap; align-items: end; gap: .75rem; }
.rating-filters > * { flex: 1 1 9rem; min-width: 0; }
.rating-filters > :first-child { flex-basis: 13rem; }
.rating-filters > :last-child { flex: 0 1 auto; }
.rating-row { display: grid; align-items: center; grid-template-columns: 6rem minmax(0, 1fr) minmax(11rem, 23%) 1rem; gap: 1rem; padding: 1.15rem 1.25rem; }
.rating-row:hover { background: var(--pl-layer); }
@media (max-width: 700px) {
  .rating-filter-toggle { display: inline-flex; align-items: center; min-height: 44px; margin-block: -.75rem; font-size: .875rem; }
  .rating-filters[data-collapsed="true"] { display: none; }
  .rating-row { grid-template-columns: 4.8rem minmax(0, 1fr) 1rem; gap: .65rem; padding: 1rem; }
  .rating-owner { grid-column: 2 / -1; display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
  .rating-row > svg { grid-area: 1 / 3; }
  .rating-score { align-self: start; }
}
@media (max-width: 500px) {
  .rating-heading :deep(.pl-lede) { display: none; }
  .rating-heading :deep(.pl-page-actions .ds-button) { padding-inline: .5rem; }
  .pl-tabs { display: grid; grid-auto-columns: minmax(0, 1fr); grid-auto-flow: column; }
  .pl-tab { justify-content: center; margin-bottom: 0; min-height: 44px; padding: .3rem .1rem; text-align: center; font-size: .75rem; line-height: 1.25; white-space: normal; }
}
</style>
