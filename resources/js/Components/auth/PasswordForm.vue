<script setup>
import AuthExperienceShell from '@/Components/auth/AuthExperienceShell.vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import { ArrowLeft, CheckCircle2, Eye, EyeOff, KeyRound, Mail, ShieldCheck, UserPlus } from '@lucide/vue'
import { nextTick, ref } from 'vue'

const props = defineProps({
  portal: Boolean,
  purpose: { type: String, required: true, validator: value => ['request', 'reset', 'confirm', 'register'].includes(value) },
  token: String,
  email: String,
  status: String,
  commitment: String,
})
const requesting = props.purpose === 'request'
const resetting = props.purpose === 'reset'
const registering = props.purpose === 'register'
const choosingPassword = registering || resetting
const { title, description, fields, endpoint, button, icon } = {
  register: {
    title: 'Criar conta interna',
    description: 'Use o endereço de trabalho que o administrador vai associar ao laboratório.',
    fields: { name: '', email: '', password: '', password_confirmation: '', terms: false },
    endpoint: 'register.store', button: 'Criar conta', icon: UserPlus,
  },
  request: {
    title: 'Recuperar acesso',
    description: 'Indique o correio electrónico associado à sua conta para receber uma ligação de recuperação.',
    fields: { email: '' },
    endpoint: props.portal ? 'portal.password.email' : 'password.email', button: 'Enviar ligação', icon: Mail,
  },
  reset: {
    title: 'Definir nova palavra-passe',
    description: 'Use uma palavra-passe exclusiva para esta conta.',
    fields: { token: props.token, email: props.email || '', password: '', password_confirmation: '' },
    endpoint: props.portal ? 'portal.password.update' : 'password.update', button: 'Redefinir palavra-passe', icon: KeyRound,
  },
  confirm: {
    title: 'Confirmar identidade',
    description: 'Introduza a sua palavra-passe para continuar.',
    fields: { password: '' },
    endpoint: props.portal ? 'portal.password.confirm.store' : 'password.confirm.store', button: 'Confirmar', icon: ShieldCheck,
  },
}[props.purpose]
const sent = ref(requesting && Boolean(props.status))
const showPassword = ref(false)
const form = useForm(fields)
const action = route(endpoint)
const login = props.portal ? route('portal.login') : route('login')

function submit() {
  if (form.processing) return
  form.clearErrors()
  if (choosingPassword && form.password !== form.password_confirmation) {
    form.setError('password_confirmation', 'As palavras-passe não coincidem.')
    document.getElementById('password_confirmation')?.focus()
    return
  }

  const interrupt = message => {
    form.setError('request', message)
    return false
  }
  form.post(action, {
    onSuccess: () => {
      if (requesting) sent.value = true
    },
    onNetworkError: () => interrupt('Ligação interrompida. Verifique a rede antes de continuar.'),
    onHttpException: ({ status }) => interrupt(status === 429
      ? 'Aguarde um momento antes de tentar novamente.' : 'Não foi possível confirmar o pedido. Volte à página de início de sessão.'),
    onFinish: async () => {
      if (!requesting) {
        showPassword.value = false
        if (choosingPassword) form.reset('password', 'password_confirmation')
        else form.reset()
      }
      await nextTick()
      document.querySelector('#recovery-status, #recovery-error, #password-form [aria-invalid="true"]')?.focus()
    },
  })
}

async function changeEmail() {
  form.email = ''
  sent.value = false
  await nextTick()
  document.getElementById('email')?.focus()
}
</script>

<template>
  <AuthExperienceShell
    :mode="portal ? 'portal' : 'staff'" :picture="sent ? 'letter' : registering ? 'entrance' : 'lock'"
    :title="sent ? 'Verifique o seu correio' : title" :description="sent ? '' : description"
  >
    <Head :title="title" />
    <div v-if="sent" class="space-y-4">
      <p id="recovery-status" role="status" tabindex="-1" class="pl-banner pl-banner-ok">
        <CheckCircle2 aria-hidden="true" class="size-5 shrink-0" />
        {{ status || 'Consulte o seu correio electrónico para continuar.' }}
      </p>
      <Link :href="login" class="ds-button ds-button-primary w-full">Voltar ao início de sessão</Link>
      <button type="button" class="ds-button ds-button-ghost w-full" @click="changeEmail">Usar outro endereço</button>
    </div>
    <form v-else id="password-form" :aria-busy="form.processing" class="space-y-4" @submit.prevent="submit">
      <p v-if="form.errors.request || form.errors.token" id="recovery-error" class="pl-banner pl-banner-bad" role="alert" tabindex="-1">
        {{ form.errors.request || form.errors.token }}
      </p>
      <BaseInput
        v-if="registering" id="name" v-model="form.name" label="Nome completo" name="name" autocomplete="name"
        required maxlength="255" :readonly="form.processing" :error="form.errors.name" @input="form.clearErrors('name')"
      />
      <BaseInput
        v-if="requesting || choosingPassword" id="email" v-model="form.email" label="Correio electrónico" name="email"
        type="email" maxlength="255" autocomplete="username" autocapitalize="none" required :readonly="form.processing"
        :error="form.errors.email" @input="form.clearErrors('email')"
      />
      <BaseInput
        v-if="!requesting" id="password" v-model="form.password" name="password" :type="showPassword ? 'text' : 'password'"
        :label="resetting ? 'Nova palavra-passe' : 'Palavra-passe'" :autocomplete="choosingPassword ? 'new-password' : 'current-password'"
        :hint="choosingPassword ? 'Pelo menos 8 caracteres.' : ''" :minlength="choosingPassword ? 8 : undefined" required
        :readonly="form.processing" :error="form.errors.password" @input="form.clearErrors('password', 'password_confirmation')"
      >
        <template #trailing>
          <button type="button" class="ds-icon-button" :aria-pressed="showPassword" aria-label="Mostrar palavra-passe" @click="showPassword = !showPassword">
            <component :is="showPassword ? EyeOff : Eye" aria-hidden="true" />
          </button>
        </template>
      </BaseInput>
      <BaseInput
        v-if="choosingPassword" id="password_confirmation" v-model="form.password_confirmation" label="Confirmar palavra-passe" name="password_confirmation"
        :type="showPassword ? 'text' : 'password'" autocomplete="new-password" required :readonly="form.processing"
        :error="form.errors.password_confirmation" @input="form.clearErrors('password_confirmation')"
      />
      <div v-if="registering">
        <label class="flex items-start gap-3 text-sm leading-5" for="terms">
          <CheckboxInput id="terms" v-model="form.terms" name="terms" required :disabled="form.processing"
            :aria-invalid="Boolean(form.errors.terms)" :aria-describedby="form.errors.terms ? 'terms-error' : undefined" @change="form.clearErrors('terms')" />
          {{ commitment }}
        </label>
        <p v-if="form.errors.terms" id="terms-error" class="ds-field-error">{{ form.errors.terms }}</p>
      </div>
      <button type="submit" class="ds-button ds-button-primary w-full" :disabled="form.processing">
        <component :is="icon" aria-hidden="true" />
        {{ form.processing ? 'A enviar…' : button }}
      </button>
      <Link v-if="resetting" :href="portal ? route('portal.password.request') : route('password.request')" class="ds-button ds-button-ghost w-full">
        Pedir nova ligação
      </Link>
      <p v-else-if="registering" class="text-center pl-muted">
        Já tem conta? <Link :href="login" class="pl-acc font-semibold underline underline-offset-4">Iniciar sessão</Link>
      </p>
      <Link v-else-if="requesting" :href="login" class="ds-button ds-button-ghost w-full"><ArrowLeft aria-hidden="true" />Voltar ao início de sessão</Link>
      <Link v-else :href="portal ? route('portal.home') : route('dashboard')" class="ds-button ds-button-ghost w-full">Cancelar</Link>
    </form>
  </AuthExperienceShell>
</template>
