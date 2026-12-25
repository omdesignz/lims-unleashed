<script setup>
import BrandMark from '@/Components/brand/BrandMark.vue'
import { computed, ref, shallowRef } from 'vue'
import { Head, Link, usePage } from '@inertiajs/vue3'
import {
  ArrowRight, ArrowUpRight, ChevronDown, CirclePlay, FileCheck2, FlaskConical,
  LogIn, Menu, MessagesSquare, Microscope, ShieldCheck, X,
} from '@lucide/vue'
import AgentFlow from './AgentFlow.vue'

defineOptions({ layout: false })
const props = defineProps({ metrics: { type: Object, default: null } })
const page = usePage()
const branding = computed(() => page.props.settings)
const brandName = computed(() => branding.value.app_name || 'LIMS Unleashed')
const portalEnabled = computed(() => branding.value.portal_enabled !== false)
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
    id: 'workflow', label: 'Amostras', icon: FlaskConical, title: 'Recepção e custódia',
    description: 'Registe a origem, as condições de recepção e quem recebeu a amostra. O código de entrada liga cada recolha aos ensaios pedidos.',
  },
  {
    id: 'control', label: 'Ensaios', icon: Microscope, title: 'Execução e revisão',
    description: 'Consulte o método, o equipamento e os registos de cada ensaio. A equipa técnica verifica os resultados antes da aprovação.',
  },
  {
    id: 'quality', label: 'Qualidade', icon: ShieldCheck, title: 'Auditorias e acções',
    description: 'Identifique não conformidades, acompanhe as acções correctivas e reúna os registos necessários para as auditorias da ISO/IEC 17025.',
  },
  {
    id: 'documents', label: 'Certificados', icon: FileCheck2, title: 'Emissão e histórico',
    description: 'Associe o certificado aos resultados aprovados e consulte as versões anteriores. Cada revisão conserva o motivo da alteração.',
  },
]
const examples = [
  {
    title: 'Rever um certificado', steps: ['Ler o certificado', 'Verificar os limites', 'Decidir e assinar'],
    text: 'O agente assinala resultados fora dos limites e requisitos em falta. A equipa decide se devolve o certificado para correcção ou se o assina.',
  },
  {
    title: 'Preparar o dia', steps: ['Consultar a agenda', 'Sinalizar atrasos', 'Definir prioridades'],
    text: 'O agente consulta a agenda da qualidade e identifica prazos em atraso. A equipa define as prioridades do dia.',
  },
  {
    title: 'Analisar a actividade', steps: ['Consultar registos', 'Agrupar por mês', 'Avaliar a tendência'],
    text: 'O agente agrupa os registos por mês e calcula os totais. A equipa compara os períodos e decide onde ajustar a operação.',
  },
]
const example = shallowRef(examples[0])
const questions = computed(() => [
  ...(portalEnabled.value ? [
    ['Como peço uma análise?', 'No portal, escolha «Solicitar análise». Se já tiver um pedido preparado pelo laboratório, escolha «Completar pedido». Confirme as análises, indique as amostras e reveja os dados antes de enviar.'],
    ['Posso corrigir ou repetir um pedido?', 'Abra a conversa do pedido. Até à aprovação, use «Corrigir dados» para manter a mesma referência. Para uma nova entrega, escolha «Repetir análises» e indique os novos lotes.'],
    ['O que acontece depois da aprovação?', 'Abra o pedido e escolha «Imprimir etiquetas». Cole o código QR correspondente em cada amostra. Acompanhe as entregas parciais no portal à medida que o laboratório recebe as amostras.'],
    ['Onde acompanho o meu pedido?', 'Abra «Pedidos» no portal. Pode pesquisar a referência, consultar o estado e enviar uma mensagem ao laboratório na conversa do pedido.'],
    ['Como obtenho o certificado?', 'Em «Certificados», procure o código da amostra e abra o PDF. O documento fica disponível depois de o laboratório o emitir.'],
  ] : []),
  ['Como ligo um agente ao laboratório?', 'Na área interna, um utilizador autorizado pode criar uma chave de acesso para o laboratório e configurar um programa compatível com MCP. Pode consultar o histórico de actividade e revogar a chave.'],
  ['O agente pode aprovar resultados?', 'Não. A aprovação, a assinatura e a emissão de documentos continuam a cargo da equipa do laboratório.'],
])
</script>

<template>
  <div class="landing-shell" @keydown.esc="mobileNavigationOpen = false; menuToggle?.focus()">
    <Head title="Gestão laboratorial com agentes de IA">
      <meta name="description" content="Gestão laboratorial com rastreabilidade de amostras, ensaios e certificados. Ligue agentes de IA com permissões definidas pela equipa." />
    </Head>
    <a class="pl-skip" href="#main">Saltar para o conteúdo</a>
    <header class="landing-header wrap">
      <Link :href="route('landing')" class="landing-logo" :aria-label="brandName + ' · Página inicial'">
        <BrandMark :src="branding.logo_url" :width="72" />
        <strong>{{ brandName }}</strong>
      </Link>
      <button ref="menuToggle" type="button" class="ds-icon-button landing-toggle" aria-controls="landing-navigation" :aria-expanded="mobileNavigationOpen" :aria-label="mobileNavigationOpen ? 'Fechar menu' : 'Abrir menu'" @click="mobileNavigationOpen = !mobileNavigationOpen">
        <component :is="mobileNavigationOpen ? X : Menu" aria-hidden="true" />
      </button>
      <nav id="landing-navigation" :class="{ open: mobileNavigationOpen }" aria-label="Navegação principal" @click="mobileNavigationOpen = false">
        <a href="#plataforma">Plataforma</a>
        <a href="#agentes">Agentes de IA</a>
        <a v-if="portalEnabled" href="#clientes">Para clientes</a>
        <a href="#perguntas">Perguntas frequentes</a>
      </nav>
      <Link :href="route('login')" class="button staff"><LogIn aria-hidden="true" />Área interna</Link>
    </header>
    <main id="main">
      <section class="landing-hero" aria-labelledby="hero-heading">
        <div class="wrap">
          <div class="landing-intro">
            <p class="eyebrow">Gestão laboratorial</p>
            <h1 id="hero-heading">O seu laboratório,<br /><span>mais inteligente.</span></h1>
            <p>Da amostra ao certificado, acompanhe cada etapa numa só plataforma. Ligue agentes de IA para rever resultados e identificar o que precisa da sua atenção.</p>
            <div class="landing-actions">
              <Link v-if="portalEnabled" :href="route('portal.login')" class="button primary">Portal do cliente <ArrowRight aria-hidden="true" /></Link>
              <Link v-else :href="route('login')" class="button primary">Aceder ao laboratório <ArrowRight aria-hidden="true" /></Link>
              <a href="#agentes" class="button secondary"><CirclePlay aria-hidden="true" />Ver agentes em acção</a>
            </div>
          </div>
        </div>
        <picture class="landing-photo">
          <img src="/images/lims-precision.webp" alt="" width="1961" height="802" fetchpriority="high" />
        </picture>
      </section>
      <section id="plataforma" class="wrap" aria-labelledby="flow-heading">
        <nav class="stages" aria-label="Etapas do laboratório">
          <a v-for="item in sections" :key="item.id" :href="'#' + item.id">
            <component :is="item.icon" aria-hidden="true" />
            <span><strong>{{ item.label }}</strong>{{ item.title }}</span>
          </a>
        </nav>
        <div class="spread process">
          <div>
            <p class="eyebrow">A plataforma</p>
            <h2 id="flow-heading">Da recepção da amostra ao certificado.</h2>
            <ol>
              <li v-for="(item, index) in sections" :id="item.id" :key="item.id" tabindex="-1">
                <span>0{{ index + 1 }}</span><div><h3>{{ item.title }}</h3><p>{{ item.description }}</p></div>
              </li>
            </ol>
          </div>
          <img loading="lazy" src="/images/lims-laboratory-hero.webp" alt="Técnico a trabalhar na bancada de análise" width="1672" height="941" />
        </div>
      </section>
      <dl v-if="metrics" class="operations-readout" aria-label="Actividade de todos os laboratórios">
        <div v-for="metric in publicMetrics" :key="metric.label">
          <dt>{{ metric.label }}</dt>
          <dd>{{ metric.count == null ? '—' : number.format(metric.count) }}</dd>
        </div>
      </dl>
      <section id="agentes" aria-labelledby="agents-heading">
        <div class="wrap spread">
          <div>
            <p class="eyebrow">Agentes de IA · MCP</p>
            <h2 id="agents-heading">O agente verifica.<br />A sua equipa decide.</h2>
            <p>Ligue um agente ao laboratório, defina o que pode consultar ou registar e acompanhe cada acção no histórico.</p>
            <div class="examples" role="group" aria-label="Exemplos de utilização">
              <button v-for="item in examples" :key="item.title" type="button" :aria-pressed="example === item" @click="example = item">{{ item.title }}</button>
            </div>
            <p aria-live="polite">{{ example.text }}</p>
          </div>
          <AgentFlow :key="example.title" :steps="example.steps" />
        </div>
      </section>
      <section v-if="portalEnabled" id="clientes" class="wrap spread" aria-labelledby="customer-heading">
        <div>
          <p class="eyebrow">Portal do cliente</p>
          <h2 id="customer-heading">Uma conversa com o laboratório para cada pedido.</h2>
          <Link :href="route('portal.login')" class="button primary">Entrar no portal <ArrowRight aria-hidden="true" /></Link>
        </div>
        <ul>
          <li><FlaskConical aria-hidden="true" /><div><h3>Peça uma análise ou colheita</h3><p>Complete um pedido preparado pelo laboratório, repita análises anteriores ou peça uma colheita.</p></div></li>
          <li><MessagesSquare aria-hidden="true" /><div><h3>Acompanhe cada entrega</h3><p>Corrija os dados antes da aprovação, confirme as amostras recebidas e fale com a equipa na mesma conversa.</p></div></li>
          <li><FileCheck2 aria-hidden="true" /><div><h3>Consulte os documentos</h3><p>Descarregue certificados, facturas e recibos do seu local.</p></div></li>
        </ul>
      </section>
      <section id="perguntas" class="wrap spread" aria-labelledby="questions-heading">
        <h2 id="questions-heading">Perguntas frequentes</h2>
        <div>
          <details v-for="[question, answer] in questions" :key="question">
            <summary>{{ question }}<ChevronDown aria-hidden="true" /></summary>
            <p>{{ answer }}</p>
          </details>
        </div>
      </section>
    </main>
    <footer class="wrap">
      <strong>{{ brandName }}</strong>
      <Link :href="route('login')">Área interna <ArrowUpRight aria-hidden="true" /></Link>
      <Link v-if="portalEnabled" :href="route('portal.login')">Portal do cliente <ArrowUpRight aria-hidden="true" /></Link>
    </footer>
  </div>
</template>

<style scoped>
.landing-shell {
  font-family: var(--font-sans);
  color: var(--pl-fg);
  background: var(--pl-bg);
  overflow-wrap: anywhere;
  font-size: 1rem;
  --gutter: clamp(24px, 6.2vw, 112px);
}
.wrap, .operations-readout { margin-inline: auto; width: min(calc(100% - var(--gutter) * 2), 87rem); }
.landing-header, .landing-logo, nav, .landing-actions, .button, footer, footer a {
  display: flex;
  align-items: center;
  gap: 16px;
}
.landing-header { min-height: 84px; justify-content: space-between; padding-block: 12px; }
.landing-logo { font-size: 1.4rem; letter-spacing: -.04em; gap: 13px; }
.landing-logo strong { border-left: 1px solid var(--pl-line-strong); padding-left: 13px; line-height: 1.15; }
.landing-toggle { display: none; }
#landing-navigation { gap: clamp(22px, 3vw, 48px); }
a, summary, button { font-weight: 600; cursor: pointer; transition: background .2s, color .2s, border-color .2s; }
#landing-navigation a, footer a { line-height: 48px; font-size: .96rem; }
#landing-navigation a:hover, footer a:hover, summary:hover, .stages a:hover { color: var(--pl-accent-text); }
.button { display: inline-flex; min-height: 54px; padding: 0 23px; border-radius: 9px; gap: 12px; justify-content: center; }
.button svg, summary svg { width: 20px; flex-shrink: 0; }
.staff { font-size: .94rem; min-height: 44px; padding-inline: 18px; border: 1px solid var(--pl-line-strong); gap: 10px; }
.staff svg { width: 17px; }
.staff:hover { background: var(--pl-layer); }
.primary { background: var(--action); color: var(--paper); gap: 24px; }
.primary:hover { background: var(--ink); }
.secondary { border: 1px solid #061f4640; background: #ffffff60; }
.secondary:hover { background: white; border-color: var(--action); }
.landing-hero { position: relative; isolation: isolate; overflow: hidden; background: #eff6fc; color: var(--ink); }
.landing-photo, .landing-photo img { position: absolute; inset: 0; width: 100%; height: 100%; }
.landing-photo { z-index: -1; }
.landing-photo img { object-fit: cover; object-position: 63% 46%; }
.landing-intro { padding-block: clamp(78px, 7.8vw, 152px); }
.eyebrow { display: flex; align-items: center; gap: 13px; font: 600 .78rem/1.5 var(--pl-mono); letter-spacing: .12em; text-transform: uppercase; color: var(--pl-accent-text); }
.eyebrow::before { content: ''; width: 36px; height: 2px; background: currentColor; }
h1, h2, h3 { font-weight: 650; letter-spacing: -.05em; text-wrap: balance; }
h1 { margin: 24px 0; font-size: clamp(3.35rem, 5.55vw, 6rem); line-height: 1.02; letter-spacing: -.048em; }
h1 span, .landing-intro .eyebrow { color: var(--action); }
h1 + p { max-width: min(41vw, 33rem); font-size: clamp(1.05rem, 1.4vw, 1.32rem); line-height: 1.55; color: #334d6b; }
.landing-actions { flex-wrap: wrap; margin-top: 36px; }
.stages, .operations-readout { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 0; border-bottom: 1px solid var(--pl-line); padding-block: 40px; }
.stages a { display: flex; gap: 18px; align-items: center; }
.stages a + a, .operations-readout div + div { border-left: 1px solid var(--pl-line); padding-left: clamp(16px, 3vw, 54px); }
.stages svg, li svg { flex: none; width: 34px; height: 34px; color: var(--pl-accent-text); stroke-width: 1.65; }
.stages span { display: grid; gap: 3px; font-size: .93rem; font-weight: 400; color: var(--pl-muted); }
.stages strong { color: var(--pl-fg); font-size: 1.16rem; font-weight: 650; letter-spacing: -.025em; }
.stages a:hover strong { color: var(--pl-accent-text); }
.spread { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); align-items: center; gap: 7%; padding-block: clamp(70px, 7vw, 126px); }
h2 { font-size: clamp(2.15rem, 3.45vw, 3.75rem); line-height: 1.06; }
.eyebrow + h2 { margin: 20px 0 28px; }
h3, summary { font-size: 1.21rem; letter-spacing: -.025em; }
li { display: flex; align-items: flex-start; gap: 24px; border-top: 1px solid var(--pl-line); padding-block: 18px; scroll-margin-block: 32px; }
li:target { border-color: var(--pl-accent-text); }
li span, dd { font: 600 .86rem/2 var(--pl-mono); color: var(--pl-accent-text); }
li p, details p { margin-top: 6px; color: var(--pl-muted); line-height: 1.55; }
.process img { object-fit: cover; object-position: 82% center; width: 100%; height: 100%; max-height: 690px; border-radius: 12px; }
.operations-readout { padding-top: 0; border-bottom: none; }
.operations-readout div { display: flex; flex-direction: column-reverse; gap: 6px; }
dd { font-size: 2rem; line-height: 1.2; }
#agentes { background: var(--ink); color: var(--paper); }
#agentes p { color: #d3e2f6; line-height: 1.6; max-width: 56ch; }
#agentes .eyebrow { color: #8ddfff; }
.examples { display: flex; flex-wrap: wrap; gap: 8px; margin-block: 28px 20px; }
.examples button { border-radius: 6px; border: 1px solid #ffffff50; padding: 10px 14px; font-size: .9rem; }
.examples button:hover { border-color: white; }
.examples button[aria-pressed=true] { background: white; color: var(--ink); }
#perguntas { align-items: start; border-top: 1px solid var(--pl-line); }
details { border-bottom: 1px solid var(--pl-line); }
summary { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding-block: 18px; }
summary::-webkit-details-marker { display: none; }
details[open] svg { transform: rotate(180deg); }
details p { margin: 0 0 24px; }
footer { border-top: 1px solid var(--pl-line); padding-block: 24px; flex-wrap: wrap; gap: 12px 32px; }
footer strong { margin-right: auto; }
footer a { gap: 8px; }
footer svg { width: 16px; }
@media (width < 75rem) {
  .landing-shell { --gutter: 4vw; }
  .stages a { gap: 12px; }
  .stages a + a { padding-inline: 16px 6px; }
  .stages span { font-size: .82rem; }
  .button { padding-inline: 16px; gap: 10px; }
  .landing-actions { gap: 10px; }
}
@media (width < 62rem) {
  .landing-header { min-height: 72px; flex-wrap: wrap; gap: 8px; }
  .landing-toggle { display: inline-grid; order: 1; }
  .landing-logo { margin-right: auto; }
  #landing-navigation { display: none; order: 2; width: 100%; gap: 0; }
  #landing-navigation.open { display: grid; }
  #landing-navigation a { border-top: 1px solid var(--pl-line); }
  .landing-photo img { object-position: 56% center; }
  .landing-intro { padding-block: 64px; }
  .landing-actions { font-size: .9rem; }
  .stages, .operations-readout { grid-template-columns: repeat(2, minmax(0, 1fr)); row-gap: 24px; padding-block: 28px; }
  .stages a:nth-child(odd), .operations-readout div:nth-child(odd) { padding-left: 0; border-left: none; }
  .stages span { font-size: .93rem; }
  .spread { gap: 32px; }
  #agentes .spread { grid-template-columns: 1fr; }
  .flow { max-width: 34rem; width: 100%; justify-self: center; }
}
@media (width < 48rem) {
  .landing-shell { --gutter: 6vw; }
  .landing-logo { font-size: 1.15rem; gap: 8px; }
  .landing-logo .brand-mark { max-width: 48px; }
  .landing-logo strong { padding-left: 8px; }
  .staff { font-size: .85rem; padding-inline: 12px; }
  .landing-intro { padding: 48px 0 16px; }
  h1 { font-size: clamp(2rem, 10.8vw, 4.25rem); margin-block: 16px; }
  h1 + p { max-width: 33rem; font-size: 1.03rem; }
  .eyebrow { font-size: .69rem; }
  .landing-photo { position: relative; display: block; height: clamp(235px, 65vw, 370px); }
  .landing-photo img { object-position: 97% 48%; }
  .landing-actions { margin-top: 24px; }
  .landing-actions .button { font-size: .87rem; min-height: 48px; gap: 7px; padding-inline: 10px; }
  .stages a { display: grid; align-content: start; gap: 8px; }
  .stages { align-items: stretch; }
  .stages svg { width: 28px; height: 28px; }
  .stages strong { font-size: 1.05rem; }
  .stages span, dt { font-size: .85rem; }
  .spread { grid-template-columns: 1fr; padding-block: 52px; }
  .process img { height: 300px; }
  .operations-readout div + div { padding-left: 12px; }
  li { gap: 16px; }
  footer { gap: 0 16px; }
  footer strong { width: 100%; }
}
@media (width < 25rem) {
  .landing-actions .button { width: 100%; }
  .staff svg { display: none; }
}
@media (prefers-reduced-motion: no-preference) {
  .landing-intro > * { animation: enter .72s var(--pl-ease) backwards; }
  .landing-intro h1 { animation-delay: 80ms; }
  h1 + p { animation-delay: 160ms; }
  .landing-actions { animation-delay: 240ms; }
  .landing-photo img { animation: focus-in 1.8s var(--pl-ease) backwards; transform-origin: 72% 42%; }
  @keyframes enter { from { opacity: 0; transform: translateY(14px); } }
  @keyframes focus-in { from { transform: scale(1.045); } }
}
@media (prefers-reduced-motion: reduce) {
  a, button, summary { transition: none; }
}
</style>
