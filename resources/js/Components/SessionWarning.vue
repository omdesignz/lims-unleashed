<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { Dialog, DialogPanel, DialogTitle } from '@headlessui/vue'
import { http, router, usePage } from '@inertiajs/vue3'
import { Clock3, ExternalLink } from '@lucide/vue'

const props = defineProps({ portal: Boolean })
const page = usePage()
const english = computed(() => page.props.language === 'en')
const busy = ref(false)
const visible = ref(false)
const seconds = ref(0)
const problem = ref('')
const needsLogin = ref(false)
const locked = computed(() => seconds.value === 0 || needsLogin.value)
let warningSeconds
let expiresAt = 0
let dismissed = false
let timer
let unsubscribe
let request

// Only a server visit or an explicit confirmation establishes a fresh deadline.
// Compare timestamps after sleep and backgrounding instead of counting ticks.
function checkDeadline() {
  clearTimeout(timer)
  if (!expiresAt) return
  seconds.value = Math.max(0, Math.ceil((expiresAt - Date.now()) / 1000))
  visible.value = locked.value || (!dismissed && seconds.value <= warningSeconds)
  if (!seconds.value) return
  const delay = seconds.value > warningSeconds ? seconds.value - warningSeconds : dismissed ? seconds.value : 1
  timer = setTimeout(checkDeadline, Math.min(delay * 1000, 2147483647))
}

function resetDeadline() {
  request?.abort()
  request = null
  busy.value = false
  problem.value = ''
  dismissed = false
  needsLogin.value = false
  const auth = page.props.auth
  visible.value = false
  warningSeconds = Math.min(60, Math.ceil(auth?.session_lifetime / 4))
  expiresAt = auth?.user?.id && auth.session_lifetime > 0 ? Date.now() + auth.session_lifetime * 1000 : 0
  checkDeadline()
}

function dismiss() {
  if (busy.value || locked.value) return
  dismissed = true
  checkDeadline()
}

function confirmSession() {
  if (busy.value) return
  busy.value = true
  problem.value = ''
  request = new AbortController()
  const { signal } = request
  http.getClient().request({
    method: 'post',
    url: route(props.portal ? 'portal.session.renew' : 'session.renew'),
    headers: { Accept: 'application/json' },
    data: { account_id: page.props.auth.user.id, lab_id: page.props.laboratory?.active_lab?.id ?? null },
    signal,
  }).then(response => response.status, error => error.response?.status).then(status => {
    if (signal.aborted) return
    busy.value = false
    request = null
    if (status === 204) {
      resetDeadline()
      return
    }
    needsLogin.value ||= [401, 403, 409, 419].includes(status)
    problem.value = status === 409 ? 'account' : [401, 403, 419].includes(status) ? 'expired' : 'connection'
  })
}

onMounted(() => {
  resetDeadline()
  unsubscribe = router.on('success', resetDeadline)
  document.addEventListener('visibilitychange', checkDeadline)
  window.addEventListener('pageshow', checkDeadline)
})

onUnmounted(() => {
  clearTimeout(timer)
  request?.abort()
  unsubscribe?.()
  document.removeEventListener('visibilitychange', checkDeadline)
  window.removeEventListener('pageshow', checkDeadline)
})
</script>

<template>
  <Dialog :open="visible" class="fixed inset-0 z-[100]" @close="dismiss">
    <div class="grid h-full overflow-y-auto p-4 sm:items-center" :class="locked ? 'items-center bg-[var(--pl-layer)]' : 'items-end ds-modal-backdrop'">
      <DialogPanel class="ds-modal-panel mx-auto w-full max-w-lg">
        <div class="grid gap-4 p-6">
          <div class="flex items-center gap-3">
            <Clock3 class="size-5 shrink-0 text-[var(--pl-accent)]" aria-hidden="true" />
            <DialogTitle class="pl-d3">
              {{ locked ? (english ? 'Check your session' : 'Confirme a sessão') : (english ? 'Session ending soon' : 'A sessão está a terminar') }}
            </DialogTitle>
          </div>
          <p v-if="locked" class="ds-copy">
            {{ english ? 'Confirm this account before continuing. If necessary, sign in in another tab and return here. Unsaved changes are still on this page.' : 'Confirme a mesma conta para continuar. Se necessário, inicie sessão noutro separador e volte aqui. As alterações por guardar continuam nesta página.' }}
          </p>
          <p v-else class="ds-copy">
            {{ english ? 'Time left to renew your session without leaving this page' : 'Tempo para renovar a sessão sem sair desta página' }}
            <strong role="timer" class="ml-1 tabular-nums">{{ seconds }} s</strong>
          </p>
          <p v-if="problem" role="alert" class="ds-field-error">
            <template v-if="problem === 'account'">{{ english ? 'The account or laboratory has changed. Restore the original selection in another tab.' : 'A conta ou o laboratório mudou. Reponha a selecção original noutro separador.' }}</template>
            <template v-else-if="problem === 'expired'">{{ english ? 'Sign in again to resume.' : 'Inicie sessão de novo para retomar.' }}</template>
            <template v-else>{{ english ? 'Could not confirm your session. Check your connection.' : 'Não foi possível confirmar a sessão. Verifique a ligação.' }}</template>
          </p>
          <a v-if="locked" :href="route(portal ? 'portal.login' : 'login')" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 items-center gap-2 text-sm font-semibold text-[var(--pl-accent-text)]">
            {{ english ? 'Open sign-in in another tab' : 'Abrir sessão noutro separador' }} <ExternalLink class="size-4" aria-hidden="true" />
          </a>
          <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
            <button v-if="!locked" type="button" class="ds-button ds-button-ghost" :disabled="busy" @click="dismiss">{{ english ? 'Later' : 'Mais tarde' }}</button>
            <button type="button" class="ds-button ds-button-primary" :disabled="busy" :aria-busy="busy" @click="confirmSession">
              {{ busy ? (english ? 'Checking…' : 'A confirmar…') : locked ? (english ? 'Confirm session' : 'Confirmar sessão') : (english ? 'Renew session' : 'Renovar sessão') }}
            </button>
          </div>
        </div>
      </DialogPanel>
    </div>
  </Dialog>
</template>
