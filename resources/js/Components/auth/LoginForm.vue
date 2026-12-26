<script setup>
import { Link, useForm } from '@inertiajs/vue3'
import { startAuthentication } from '@simplewebauthn/browser'
import { ArrowRight, Eye, EyeOff, Fingerprint } from '@lucide/vue'
import { computed, nextTick, ref } from 'vue'

const props = defineProps({ portal: Boolean, status: String })
const form = useForm({ email: '', password: '', remember: false })
const showPassword = ref(false)
const passkeyProcessing = ref(false)
const passkeyResponse = ref('')
const passkeyLoginForm = ref(null)
const busy = computed(() => form.processing || passkeyProcessing.value)
const csrfToken = typeof document !== 'undefined' ? document.querySelector('meta[name="csrf-token"]')?.content : ''

function submit() {
  if (busy.value) return
  form.transform(data => ({ ...data, remember: data.remember ? 'on' : '' }))
    .post(props.portal ? route('portal.login.store') : route('login.store'), {
      onFinish: () => form.reset('password'),
      onNetworkError: () => {
        form.setError('email', 'Ligação interrompida. Verifique a rede antes de voltar a entrar.')
        return false
      },
    })
}

async function loginWithPasskey() {
  if (busy.value) return
  passkeyProcessing.value = true
  form.clearErrors()
  try {
    const response = await fetch(props.portal ? route('portal.passkeys.authentication_options') : route('passkeys.authentication_options'), {
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    })
    if (!response.ok) throw new Error('Passkey unavailable')
    const assertion = await startAuthentication({ optionsJSON: await response.json() })
    passkeyResponse.value = JSON.stringify(assertion)
    await nextTick()
    passkeyLoginForm.value?.submit()
  } catch (error) {
    passkeyProcessing.value = false
    form.setError('email', error.name === 'NotAllowedError'
      ? 'A autenticação foi cancelada ou expirou.'
      : 'Não foi possível usar a chave de acesso. Pode entrar com a sua palavra-passe.')
  }
}
</script>

<template>
  <div>
    <p v-if="status" role="status" class="pl-banner pl-banner-ok mb-4">{{ status }}</p>
    <form class="space-y-5" :aria-busy="busy" @submit.prevent="submit">
      <div class="ds-field-group">
        <label for="email" class="ds-field-label">{{ portal ? 'Correio electrónico ou NIF' : $t('gestlab.pages.login.email_input_title') }}</label>
        <BaseInput
          id="email" v-model="form.email" name="email" autocomplete="username" required autofocus
          class="ds-field" :placeholder="portal ? 'Correio electrónico ou NIF' : $t('gestlab.pages.login.email_placeholder')"
          :aria-invalid="Boolean(form.errors.email)" :aria-describedby="form.errors.email ? 'email-error' : undefined"
        />
        <p v-if="form.errors.email" id="email-error" class="ds-field-error" role="alert">{{ form.errors.email }}</p>
      </div>
      <div class="ds-field-group">
        <div class="flex flex-wrap items-center justify-between gap-x-3">
          <label for="password" class="ds-field-label">{{ $t('gestlab.pages.login.password_input_title') }}</label>
          <Link :href="portal ? route('portal.password.request') : route('password.request')" class="pl-acc text-sm font-semibold hover:underline">Recuperar acesso</Link>
        </div>
        <div class="relative">
          <BaseInput
            id="password" v-model="form.password" name="password" :type="showPassword ? 'text' : 'password'"
            autocomplete="current-password" required class="ds-field pr-12" :placeholder="$t('gestlab.pages.login.password_placeholder')"
            :aria-invalid="Boolean(form.errors.password)" :aria-describedby="form.errors.password ? 'password-error' : undefined"
          />
          <button type="button" class="ds-icon-button absolute right-0 top-1/2 -translate-y-1/2" :aria-label="showPassword ? 'Ocultar palavra-passe' : 'Mostrar palavra-passe'" @click="showPassword = !showPassword">
            <component :is="showPassword ? EyeOff : Eye" aria-hidden="true" />
          </button>
        </div>
        <p v-if="form.errors.password" id="password-error" class="ds-field-error" role="alert">{{ form.errors.password }}</p>
      </div>
      <label class="flex items-center gap-3 text-sm font-medium">
        <CheckboxInput v-model="form.remember" name="remember" class="ds-checkbox" />
        <span>{{ $t('gestlab.pages.login.remember_input_title') }}</span>
      </label>
      <p v-if="$page.props.passkeyError && !passkeyProcessing" class="ds-field-error" role="alert">{{ $page.props.passkeyError }}</p>
      <p v-if="!portal && $page.props.errors?.social" class="ds-field-error" role="alert">{{ $page.props.errors.social }}</p>
      <div class="grid gap-3">
        <button type="submit" class="ds-button ds-button-primary w-full" :disabled="busy">
          {{ form.processing ? 'A iniciar sessão…' : portal ? 'Entrar no portal' : $t('gestlab.pages.login.login_button_title') }}
          <ArrowRight aria-hidden="true" />
        </button>
        <button type="button" class="ds-button ds-button-secondary w-full" :disabled="busy" @click="loginWithPasskey">
          <Fingerprint aria-hidden="true" />
          {{ passkeyProcessing ? 'A preparar a chave de acesso…' : 'Entrar com chave de acesso' }}
        </button>
      </div>
    </form>
    <form ref="passkeyLoginForm" :action="portal ? route('portal.passkeys.login') : route('passkeys.login')" method="post" hidden>
      <input type="hidden" name="_token" :value="csrfToken" />
      <input type="hidden" name="remember" :value="form.remember ? (portal ? '1' : 'on') : ''" />
      <input type="hidden" name="start_authentication_response" :value="passkeyResponse" />
    </form>
  </div>
</template>
