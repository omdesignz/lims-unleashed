<script setup>
import AuthExperienceShell from '@/Components/auth/AuthExperienceShell.vue'
import { Head, Link, useForm, usePage } from '@inertiajs/vue3'
import { CheckCircle2, LogOut, Mail } from '@lucide/vue'
import { nextTick } from 'vue'

const props = defineProps({ portal: Boolean, status: String })
const page = usePage()
const form = useForm({})

function resend() {
  if (form.processing) return
  form.clearErrors()
  const interrupt = message => {
    form.setError('request', message)
    return false
  }
  form.post(props.portal ? route('portal.verification.send') : route('verification.send'), {
    onNetworkError: () => interrupt('Ligação interrompida. Verifique a rede antes de continuar.'),
    onHttpException: ({ status }) => interrupt(status === 429
      ? 'Aguarde um minuto antes de pedir outra ligação.' : 'Não foi possível enviar a ligação. Volte a iniciar sessão.'),
    onFinish: async () => {
      await nextTick()
      document.getElementById('verification-status')?.focus()
    },
  })
}
</script>

<template>
  <AuthExperienceShell
    :mode="portal ? 'portal' : 'staff'" :eyebrow="portal ? 'Portal do cliente' : 'Área interna'"
    title="Confirme o seu endereço"
    context-title="Ainda não recebeu a mensagem?"
    context-description="Verifique a pasta de correio indesejado. Se o endereço estiver incorrecto, contacte o administrador do laboratório."
  >
    <Head title="Verificar correio electrónico" />
    <form class="space-y-4" :aria-busy="form.processing" @submit.prevent="resend">
      <p class="pl-muted">
        Abra a ligação enviada para o endereço
        <strong class="mt-1 block wrap-anywhere">{{ page.props.auth.user.email }}</strong>
      </p>
      <p v-if="form.hasErrors" id="verification-status" tabindex="-1" role="alert" class="pl-banner pl-banner-bad">
        {{ form.errors.request || Object.values(form.errors)[0] }}
      </p>
      <p v-else-if="status === 'verification-link-sent'" id="verification-status" tabindex="-1" role="status" class="pl-banner pl-banner-ok">
        <CheckCircle2 aria-hidden="true" class="size-5 shrink-0" />
        Enviámos uma nova ligação de verificação.
      </p>
      <button class="ds-button ds-button-primary w-full" :disabled="form.processing" type="submit">
        <Mail aria-hidden="true" />
        {{ form.processing ? 'A enviar…' : 'Reenviar ligação' }}
      </button>
      <Link
        :href="portal ? route('portal.logout') : route('logout')" method="post" as="button"
        type="button" class="ds-button ds-button-ghost w-full"
      >
        <LogOut aria-hidden="true" />
        Terminar sessão
      </Link>
    </form>
  </AuthExperienceShell>
</template>
