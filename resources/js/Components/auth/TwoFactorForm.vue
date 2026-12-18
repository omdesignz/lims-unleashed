<script setup>
import AuthExperienceShell from '@/Components/auth/AuthExperienceShell.vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import { ArrowLeft, KeyRound, ShieldCheck, Smartphone } from '@lucide/vue'
import { computed, nextTick, ref } from 'vue'

const props = defineProps({ portal: Boolean })
const recovery = ref(false)
const field = computed(() => recovery.value ? 'recovery_code' : 'code')
const form = useForm({ code: '', recovery_code: '' })

async function toggleRecovery() {
  form.reset().clearErrors()
  recovery.value = !recovery.value
  await nextTick()
  document.getElementById(field.value)?.focus()
}

function submit() {
  if (form.processing) return
  form.clearErrors()
  const interrupt = message => {
    form.setError(field.value, message)
    return false
  }
  form.post(props.portal ? route('portal.two-factor.login.store') : route('two-factor.login.store'), {
    onNetworkError: () => interrupt('Ligação interrompida. Verifique a rede antes de continuar.'),
    onHttpException: ({ status }) => interrupt(status === 429
      ? 'Aguarde um minuto antes de tentar novamente.' : 'Não foi possível validar o código. Volte a iniciar sessão.'),
    onFinish: async () => {
      form.reset()
      await nextTick()
      if (form.hasErrors) document.getElementById(field.value)?.focus()
    },
  })
}
</script>

<template>
  <AuthExperienceShell
    :mode="portal ? 'portal' : 'staff'" :eyebrow="portal ? 'Portal do cliente' : 'Área interna'"
    title="Confirme a sua identidade"
    :description="recovery
      ? 'Introduza um código de recuperação. Só pode usá-lo uma vez.'
      : 'Introduza o código de seis dígitos da aplicação de autenticação.'"
  >
    <Head title="Autenticação em dois factores" />
    <form class="space-y-4" :aria-busy="form.processing" @submit.prevent="submit">
      <BaseInput
        :key="field" :id="field" v-model="form[field]" :name="field" type="text"
        :label="recovery ? 'Código de recuperação' : 'Código de autenticação'" :error="form.errors[field]"
        :inputmode="recovery ? 'text' : 'numeric'" :maxlength="recovery ? undefined : 6" :pattern="recovery ? undefined : '[0-9]{6}'"
        autocomplete="one-time-code" autocapitalize="none" spellcheck="false" required :readonly="form.processing"
        class="text-center text-xl font-semibold tabular-nums" @input="form.clearErrors()"
      />
      <button type="submit" :disabled="form.processing" class="ds-button ds-button-primary w-full">
        <ShieldCheck aria-hidden="true" />
        {{ form.processing ? 'A validar…' : 'Validar e entrar' }}
      </button>
      <button type="button" :disabled="form.processing" class="ds-button ds-button-secondary w-full" @click="toggleRecovery">
        <component :is="recovery ? Smartphone : KeyRound" aria-hidden="true" />
        {{ recovery ? 'Usar autenticador' : 'Usar código de recuperação' }}
      </button>
      <Link :href="portal ? route('portal.login') : route('login')" class="ds-button ds-button-ghost w-full">
        <ArrowLeft aria-hidden="true" />
        Voltar ao início de sessão
      </Link>
    </form>
  </AuthExperienceShell>
</template>
