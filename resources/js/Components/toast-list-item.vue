<script setup>
import { router } from '@inertiajs/vue3'
import { notificationTarget } from '@/lib/notificationInbox'
import { planoShellKey } from '@/Support/planoShell'
import {
  CircleCheck as CheckCircleIcon,
  TriangleAlert as ExclamationTriangleIcon,
  Info as InformationCircleIcon,
  CircleX as XCircleIcon,
  X as XMarkIcon,
} from '@lucide/vue'
import { computed, inject, onBeforeUnmount, onMounted } from 'vue'

const props = defineProps({
  item: { type: Object, required: true },
})

const emit = defineEmits(['remove'])
const shell = inject(planoShellKey, null)
const configurations = {
  success: { icon: CheckCircleIcon, tone: 'var(--pl-ok)', label: 'Concluído' },
  error: { icon: XCircleIcon, tone: 'var(--pl-bad)', label: 'Atenção' },
  warning: { icon: ExclamationTriangleIcon, tone: 'var(--pl-warn)', label: 'Aviso' },
  info: { icon: InformationCircleIcon, tone: 'var(--pl-accent-text)', label: 'Informação' },
}

const configuration = computed(() => configurations[props.item.variant] || configurations.info)
const isPersistent = computed(() => !props.item.duration || props.item.priority === 'urgent')
const actionLabel = computed(() => props.item.action_label || props.item.actionLabel)
const actionUrl = computed(() => props.item.notificationSession
  ? notificationTarget(props.item)
  : props.item.action_url || props.item.actionUrl)

let timer
let deadline
let remaining = props.item.duration
let hovered = false
let focused = false
let displayed = false

function schedule() {
  if (!displayed && !document.hidden) {
    displayed = true
    props.item.onDisplay?.()
  }
  if (isPersistent.value) return
  if (timer) {
    clearTimeout(timer)
    timer = null
    remaining = Math.max(0, deadline - performance.now())
  }
  if (hovered || focused || document.hidden) return
  deadline = performance.now() + remaining
  timer = setTimeout(() => emit('remove'), remaining)
}

onMounted(() => {
  document.addEventListener('visibilitychange', schedule)
  schedule()
})

onBeforeUnmount(() => {
  document.removeEventListener('visibilitychange', schedule)
  clearTimeout(timer)
})

const followAction = () => {
  const url = actionUrl.value
  if (!url) return
  if (props.item.notificationSession && props.item.stored !== false) {
    const id = props.item.dedupeKey
    shell.changeNotifications(route('notifications.read', id), {
      id,
      onSuccess: () => {
        emit('remove')
        router.visit(url)
      },
    })
  } else {
    emit('remove')
    router.visit(url)
  }
}
</script>

<template>
  <div
    class="pl-toast pointer-events-auto relative max-h-[35dvh] overflow-y-auto"
    :style="{ '--c': configuration.tone }"
    :role="item.variant === 'error' || item.priority === 'urgent' ? 'alert' : 'status'"
    @pointerenter="hovered = $event.pointerType === 'mouse'; schedule()"
    @pointerleave="hovered = false; schedule()"
    @focusin="focused = true; schedule()"
    @focusout="focused = false; schedule()"
  >
    <div class="flex items-center gap-3 py-1 pl-3 pr-1">
      <component :is="configuration.icon" class="h-4 w-4 shrink-0 text-[var(--c)]" aria-hidden="true" />

      <div class="min-w-0 flex-1 py-1 wrap-anywhere">
        <p class="text-sm font-semibold leading-5 text-[var(--pl-fg)]">
          <span class="sr-only">{{ configuration.label }}: </span>{{ item.title }}
          <span v-if="item.priority === 'high' || item.priority === 'urgent'" class="ds-badge ds-badge-danger ml-2 align-middle">
            {{ item.priority === 'urgent' ? 'Urgente' : 'Prioridade alta' }}
          </span>
        </p>
        <p v-if="item.message" class="mt-1 text-sm leading-5 text-[var(--pl-muted)]">{{ item.message }}</p>

        <button v-if="actionLabel && actionUrl" type="button" class="pl-k pl-acc mt-2" :disabled="!!shell?.notificationChange.value" @click="followAction">
          {{ actionLabel }} →
        </button>
      </div>

      <button
        type="button"
        class="ds-icon-button shrink-0"
        data-toast-close
        aria-label="Fechar notificação"
        @mousedown.prevent
        @click="emit('remove', $event.currentTarget)"
      >
        <XMarkIcon class="h-4 w-4" aria-hidden="true" />
      </button>
    </div>
  </div>
</template>
