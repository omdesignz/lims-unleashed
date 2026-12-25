<script setup>
import BrandMark from '@/Components/brand/BrandMark.vue'
import WellPlate from '@/Components/brand/WellPlate.vue'
import { certificate, digits, flask, letter, lock, mix } from '@/Support/wellPlate.mjs'
import { Link, usePage } from '@inertiajs/vue3'
import { ShieldCheck } from '@lucide/vue'
import { computed, ref } from 'vue'

const props = defineProps({
  title: { type: String, required: true },
  description: String,
  contextTitle: String,
  contextDescription: String,
  mode: { type: String, default: 'staff' },
  /** What the plate draws: the entrance of the area, a lock or a letter. */
  picture: { type: String, default: 'entrance', validator: value => ['entrance', 'lock', 'letter'].includes(value) },
  /** The number of an error, drawn by the plate instead of a picture. */
  code: Number,
})
const page = usePage()
const branding = computed(() => page.props.settings ?? {})
const brandLogoUrl = computed(() => branding.value.logo_url || branding.value.app_logo_url)
const brandLabName = computed(() => branding.value.lab_name || branding.value.app_name || 'LIMS')
const areas = computed(() => props.mode === 'recovery' || (props.mode !== 'portal' && branding.value.portal_enabled === false) ? [] : [
  { mode: 'portal', label: 'Portal do cliente', route: 'portal.login' },
  { mode: 'staff', label: 'Área interna', route: 'login' },
])
const plate = ref(null)
const slogan = ref(null)

// Each area keeps the colours of its entrance on the public page.
const scene = computed(() => {
  const portal = props.mode === 'portal'
  const picture = props.code ? digits(props.code) : { entrance: portal ? certificate : flask, lock, letter }[props.picture]
  const rim = mix('var(--paper)', portal ? 28 : 22, 'transparent')
  return portal
    ? { picture, ground: 'var(--action)', liquid: 'var(--ink)', inks: { fill: 'var(--paper)', rim } }
    : { picture, ground: 'var(--ink)', liquid: 'var(--action)', inks: { fill: mix('var(--action)', 30), rim } }
})
</script>

<template>
  <div class="auth-canvas min-h-dvh" :data-theme-preset="branding.theme_preset || branding.app_theme_preset || 'corporate'">
    <header class="auth-bar">
      <Link :href="route('landing')" class="auth-brand" :aria-label="brandLabName + ' · Página inicial'">
        <BrandMark :src="brandLogoUrl" :width="76" />
        <strong>{{ brandLabName }}</strong>
      </Link>
      <nav v-if="areas.length" class="auth-areas" aria-label="Escolher a área de acesso">
        <Link v-for="area in areas" :key="area.mode" :href="route(area.route)" :aria-current="area.mode === mode ? 'true' : null">{{ area.label }}</Link>
      </nav>
    </header>

    <main class="auth-main">
      <section class="auth-form" aria-labelledby="auth-title" @input="plate?.drip()">
        <header class="auth-head">
          <p v-if="code" class="sr-only">Erro {{ code }}</p>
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
        <div :style="{ background: scene.ground }">
          <WellPlate ref="plate" :scene="scene" place="below" :clear="() => slogan ? slogan.offsetTop + slogan.offsetHeight : 0" lively />
          <p ref="slogan">{{ branding.app_slogan || 'Da recepção da amostra ao certificado.' }}</p>
        </div>
      </aside>
    </main>
  </div>
</template>
