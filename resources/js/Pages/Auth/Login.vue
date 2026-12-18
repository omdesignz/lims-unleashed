<script setup>
import AuthExperienceShell from '@/Components/auth/AuthExperienceShell.vue'
import LoginForm from '@/Components/auth/LoginForm.vue'
import EmptyLayout from '@/Shared/EmptyLayout.vue'
import { Head, usePage } from '@inertiajs/vue3'
import { computed } from 'vue'

defineOptions({ layout: EmptyLayout })
defineProps({ status: String })

const page = usePage()
const brandLoginHeadline = computed(() => page.props.settings?.login_headline || 'Entrar no laboratório')
const brandLoginSubheadline = computed(() => page.props.settings?.login_subheadline || 'Use a sua conta de trabalho para aceder ao laboratório.')
const socialProviders = computed(() => page.props.socialAuth?.providers ?? [])
</script>

<template>
  <AuthExperienceShell
    :title="brandLoginHeadline" eyebrow="Área interna" :description="brandLoginSubheadline"
    context-title="Acesso individual" context-description="Utilize a sua própria conta para que cada decisão fique associada ao responsável."
  >
    <Head title="Início de sessão" />
    <LoginForm :status="status" />
    <div v-if="socialProviders.length" class="mt-6 grid gap-2 border-t border-[var(--pl-line)] pt-5">
      <a v-for="provider in socialProviders" :key="provider.service" :href="route('auth.redirect', provider.service)" class="ds-button ds-button-secondary w-full">
        Entrar com {{ provider.label }}
      </a>
    </div>
  </AuthExperienceShell>
</template>
