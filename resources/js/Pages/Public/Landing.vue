<script setup>
import BrandMark from '@/Components/brand/BrandMark.vue'
import { computed, ref } from 'vue'
import { Head, Link, usePage } from '@inertiajs/vue3'
import { ArrowRight, ArrowUpRight, ClipboardCheck, FileCheck, Menu, Microscope, ShieldCheck, X } from '@lucide/vue'

defineOptions({ layout: false })

const props = defineProps({
  metrics: { type: Object, default: null },
})
const page = usePage()
const branding = computed(() => page.props.settings)
const brandName = computed(() => branding.value.app_name || 'LIMS Unleashed')
const mobileNavigationOpen = ref(false)
const menuToggle = ref(null)
const number = new Intl.NumberFormat('pt-AO')
const publicMetrics = computed(() => [
  { label: 'Amostras registadas', count: props.metrics.samples },
  { label: 'Certificados emitidos', count: props.metrics.certificates },
  { label: 'Itens de inventário', count: props.metrics.inventory_items },
  { label: 'Pedidos de clientes', count: props.metrics.customer_requests },
])
const sections = [
  {
    id: 'workflow', label: 'Amostras', icon: ClipboardCheck, title: 'Recepção e custódia',
    description: 'Registe quem entregou e recebeu a amostra, em que condições e com que prazo. O código de entrada liga a recolha aos ensaios pedidos.',
  },
  {
    id: 'control', label: 'Análise', icon: Microscope, title: 'Execução e revisão',
    description: 'Consulte o método, o equipamento e os registos de cada ensaio. Os resultados passam por verificação técnica antes da aprovação.',
  },
  {
    id: 'quality', label: 'Qualidade', icon: ShieldCheck, title: 'Gestão da qualidade',
    description: 'Acompanhe não conformidades, acções correctivas e auditorias. Os registos ajudam a demonstrar a aplicação dos procedimentos da ISO/IEC 17025.',
  },
  {
    id: 'documents', label: 'Documentos', icon: FileCheck, title: 'Emissão e consulta',
    description: 'Associe o certificado aos resultados aprovados. O histórico permite consultar as versões e identificar a alteração que motivou cada revisão.',
  },
]
</script>

<template>
  <div class="landing-shell" @keydown.esc="mobileNavigationOpen = false; menuToggle?.focus()">
    <Head :title="brandName" />
    <a class="pl-skip" href="#main">Saltar para o conteúdo</a>
    <header class="landing-header">
      <Link href="/" class="landing-logo" :aria-label="brandName + ' · Página inicial'">
        <BrandMark :src="branding.logo_url" :width="76" />
        <strong>{{ brandName }}</strong>
      </Link>
      <button ref="menuToggle" type="button" class="ds-icon-button landing-toggle" aria-controls="landing-navigation" :aria-expanded="mobileNavigationOpen" :aria-label="mobileNavigationOpen ? 'Fechar menu' : 'Abrir menu'" @click="mobileNavigationOpen = !mobileNavigationOpen">
        <component :is="mobileNavigationOpen ? X : Menu" aria-hidden="true" />
      </button>
      <nav id="landing-navigation" :class="{ open: mobileNavigationOpen }" aria-label="Navegação principal">
        <a v-for="item in sections" :key="item.id" :href="'#' + item.id" @click="mobileNavigationOpen = false">{{ item.label }}</a>
      </nav>
      <Link :href="route('login')" class="ds-button ds-button-secondary">Área interna <ArrowUpRight aria-hidden="true" /></Link>
    </header>
    <main id="main">
      <section class="landing-hero" aria-labelledby="hero-heading">
        <div class="landing-intro">
          <p class="pl-k">Gestão da informação laboratorial</p>
          <h1 id="hero-heading">Da recepção da amostra ao certificado.</h1>
          <p v-if="branding.portal_enabled === false">Aceda à sua bancada, acompanhe os ensaios e consulte os documentos do laboratório.</p>
          <p v-else>Acompanhe os seus pedidos, consulte os resultados dos ensaios e obtenha os documentos emitidos pelo laboratório.</p>
          <div class="landing-actions">
            <Link v-if="branding.portal_enabled !== false" :href="route('portal.login')" class="ds-button">Portal do cliente <ArrowRight aria-hidden="true" /></Link>
            <Link v-else :href="route('login')" class="ds-button">Aceder ao laboratório <ArrowRight aria-hidden="true" /></Link>
            <a href="#workflow">Ver as etapas</a>
          </div>
        </div>
        <picture class="landing-photo">
          <source srcset="/images/lims-laboratory-hero.webp" type="image/webp" />
          <img src="/images/lims-laboratory-hero.png" alt="" width="1672" height="941" fetchpriority="high" />
        </picture>
      </section>
      <dl v-if="metrics" class="operations-readout" aria-label="Actividade de todos os laboratórios">
        <div v-for="metric in publicMetrics" :key="metric.label">
          <dt>{{ metric.label }}</dt>
          <dd>{{ metric.count == null ? '—' : number.format(metric.count) }}</dd>
        </div>
      </dl>
      <section class="landing-flow" aria-labelledby="flow-heading">
        <h2 id="flow-heading">O percurso de uma amostra</h2>
        <ol>
          <li v-for="(item, index) in sections" :id="item.id" :key="item.id" tabindex="-1">
            <div><component :is="item.icon" aria-hidden="true" /><span class="pl-num">0{{ index + 1 }}</span></div>
            <h3>{{ item.title }}</h3>
            <p>{{ item.description }}</p>
          </li>
        </ol>
      </section>
    </main>
    <footer>
      <div>
        <strong>{{ brandName }}</strong>
        <span v-if="branding.app_slogan">{{ branding.app_slogan }}</span>
      </div>
      <Link :href="route('login')">Área interna <ArrowUpRight aria-hidden="true" /></Link>
      <Link v-if="branding.portal_enabled !== false" :href="route('portal.login')">Portal do cliente <ArrowUpRight aria-hidden="true" /></Link>
    </footer>
  </div>
</template>

<style scoped>
.landing-shell {
  --gutter: 64px;
  max-width: 100rem;
  margin-inline: auto;
  font-family: var(--font-sans);
  font-size: var(--type-lead);
  overflow-wrap: anywhere;
}
.landing-header, .landing-logo, nav, .landing-actions, footer, footer a {
  display: flex;
  align-items: center;
  gap: 24px;
}
.landing-header, footer { padding: 16px var(--gutter); }
.landing-logo { gap: 16px; font-size: var(--type-section); margin-right: auto; }
.landing-toggle { display: none; }
nav { margin-right: 16px; }
a { font-weight: 600; }
nav a, footer a { line-height: 48px; color: var(--pl-muted); font-size: var(--type-body); }
nav a:hover, footer a:hover { color: var(--pl-accent-text); }
a:not(.ds-button):hover { text-decoration: underline; text-underline-offset: 4px; }
.landing-hero { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); background: var(--ink); color: var(--paper); }
.landing-intro { padding: 64px var(--gutter); align-self: center; }
.landing-intro .pl-k { display: flex; align-items: center; gap: 12px; letter-spacing: .08em; }
.landing-intro .pl-k::before { content: ''; width: 32px; height: 2px; background: currentColor; }
h1, h2, h3 { font-weight: 700; text-wrap: balance; line-height: 1.12; letter-spacing: -.035em; }
h1 { font-size: var(--type-display); margin: 24px 0; max-width: 17ch; }
h1 + p { max-width: 44ch; line-height: 1.6; }
.landing-actions { flex-wrap: wrap; margin-top: 32px; font-size: var(--type-body); }
.landing-actions a { min-height: 48px; display: inline-flex; align-items: center; }
.landing-actions .ds-button { background: var(--paper); color: var(--ink); padding-inline: 20px; gap: 24px; }
.landing-actions .ds-button:hover { color: var(--action); }
.landing-actions a:focus-visible { outline-color: var(--paper); }
.landing-photo { position: relative; }
.landing-photo img { position: absolute; inset: 0; height: 100%; width: 100%; object-fit: cover; object-position: 80% center; }
.operations-readout, .landing-flow ol { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); }
.operations-readout { padding: 32px var(--gutter); background: var(--pl-layer); border-bottom: 1px solid var(--pl-line); }
.operations-readout div { display: flex; flex-direction: column-reverse; gap: 4px; }
.operations-readout div + div { border-left: 1px solid var(--pl-line); padding-left: 32px; }
.operations-readout dt, .landing-flow p, footer span { color: var(--pl-muted); font-size: var(--type-body); }
.operations-readout dd { font: 600 var(--type-title)/1.2 var(--pl-mono); color: var(--pl-accent-text); }
.landing-flow { padding: 64px var(--gutter); }
.landing-flow ol { gap: 32px; margin-top: 32px; }
.landing-flow li { scroll-margin-block: 24px; padding-block: 20px; border-top: 1px solid var(--pl-line-strong); }
.landing-flow li:target { border-color: var(--pl-accent-text); box-shadow: inset 0 2px var(--pl-accent-text); }
.landing-flow li > div { color: var(--pl-accent-text); display: flex; justify-content: space-between; align-items: center; }
.landing-flow p { line-height: 1.6; }
h2 { font-size: var(--type-title); }
h3 { font-size: var(--type-section); margin: 24px 0 12px; }
footer { border-top: 1px solid var(--pl-line); flex-wrap: wrap; }
footer div { margin-right: auto; display: grid; gap: 4px; }
footer a { gap: 8px; }
footer svg { width: 16px; }
@media (width < 72rem) {
  .landing-shell { --gutter: 32px; }
  .landing-flow ol { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  h1 { font-size: var(--type-title); }
}
@media (width < 58rem) {
  .landing-header { flex-wrap: wrap; gap: 8px; }
  .landing-toggle { display: inline-grid; order: 1; }
  .landing-logo { gap: 8px; font-size: var(--type-lead); }
  .landing-logo .brand-mark { max-width: 56px; }
  nav { display: none; order: 2; width: 100%; margin: 0; }
  nav.open { display: grid; gap: 0; }
  nav a { border-top: 1px solid var(--pl-line); }
  .landing-hero { grid-template-columns: 1fr; }
  .landing-intro, .landing-flow { padding-block: 40px; }
  .landing-photo { height: 14rem; }
  .landing-photo img { object-position: 70% 40%; }
  .operations-readout div + div { padding-left: 16px; }
}
@media (width < 40rem) {
  .landing-shell { --gutter: 20px; }
  .landing-header { padding: 12px 16px; }
  .landing-header .ds-button { padding-inline: 12px; }
  .landing-intro .pl-k { text-transform: none; letter-spacing: 0; font-size: var(--type-body); }
  h1 { margin: 16px 0; }
  h2 { font-size: var(--type-subtitle); }
  .landing-actions { gap: 16px; margin-top: 24px; }
  .landing-actions .ds-button { gap: 12px; padding-inline: 12px; }
  .landing-photo { height: 12rem; }
  .operations-readout { grid-template-columns: repeat(2, minmax(0, 1fr)); row-gap: 20px; padding-block: 24px; }
  .operations-readout div:nth-child(odd) { border: 0; padding-left: 0; }
  .operations-readout dd { font-size: var(--type-subtitle); }
  .landing-flow ol { grid-template-columns: 1fr; gap: 8px; margin-top: 16px; }
  h3 { margin-top: 12px; }
  footer { gap: 8px 20px; }
  footer div { width: 100%; }
}
@media (width < 23rem) {
  .landing-logo .brand-mark { max-width: 48px; }
  .landing-header .ds-button { gap: 8px; padding-inline: 8px; }
}
@media (prefers-reduced-motion: reduce) {
  .landing-shell a { transition: none; }
}
</style>
