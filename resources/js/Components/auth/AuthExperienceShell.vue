<script setup>
import BrandMark from '@/Components/brand/BrandMark.vue'
import { Link, usePage } from '@inertiajs/vue3'
import { ArrowUpRight, ShieldCheck } from '@lucide/vue'
import { computed } from 'vue'

defineProps({
  title: { type: String, required: true },
  eyebrow: { type: String, default: 'Acesso seguro' },
  description: String,
  contextTitle: String,
  contextDescription: String,
  mode: { type: String, default: 'staff' },
})
const page = usePage()
const branding = computed(() => page.props.settings ?? {})
const brandLogoUrl = computed(() => branding.value.logo_url || branding.value.app_logo_url)
const brandLabName = computed(() => branding.value.lab_name || branding.value.app_name || 'LIMS')
</script>

<template>
  <div class="auth-canvas min-h-dvh" :data-theme-preset="branding.theme_preset || branding.app_theme_preset || 'corporate'">
    <header class="auth-bar">
      <Link :href="route('landing')" class="auth-brand" :aria-label="brandLabName + ' · Página inicial'">
        <BrandMark :src="brandLogoUrl" :width="76" />
        <strong>{{ brandLabName }}</strong>
      </Link>
      <Link v-if="mode !== 'recovery' && (mode === 'portal' || branding.portal_enabled !== false)" :href="mode === 'portal' ? route('login') : route('portal.login')" class="auth-portal ds-button ds-button-secondary">
        {{ mode === 'portal' ? 'Área interna' : 'Portal do cliente' }}
        <ArrowUpRight aria-hidden="true" />
      </Link>
    </header>

    <main class="auth-main">
      <section class="auth-form" aria-labelledby="auth-title">
        <header class="auth-head">
          <p class="pl-k pl-acc">{{ eyebrow }}</p>
          <h1 class="auth-title" id="auth-title">{{ title }}</h1>
          <p v-if="description" class="pl-muted">{{ description }}</p>
        </header>
        <slot />
        <div v-if="contextTitle" class="auth-note">
          <ShieldCheck aria-hidden="true" />
          <div>
            <strong>{{ contextTitle }}</strong>
            <p v-if="contextDescription">{{ contextDescription }}</p>
          </div>
        </div>
      </section>
      <aside class="auth-visual" aria-label="Laboratório">
        <img src="/images/lims-laboratory-hero.webp" alt="" width="1672" height="941" />
        <div>
          <p class="pl-k">{{ brandLabName }}</p>
          <p>{{ branding.app_slogan || 'Da recepção da amostra ao certificado.' }}</p>
        </div>
      </aside>
    </main>
  </div>
</template>
