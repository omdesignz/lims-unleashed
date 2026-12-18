<script setup>
import { Link, router, usePage } from '@inertiajs/vue3'
import { Check, CircleCheck, Copy, RefreshCw, ShieldCheck } from '@lucide/vue'
import { computed, nextTick, ref } from 'vue'
import { useClipboardFeedback } from '@/Composables/useClipboardFeedback'

const page = usePage()
const email = computed(() => page.props.auth.user.email)
const { copy, copied } = useClipboardFeedback({ success: 'Endereço copiado.' })
const checking = ref(false)
const message = ref('')

function checkAccess() {
  if (checking.value) return
  checking.value = true
  message.value = ''
  const failed = () => {
    message.value = 'Não foi possível verificar o acesso. Confirme a ligação e tente novamente.'
    return false
  }

  router.reload({
    onSuccess: async ({ props }) => {
      if (!props.laboratory.active_lab) {
        message.value = 'A sua conta ainda não está associada a um laboratório.'
        return
      }
      await nextTick()
      document.querySelector('#guide-title, .guide-invite a')?.focus()
    },
    onNetworkError: failed,
    onHttpException: failed,
    onFinish: () => { checking.value = false },
  })
}
</script>

<template>
  <section v-if="!page.props.impersonation" class="pending-lab" aria-labelledby="pending-title">
    <div class="pass" aria-hidden="true">
      <svg width="240" height="216" viewBox="0 0 240 216" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round">
        <path opacity=".24" d="M20 60h200M20 124h200M20 188h200M56 28v176M120 28v176M184 28v176" stroke-width="1" />
        <path d="M42 60h28m-14-14v28m114 114h28m-14-14v28" opacity=".55" />
        <g transform="rotate(-10 121 120)">
          <rect x="61" y="52" width="126" height="144" rx="12" fill="currentColor" stroke="none" />
          <rect x="55" y="46" width="126" height="144" rx="12" fill="var(--pl-bg)" />
          <path d="M101 63h34" stroke-width="6" stroke-linecap="round" />
          <path d="m78 0 35 61h12l32-61m-44 61 31-61" fill="var(--pl-layer)" />
          <circle cx="118" cy="98" r="14" fill="currentColor" />
          <path d="M88 136c4-28 56-28 60 0Z" fill="currentColor" />
          <path d="M80 154h76m-64 12h52" stroke-width="4" stroke-linecap="round" />
        </g>
        <circle cx="174" cy="138" r="28" fill="var(--pl-bg)" stroke-width="4" />
        <path d="M159 138h30m-15-15v30" stroke-linecap="round" stroke-width="5" />
      </svg>
    </div>
    <div class="instructions">
      <p class="verified"><CircleCheck aria-hidden="true" />Endereço verificado</p>
      <h2 id="pending-title" class="pl-d2">Acesso ao laboratório</h2>
      <p>Partilhe este endereço com o administrador da sua equipa. Em <strong>Utilizadores</strong>, o administrador deve escolher <strong>Adicionar membro</strong>.</p>
      <div class="account-address">
        <strong>{{ email }}</strong>
        <button type="button" class="ds-icon-button" title="Copiar endereço" aria-label="Copiar endereço" @click="copy(email)">
          <component :is="copied ? Check : Copy" aria-hidden="true" />
        </button>
      </div>
      <p>Depois da associação, verifique o acesso para abrir o guia do laboratório.</p>
      <div class="flex flex-wrap gap-3">
        <button type="button" class="ds-button ds-button-primary" :disabled="checking" @click="checkAccess">
          <RefreshCw aria-hidden="true" />{{ checking ? 'A verificar…' : 'Verificar acesso' }}
        </button>
        <Link :href="route('users.security')" class="ds-button ds-button-secondary"><ShieldCheck aria-hidden="true" />Segurança da conta</Link>
      </div>
      <p role="status" class="pl-muted">{{ message || 'Sem associação, nenhum dado de outros laboratórios é mostrado.' }}</p>
    </div>
  </section>
  <p v-else class="pl-banner">Regresse à sua conta para continuar o seu guia pessoal.</p>
</template>

<style scoped>
.pending-lab { display: grid; grid-template-columns: minmax(200px, 34%) minmax(0, 1fr); max-width: 60rem; border: 1px solid var(--pl-line); background: var(--pl-bg); }
.pass { display: grid; place-items: center; background: var(--pl-layer); color: var(--pl-accent-text); }
.pass svg { max-width: 100%; }
.instructions { display: grid; gap: 16px; padding: 40px 40px 20px; font-size: var(--type-lead); line-height: 1.5; }
.verified, .account-address { display: flex; gap: 8px; align-items: center; font-size: var(--type-body); font-weight: 600; }
.verified { color: var(--pl-ok); }
.verified svg { width: 20px; height: 20px; }
.account-address { padding: 4px 4px 4px 16px; border: 1px solid var(--pl-line); border-radius: 8px; justify-content: space-between; }
.account-address strong { overflow-wrap: anywhere; user-select: all; }
.account-address button { flex: none; width: 44px; height: 44px; }
[role="status"] { min-height: 24px; font-size: var(--type-body); }
@media (max-width: 900px) {
  .pending-lab { grid-template-columns: minmax(0, 1fr); }
  .pass svg { height: 120px; }
  .instructions { padding: 24px 20px 8px; }
}
@media (max-width: 520px) {
  .instructions { font-size: var(--type-body); }
  .instructions .ds-button { width: 100%; }
  [role="status"] { min-height: 44px; }
}
</style>
