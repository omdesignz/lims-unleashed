<template>
  <div class="pl-page space-y-6">
    <PageHeader title="Caixa de notificações" lede="Alertas de trabalho, decisões pendentes e actualizações do laboratório.">
      <template #actions>
        <button
          type="button"
          class="ds-button ds-button-primary shrink-0"
          :disabled="unreadNotificationCount === 0 || !!notificationChange"
          @click="changeNotifications(route('notifications.read-all'))"
        >
          <ArrowPathIcon v-if="notificationChange === route('notifications.read-all')" class="h-4 w-4 animate-spin" />
          <CheckIcon v-else class="h-4 w-4" />
          Marcar todas como lidas
        </button>
      </template>
    </PageHeader>

    <dl class="grid grid-cols-3 divide-x divide-[var(--pl-line)] border border-[var(--pl-line)]" aria-label="Resumo da caixa">
      <div class="grid min-w-0 gap-2 p-3 sm:px-4">
        <dt class="pl-k pl-muted">Total</dt>
        <dd class="pl-cell-value">{{ totalNotifications }}</dd>
      </div>
      <div class="grid min-w-0 gap-2 p-3 sm:px-4">
        <dt class="pl-k pl-muted">Por ler</dt>
        <dd class="pl-cell-value" :class="{ 'text-[var(--pl-accent-text)]': unreadNotificationCount }">{{ unreadNotificationCount }}</dd>
      </div>
      <div class="grid min-w-0 gap-2 p-3 sm:px-4">
        <dt class="pl-k pl-muted">Lidas</dt>
        <dd class="pl-cell-value">{{ totalRead }}</dd>
      </div>
    </dl>

    <div class="grid min-w-0 gap-6 lg:grid-cols-[minmax(0,1fr)_17rem]">
      <div class="min-w-0 space-y-4">
        <section class="ds-command-surface overflow-hidden">
          <div class="border-b border-[var(--ds-border)] p-4 sm:p-5">
            <p v-if="pagination.last_page > 1" class="pl-k pl-muted mb-3">Filtrar nesta página</p>
            <div class="flex flex-wrap items-center justify-between gap-3">
              <div class="grid w-full min-w-0 grid-cols-6 gap-1 sm:flex sm:w-auto sm:flex-wrap" role="group" aria-label="Filtrar notificações nesta página">
                <button
                  v-for="filter in filters"
                  :key="filter.id"
                  type="button"
                  class="inline-flex min-h-10 items-center justify-center gap-1 px-1 text-xs font-bold sm:gap-2 sm:px-3"
                  :class="[
                    ['today', 'important'].includes(filter.id) ? 'col-span-3' : 'col-span-2',
                    activeFilter === filter.id ? 'bg-[var(--pl-accent)] text-[var(--pl-accent-ink)]' : 'text-[var(--pl-muted)] hover:bg-[var(--pl-layer)] hover:text-[var(--pl-fg)]',
                  ]"
                  :aria-pressed="activeFilter === filter.id"
                  @click="activeFilter = filter.id"
                >
                  <component :is="filter.icon" class="hidden h-4 w-4 sm:block" aria-hidden="true" />
                  {{ filter.label }}
                  <span class="min-w-5 px-1 py-1 tabular-nums" :class="{ 'bg-[var(--pl-layer)]': activeFilter !== filter.id }">
                    {{ filter.count }}
                  </span>
                </button>
              </div>

              <label class="relative block min-w-0 flex-[1_1_16rem]">
                <span class="sr-only">Pesquisar notificações</span>
                <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--ds-text-soft)]" />
                <BaseInput
                  v-model="searchQuery"
                  type="search"
                  class="ds-field h-10 pl-10"
                  :placeholder="pagination.last_page > 1 ? 'Pesquisar nesta página' : 'Título, mensagem ou remetente'" />
              </label>
            </div>
          </div>

          <div v-if="filteredNotifications.length" class="divide-y divide-[var(--ds-border)]">
            <article
              v-for="notification in filteredNotifications"
              :key="notification.id"
              class="group relative grid gap-3 px-4 py-4 transition-colors hover:bg-[var(--ds-panel-subtle)] sm:grid-cols-[auto_minmax(0,1fr)_auto] sm:items-start sm:px-5"
              :class="!notification.read_at ? 'bg-[rgb(var(--primary-50-rgb)/0.42)] dark:bg-[rgb(var(--primary-400-rgb)/0.06)]' : ''"
            >
              <div
                class="hidden h-9 w-9 shrink-0 place-items-center border sm:grid"
                :class="notificationType(notification).iconClass"
              >
                <component :is="notificationType(notification).icon" class="h-4.5 w-4.5" />
              </div>

              <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                  <h2 class="min-w-0 text-sm font-bold wrap-anywhere text-[var(--ds-text)]">
                    {{ notificationTitle(notification) }}
                  </h2>
                  <span v-if="!notification.read_at" class="inline-flex items-center gap-1 text-xs font-bold uppercase text-amber-700 dark:text-amber-300">
                    <span class="h-1.5 w-1.5 rounded-full bg-amber-500" />
                    Nova
                  </span>
                  <span class="rounded-md border px-2 py-1 text-xs font-bold uppercase" :class="notificationType(notification).badgeClass">
                    {{ notificationType(notification).label }}
                  </span>
                </div>
                <p class="mt-1 text-sm leading-6 wrap-anywhere whitespace-pre-line text-[var(--ds-text-muted)]">
                  {{ notificationMessage(notification) }}
                </p>
                <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs font-semibold text-[var(--ds-text-soft)]">
                  <span class="inline-flex items-center gap-2">
                    <ClockIcon class="h-3.5 w-3.5" />
                    <time :datetime="notification.created_at">{{ formatRelativeTime(notification.created_at) }}</time>
                  </span>
                  <span v-if="notificationSender(notification)" class="inline-flex min-w-0 items-center gap-2">
                    <UserIcon class="h-3.5 w-3.5 shrink-0" />
                    <span class="truncate">{{ notificationSender(notification) }}</span>
                  </span>
                </div>
              </div>

              <div class="flex items-center gap-1 sm:justify-self-end">
                <button
                  v-if="notificationTarget(notification.data)"
                  type="button"
                  class="ds-icon-button"
                  :title="notificationTargetLabel(notification)"
                  :disabled="!!notificationChange"
                  @click="openNotificationTarget(notification)"
                >
                  <ArrowTopRightOnSquareIcon class="h-4 w-4" />
                </button>
                <button
                  type="button"
                  class="ds-icon-button"
                  :title="notification.read_at ? 'Marcar como não lida' : 'Marcar como lida'"
                  :disabled="!!notificationChange"
                  @click="changeNotifications(route(notification.read_at ? 'notifications.unread' : 'notifications.read', notification.id), { id: notification.id })"
                >
                  <ArrowPathIcon v-if="notificationChange === notification.id" class="h-4 w-4 animate-spin" />
                  <EnvelopeIcon v-else-if="notification.read_at" class="h-4 w-4" />
                  <EnvelopeOpenIcon v-else class="h-4 w-4" />
                </button>
                <button
                  type="button"
                  class="ds-icon-button hover:!text-red-600"
                  title="Apagar notificação"
                  :disabled="!!notificationChange"
                  @click="requestConfirmation('delete', notification)"
                >
                  <TrashIcon class="h-4 w-4" />
                </button>
              </div>
            </article>
          </div>

          <div v-else class="p-5 sm:p-8">
            <div class="ds-empty-state grid min-h-52 place-items-center px-6 py-10 text-center">
              <div>
                <BellSlashIcon class="mx-auto h-8 w-8 text-[var(--ds-text-soft)]" />
                <h2 class="ds-heading mt-3 text-base">{{ emptyStateTitle }}</h2>
                <p class="ds-copy mt-1 text-sm">{{ emptyStateDescription }}</p>
                <button
                  v-if="activeFilter !== 'all' || searchQuery"
                  type="button"
                  class="ds-button ds-button-secondary mt-4"
                  @click="resetFilters"
                >
                  Repor filtros
                </button>
              </div>
            </div>
          </div>
        </section>

        <Pagination v-if="pagination.last_page > 1" v-bind="pagination" />
      </div>

      <aside class="space-y-4">
        <section class="ds-command-surface overflow-hidden">
          <div class="border-b border-[var(--ds-border)] px-4 py-3">
            <h2 class="ds-heading text-sm">Composição da página</h2>
            <p class="mt-1 text-xs font-medium text-[var(--ds-text-soft)]">Distribuição por severidade.</p>
          </div>
          <dl v-if="notificationTypes.length" class="divide-y divide-[var(--ds-border)]">
            <div v-for="type in notificationTypes" :key="type.id" class="flex items-center justify-between gap-3 px-4 py-3">
              <dt class="flex min-w-0 items-center gap-2 text-xs font-semibold text-[var(--ds-text-muted)]">
                <span class="h-2 w-2 shrink-0 rounded-full" :class="type.dotClass" />
                <span class="truncate">{{ type.label }}</span>
              </dt>
              <dd class="text-sm font-bold tabular-nums text-[var(--ds-text)]">{{ type.count }}</dd>
            </div>
          </dl>
          <p v-else class="px-4 py-5 text-xs font-medium text-[var(--ds-text-soft)]">Sem notificações nesta página.</p>
        </section>

        <section class="ds-command-surface p-4">
          <p class="ds-kicker">Gestão</p>
          <h2 class="ds-heading mt-2 text-sm">Limpar notificações</h2>
          <p class="ds-copy mt-1 text-xs">Estas acções aplicam-se a todas as páginas da caixa.</p>
          <div class="mt-4 grid gap-2">
            <button
              type="button"
              class="ds-button ds-button-secondary w-full justify-start"
              :disabled="totalRead === 0 || !!notificationChange"
              @click="requestConfirmation('clearRead')"
            >
              <ArchiveBoxXMarkIcon class="h-4 w-4" />
              Limpar notificações lidas
            </button>
            <button
              type="button"
              class="ds-button w-full justify-start border border-red-200 bg-red-50 text-red-700 hover:bg-red-100 dark:border-red-500/20 dark:bg-red-500/10 dark:text-red-300"
              :disabled="totalNotifications === 0 || !!notificationChange"
              @click="requestConfirmation('clearAll')"
            >
              <TrashIcon class="h-4 w-4" />
              Limpar toda a caixa
            </button>
          </div>
        </section>
      </aside>
    </div>

    <ConfirmDialog
      v-if="pendingConfirmation"
      :title="confirmationCopy.title"
      :description="confirmationCopy.description"
      :confirm="confirmationCopy.confirm"
      @confirmed="performConfirmedAction"
      @canceled="pendingConfirmation = null"
    />
  </div>
</template>

<script setup>
import { computed, inject, ref } from 'vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import { router } from '@inertiajs/vue3'
import {
  ArchiveX as ArchiveBoxXMarkIcon,
  RefreshCw as ArrowPathIcon,
  ExternalLink as ArrowTopRightOnSquareIcon,
  BellRing as BellAlertIcon,
  Bell as BellIcon,
  BellOff as BellSlashIcon,
  BadgeCheck as CheckBadgeIcon,
  CircleCheck as CheckCircleIcon,
  Check as CheckIcon,
  Clock as ClockIcon,
  Mail as EnvelopeIcon,
  MailOpen as EnvelopeOpenIcon,
  TriangleAlert as ExclamationTriangleIcon,
  Info as InformationCircleIcon,
  Search as MagnifyingGlassIcon,
  Trash2 as TrashIcon,
  User as UserIcon,
  CircleX as XCircleIcon,
} from '@lucide/vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import Pagination from '@/Components/pagination.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import { planoShellKey } from '@/Support/planoShell'
import { notificationTarget } from '@/lib/notificationInbox'
import { laboratoryTime, laboratoryTimeZone } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  notifications: {
    type: Array,
    default: () => [],
  },
  pagination: {
    type: Object,
    default: () => ({
      links: [],
      from: 0,
      to: 0,
      total: 0,
      current_page: 1,
      last_page: 1,
      per_page: 20,
    }),
  },
})

const { liveInbox, unreadNotificationCount, notificationChange, changeNotifications } = inject(planoShellKey)
const pagination = computed(() => liveInbox.value ?? props.pagination)
const notifications = computed(() => liveInbox.value?.data ?? props.notifications)
const activeFilter = ref('all')
const searchQuery = ref('')
const pendingConfirmation = ref(null)

const totalNotifications = computed(() => pagination.value.total ?? notifications.value.length)
const totalRead = computed(() => Math.max(0, totalNotifications.value - unreadNotificationCount.value))
const unreadCount = computed(() => notifications.value.filter((notification) => !notification.read_at).length)
const readCount = computed(() => notifications.value.filter((notification) => notification.read_at).length)
const todayCount = computed(() => {
  const today = new Date().toDateString()

  return notifications.value.filter((notification) => new Date(notification.created_at).toDateString() === today).length
})

const isImportant = ({ data }) => ['urgent', 'high'].includes(data?.priority) || data?.type === 'alert'
const importantCount = computed(() => notifications.value.filter(isImportant).length)

const filters = computed(() => [
  { id: 'all', label: 'Todas', icon: BellIcon, count: notifications.value.length },
  { id: 'unread', label: 'Por ler', icon: BellAlertIcon, count: unreadCount.value },
  { id: 'read', label: 'Lidas', icon: CheckCircleIcon, count: readCount.value },
  { id: 'today', label: 'Hoje', icon: ClockIcon, count: todayCount.value },
  { id: 'important', label: 'Críticas', icon: ExclamationTriangleIcon, count: importantCount.value },
])

const filteredNotifications = computed(() => {
  let records = notifications.value

  if (activeFilter.value === 'unread') {
    records = records.filter((notification) => !notification.read_at)
  } else if (activeFilter.value === 'read') {
    records = records.filter((notification) => notification.read_at)
  } else if (activeFilter.value === 'today') {
    const today = new Date().toDateString()
    records = records.filter((notification) => new Date(notification.created_at).toDateString() === today)
  } else if (activeFilter.value === 'important') {
    records = records.filter(isImportant)
  }

  const query = searchQuery.value.trim().toLocaleLowerCase('pt-PT')

  if (!query) {
    return records
  }

  return records.filter((notification) => [
    notificationTitle(notification),
    notificationMessage(notification),
    notificationSender(notification),
  ].some((value) => value.toLocaleLowerCase('pt-PT').includes(query)))
})

const notificationTypeDefinitions = {
  success: {
    label: 'Sucesso',
    icon: CheckBadgeIcon,
    iconClass: 'border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-500/20 dark:bg-emerald-500/10 dark:text-emerald-300',
    badgeClass: 'border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-500/20 dark:bg-emerald-500/10 dark:text-emerald-300',
    dotClass: 'bg-emerald-500',
  },
  error: {
    label: 'Erro',
    icon: XCircleIcon,
    iconClass: 'border-red-200 bg-red-50 text-red-700 dark:border-red-500/20 dark:bg-red-500/10 dark:text-red-300',
    badgeClass: 'border-red-200 bg-red-50 text-red-700 dark:border-red-500/20 dark:bg-red-500/10 dark:text-red-300',
    dotClass: 'bg-red-500',
  },
  warning: {
    label: 'Aviso',
    icon: ExclamationTriangleIcon,
    iconClass: 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-500/20 dark:bg-amber-500/10 dark:text-amber-300',
    badgeClass: 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-500/20 dark:bg-amber-500/10 dark:text-amber-300',
    dotClass: 'bg-amber-500',
  },
  alert: {
    label: 'Alerta',
    icon: BellAlertIcon,
    iconClass: 'border-orange-200 bg-orange-50 text-orange-700 dark:border-orange-500/20 dark:bg-orange-500/10 dark:text-orange-300',
    badgeClass: 'border-orange-200 bg-orange-50 text-orange-700 dark:border-orange-500/20 dark:bg-orange-500/10 dark:text-orange-300',
    dotClass: 'bg-orange-500',
  },
  email: {
    label: 'Mensagem',
    icon: EnvelopeIcon,
    iconClass: 'border-violet-200 bg-violet-50 text-violet-700 dark:border-violet-500/20 dark:bg-violet-500/10 dark:text-violet-300',
    badgeClass: 'border-violet-200 bg-violet-50 text-violet-700 dark:border-violet-500/20 dark:bg-violet-500/10 dark:text-violet-300',
    dotClass: 'bg-violet-500',
  },
  info: {
    label: 'Informação',
    icon: InformationCircleIcon,
    iconClass: 'border-sky-200 bg-sky-50 text-sky-700 dark:border-sky-500/20 dark:bg-sky-500/10 dark:text-sky-300',
    badgeClass: 'border-sky-200 bg-sky-50 text-sky-700 dark:border-sky-500/20 dark:bg-sky-500/10 dark:text-sky-300',
    dotClass: 'bg-sky-500',
  },
}

const notificationTypes = computed(() => {
  const counts = new Map()

  notifications.value.forEach((notification) => {
    const type = notificationTypeKey(notification)
    counts.set(type, (counts.get(type) ?? 0) + 1)
  })

  return [...counts.entries()].map(([id, count]) => ({
    id,
    count,
    ...notificationTypeDefinitions[id],
  }))
})

const emptyStateTitle = computed(() => {
  if (searchQuery.value.trim()) {
    return 'Nenhuma correspondência'
  }

  if (activeFilter.value !== 'all') {
    return 'Nenhuma notificação neste filtro'
  }

  return 'Caixa de notificações vazia'
})

const emptyStateDescription = computed(() => {
  if (searchQuery.value.trim()) {
    return 'Altere os termos da pesquisa ou reponha os filtros.'
  }

  if (activeFilter.value !== 'all') {
    return 'Seleccione outro estado para consultar os restantes registos.'
  }

  return 'Os novos alertas operacionais serão apresentados aqui.'
})

const confirmationCopy = computed(() => {
  if (pendingConfirmation.value?.action === 'delete') {
    return {
      title: 'Apagar notificação',
      description: `A notificação “${notificationTitle(pendingConfirmation.value.notification)}” será removida permanentemente.`,
      confirm: 'Apagar',
    }
  }

  if (pendingConfirmation.value?.action === 'clearRead') {
    return {
      title: 'Limpar notificações lidas',
      description: 'Todas as notificações já tratadas serão removidas da sua caixa.',
      confirm: 'Limpar lidas',
    }
  }

  return {
    title: 'Limpar toda a caixa',
    description: 'Todas as notificações, incluindo as ainda não lidas, serão removidas permanentemente.',
    confirm: 'Limpar caixa',
  }
})

function notificationTypeKey(notification) {
  const key = notification.data?.type ?? 'info'

  return notificationTypeDefinitions[key] ? key : 'info'
}

function notificationType(notification) {
  return notificationTypeDefinitions[notificationTypeKey(notification)]
}

function notificationTitle(notification) {
  return String(notification.data?.title || 'Notificação sem título')
}

function notificationMessage(notification) {
  return String(notification.data?.message || notification.data?.body || 'Sem descrição adicional.')
}

function notificationSender(notification) {
  const sender = notification.data?.sender

  if (sender && typeof sender === 'object') {
    return String(sender.name || sender.email || '')
  }

  return String(sender ?? notification.data?.sender_name ?? '')
}

function formatRelativeTime(dateString) {
  const elapsed = Math.max(0, Date.now() - laboratoryTime(dateString).getTime())
  const minutes = Math.floor(elapsed / 60000)
  const hours = Math.floor(elapsed / 3600000)
  const days = Math.floor(elapsed / 86400000)

  if (minutes < 1) return 'Agora'
  if (minutes < 60) return `Há ${minutes} min`
  if (hours < 24) return `Há ${hours} h`
  if (days === 1) return 'Ontem'
  if (days < 7) return `Há ${days} dias`

  return new Intl.DateTimeFormat('pt-PT', {
    timeZone: laboratoryTimeZone,
    day: '2-digit',
    month: 'short',
    year: 'numeric',
  }).format(laboratoryTime(dateString))
}

function notificationTargetLabel(notification) {
  if (notification.data?.action_label) return notification.data.action_label
  if (notification.data?.need_url) return 'Abrir necessidade'
  if (notification.data?.analysis_url) return 'Abrir análise'
  if (notification.data?.collection_url) return 'Abrir colheita'
  if (notification.data?.worksheet_url) return 'Abrir folha de trabalho'

  return 'Abrir registo relacionado'
}

function openNotificationTarget({ data, id, read_at }) {
  const url = notificationTarget(data)
  if (!url) return
  if (read_at) return router.visit(url)

  changeNotifications(route('notifications.read', id), { id, onSuccess: () => router.visit(url) })
}

function requestConfirmation(action, notification = null) {
  pendingConfirmation.value = { action, notification }
}

function performConfirmedAction() {
  const { action, notification } = pendingConfirmation.value
  pendingConfirmation.value = null

  if (action === 'delete') {
    changeNotifications(route('notifications.delete', notification.id), { method: 'delete', id: notification.id })
  } else if (action === 'clearRead' && totalRead.value) {
    changeNotifications(route('notifications.clear-read'), { method: 'delete' })
  } else if (action === 'clearAll' && totalNotifications.value) {
    changeNotifications(route('notifications.clear-all'), { method: 'delete' })
  }
}

function resetFilters() {
  activeFilter.value = 'all'
  searchQuery.value = ''
}
</script>
