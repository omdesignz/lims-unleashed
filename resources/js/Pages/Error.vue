<script setup>
import { computed } from 'vue'
import { Head, Link, usePage } from '@inertiajs/vue3'
import { ArrowRight } from '@lucide/vue'
import AuthExperienceShell from '@/Components/auth/AuthExperienceShell.vue'
import { usePermission } from '@/Composables/usePermissions'
import EmptyLayout from '@/Shared/EmptyLayout.vue'

defineOptions({ layout: EmptyLayout })
const props = defineProps({ status: Number, copy: Object })
const page = usePage()
const { hasPermission } = usePermission()
const portal = computed(() => /^\/portal(?:[/?#]|$)/.test(page.url))
const home = computed(() => {
  if (props.status === 401) return portal.value ? 'portal.login' : 'login'
  if (portal.value) return 'portal.home'
  return page.props.auth?.user ? 'dashboard' : 'landing'
})
const replacement = computed(() => {
  if (props.status !== 410 || portal.value || !page.props.auth?.user) return
  if (page.url.startsWith('/reagent-dashboard') && hasPermission('view_inventory')) {
    return {
      route: 'vap-inventory.analytics.index', title: 'Ver indicadores de inventário',
      description: 'Os indicadores de consumo e de existências estão agora no inventário do laboratório activo.',
    }
  }
  if (page.url.startsWith('/itransactions') && hasPermission('view_itransactions')) {
    return {
      route: 'itransactions.index', title: 'Consultar movimentos',
      description: 'Os movimentos ficam preservados no histórico. Para ajustar as existências, use as opções disponíveis na ficha do artigo.',
    }
  }
})
const canGoBack = typeof window !== 'undefined' && (window.navigation?.canGoBack ??
  (window.history.length > 1 && document.referrer.startsWith(window.location.origin + '/')))
const goBack = () => window.history.back()
</script>

<template>
  <AuthExperienceShell :eyebrow="'Erro ' + status" :title="copy.title" :description="replacement?.description || copy.description" mode="recovery">
    <Head :title="copy.title" />
    <nav aria-label="Continuar" class="flex flex-wrap gap-3">
      <Link v-if="replacement" :href="route(replacement.route)" class="ds-button ds-button-primary">
        {{ replacement.title }}<ArrowRight aria-hidden="true" />
      </Link>
      <Link :href="route(home)" class="ds-button" :class="replacement ? 'ds-button-secondary' : 'ds-button-primary'">
        {{ home.endsWith('login') ? 'Iniciar sessão' : portal ? 'Voltar ao portal' : 'Ir para o início' }}
      </Link>
      <button v-if="canGoBack && !replacement" type="button" class="ds-button ds-button-secondary" @click="goBack">
        Voltar à página anterior
      </button>
    </nav>
  </AuthExperienceShell>
</template>
