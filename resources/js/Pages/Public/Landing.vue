<script setup>
import BrandMark from '@/Components/brand/BrandMark.vue'
import WellPlate from '@/Components/brand/WellPlate.vue'
import { computed, reactive, ref, shallowRef } from 'vue'
import { useIntersectionObserver, useMediaQuery } from '@vueuse/core'
import { Head, Link, usePage } from '@inertiajs/vue3'
import { ArrowDown, ArrowRight, ArrowUpRight, FileText, LogIn, Menu, Plus, X } from '@lucide/vue'
import { certificate, control, dilution, drop, flask, label, mix } from '@/Support/wellPlate.mjs'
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
const paper = 'var(--paper)'
const ink = 'var(--ink)'
const blue = 'var(--action)'
const foreground = 'var(--pl-fg)'
const sky = mix(blue, 24)
const opening = { order: 0, text: paper, picture: drop, ground: blue, liquid: paper, inks: { fill: paper, rim: mix(paper, 28, 'transparent') } }
const sections = [
  {
    id: 'workflow', order: 1, label: 'Amostras', title: 'Recepção e custódia',
    caption: 'Na placa: o código da etiqueta da amostra.',
    description: 'Registe a origem, as condições de recepção e quem recebeu a amostra. O código de entrada liga cada recolha aos ensaios pedidos.',
    text: foreground, picture: label, ground: 'var(--pl-bg)', inks: { fill: foreground, rim: mix(foreground, 20, 'transparent') },
  },
  {
    id: 'control', order: 2, label: 'Ensaios', title: 'Execução e revisão',
    caption: 'Na placa: amostras em triplicado, cada vez mais diluídas.',
    description: 'Consulte o método, o equipamento e os registos de cada ensaio. A equipa técnica verifica os resultados antes da aprovação.',
    text: ink, picture: dilution, ground: sky, inks: { deep: ink, fill: blue, soft: mix(blue, 66), rim: mix(blue, 48) },
  },
  {
    id: 'quality', order: 3, label: 'Qualidade', title: 'Auditorias e acções',
    caption: 'Na placa: uma carta de controlo com um resultado fora dos limites.',
    description: 'Identifique não conformidades, acompanhe as acções correctivas e reúna os registos necessários para as auditorias da ISO/IEC 17025.',
    text: paper, picture: control, ground: ink, inks: { fill: mix(blue, 26), soft: mix(blue, 62), signal: mix('var(--critical)', 76), rim: mix(paper, 22, 'transparent') },
  },
  {
    id: 'documents', order: 4, label: 'Certificados', title: 'Emissão e histórico',
    caption: 'Na placa: o certificado aprovado.',
    description: 'Associe o certificado aos resultados aprovados e consulte as versões anteriores. Cada revisão conserva o motivo da alteração.',
    text: paper, picture: certificate, ground: blue, liquid: ink, inks: { fill: paper, rim: mix(paper, 28, 'transparent') },
  },
]
const stage = shallowRef(opening)
const markers = ref([])
const pin = ref(null)
// On narrow screens the picture goes below the text; on very short ones the stages are plain blocks.
const flat = useMediaQuery('(height < 32rem)')
const stacked = useMediaQuery('(width < 61.75rem)')
useIntersectionObserver(markers, (entries) => {
  const entry = entries.find((item) => item.isIntersecting)
  if (entry) stage.value = sections.find((item) => item.id === entry.target.id) ?? opening
}, { rootMargin: '-50% 0px -49%' })

/** Where the text of the current stage ends, for the picture to start below it. */
function textEnd() {
  const panel = pin.value?.querySelector(`[data-order="${stage.value.order}"]`)
  return panel ? panel.offsetTop + panel.offsetHeight : 0
}

/** Reaching a link of a stage that has passed brings that stage back. */
function reveal(order) {
  if (!flat.value && stage.value.order !== order) markers.value[order]?.scrollIntoView()
}

const doors = {
  client: {
    rest: { order: 0, text: paper, picture: certificate, ground: blue, inks: { fill: paper, rim: mix(paper, 28, 'transparent') } },
    lit: { order: 1, text: ink, picture: certificate, ground: paper, inks: { fill: blue, rim: mix(ink, 20) } },
  },
  staff: {
    rest: { order: 0, text: paper, picture: flask, ground: ink, inks: { fill: mix(blue, 30), rim: mix(paper, 22, 'transparent') } },
    lit: { order: 1, text: ink, picture: flask, ground: sky, inks: { fill: ink, rim: mix(blue, 48) } },
  },
}
const lit = reactive({ client: false, staff: false })

const examples = [
  {
    title: 'Rever um certificado', steps: ['Ler o certificado', 'Verificar os limites', 'Decidir e assinar'],
    text: 'O agente assinala resultados fora dos limites e requisitos em falta. A equipa decide se devolve o certificado para correcção ou se o assina.',
    rows: [
      { name: 'pH', value: '7,2', note: '6,5 a 9,5' },
      { name: 'Turvação', value: '6,1 NTU', note: 'até 4,0', flag: 'Acima do limite' },
      { name: 'Nitratos', value: '12 mg/L', note: 'até 50' },
      { name: 'Ferro', value: '90 µg/L', note: 'até 200' },
    ],
  },
  {
    title: 'Preparar o dia', steps: ['Consultar a agenda', 'Sinalizar atrasos', 'Definir prioridades'],
    text: 'O agente consulta a agenda da qualidade e identifica prazos em atraso. A equipa define as prioridades do dia.',
    rows: [
      { name: 'Calibração da balança', value: 'Ontem', note: 'Metrologia', flag: 'Prazo ultrapassado' },
      { name: 'Auditoria interna', value: 'Hoje', note: 'Qualidade' },
      { name: 'Rever procedimento', value: 'Amanhã', note: 'Documentos' },
      { name: 'Avaliar fornecedor', value: 'Sexta-feira', note: 'Compras' },
    ],
  },
  {
    title: 'Analisar a actividade', steps: ['Consultar registos', 'Agrupar por mês', 'Avaliar a tendência'],
    text: 'O agente agrupa os registos por mês e calcula os totais. A equipa compara os períodos e decide onde ajustar a operação.',
    rows: [
      { name: 'Agosto', value: '412', note: 'amostras' },
      { name: 'Setembro', value: '436', note: 'amostras' },
      { name: 'Outubro', value: '298', note: 'amostras', flag: 'Menos 32% do que em Setembro' },
      { name: 'Novembro', value: '441', note: 'amostras' },
    ],
  },
]
const example = shallowRef(examples[0])
const conversation = [
  {
    title: 'Peça uma análise ou colheita',
    description: 'Complete um pedido preparado pelo laboratório, repita análises anteriores ou peça uma colheita.',
    messages: [
      { client: true, body: 'Precisamos de repetir as análises da água em dois lotes novos.' },
      { body: 'O pedido está preparado. Confirme os lotes e a data de entrega.' },
    ],
  },
  {
    title: 'Acompanhe cada entrega',
    description: 'Corrija os dados antes da aprovação, confirme as amostras recebidas e fale com a equipa na mesma conversa.',
    messages: [
      { body: 'Recebemos a primeira amostra em boas condições. Falta a segunda.' },
      { client: true, body: 'Segue amanhã de manhã.' },
    ],
  },
  {
    title: 'Consulte os documentos',
    description: 'Descarregue certificados, facturas e recibos do seu local.',
    messages: [
      { body: 'As análises estão concluídas e o certificado foi emitido.' },
      { file: true, body: 'Certificado de análise' },
    ],
  },
]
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
    <header class="landing-bar">
      <div class="landing-header wrap">
        <Link :href="route('landing')" class="landing-logo" :aria-label="brandName + ' · Página inicial'">
          <BrandMark :src="branding.logo_url" :width="72" />
          <strong>{{ brandName }}</strong>
        </Link>
        <nav id="landing-navigation" :class="{ open: mobileNavigationOpen }" aria-label="Navegação principal" @click="mobileNavigationOpen = false">
          <a href="#workflow">Plataforma</a>
          <a href="#agentes">Agentes de IA</a>
          <a v-if="portalEnabled" href="#clientes">Para clientes</a>
          <a href="#perguntas">Perguntas frequentes</a>
        </nav>
        <Link :href="route('login')" class="button staff"><LogIn aria-hidden="true" />Área interna</Link>
        <button ref="menuToggle" type="button" class="ds-icon-button landing-toggle" aria-controls="landing-navigation" :aria-expanded="mobileNavigationOpen" :aria-label="mobileNavigationOpen ? 'Fechar menu' : 'Abrir menu'" @click="mobileNavigationOpen = !mobileNavigationOpen">
          <component :is="mobileNavigationOpen ? X : Menu" aria-hidden="true" />
        </button>
      </div>
    </header>
    <main id="main">
      <div class="scenes" :class="{ flat }">
        <div ref="pin" class="pin" :style="{ background: stage.ground }">
          <WellPlate v-if="!flat" :scene="stage" :place="stacked ? 'below' : 'side'" :clear="textEnd" :drips="3" lively />
          <section data-order="0" class="panel wrap" :class="{ current: stage.order === 0 }" :style="{ '--ground': opening.ground, '--text': opening.text }" aria-labelledby="hero-heading" @focusin="reveal(0)">
            <h1 id="hero-heading">Siga cada amostra até ao certificado.</h1>
            <p>Registe a entrada, execute os ensaios, controle a qualidade e emita o documento numa só plataforma.</p>
            <div class="landing-actions">
              <Link v-if="portalEnabled" :href="route('portal.login')" class="button primary">Entrar no portal <ArrowRight aria-hidden="true" /></Link>
              <Link v-else :href="route('login')" class="button primary">Aceder ao laboratório <ArrowRight aria-hidden="true" /></Link>
              <a href="#workflow" class="button secondary">Ver o percurso <ArrowDown aria-hidden="true" /></a>
            </div>
          </section>
          <h2 class="sr-only">Da recepção da amostra ao certificado</h2>
          <section v-for="item in sections" :id="flat ? item.id : null" :key="item.id" :data-order="item.order" class="panel wrap" :class="{ current: stage === item }" :style="{ '--ground': item.ground, '--text': item.text }">
            <h3>{{ item.title }}</h3>
            <p>{{ item.description }}</p>
            <small v-if="!flat">{{ item.caption }}</small>
          </section>
          <nav v-if="!flat" class="stages wrap" :class="{ current: stage.order }" :style="{ '--text': stage.text }" aria-label="Etapas do laboratório">
            <a v-for="item in sections" :key="item.id" :href="'#' + item.id" :aria-current="stage === item ? 'step' : null">{{ item.label }}</a>
          </nav>
        </div>
        <div v-if="!flat" class="track">
          <span v-for="item in [opening, ...sections]" :id="item.id" :key="item.order" ref="markers" />
        </div>
      </div>

      <section id="agentes" aria-labelledby="agents-heading">
        <div class="wrap agents">
          <div class="agents-intro">
            <h2 id="agents-heading">O agente verifica.<br />A sua equipa decide.</h2>
            <p>Ligue um agente ao laboratório por MCP, defina o que pode consultar ou registar e acompanhe cada acção no histórico.</p>
          </div>
          <div class="examples" role="group" aria-label="Exemplos de utilização">
            <button v-for="item in examples" :key="item.title" type="button" :aria-pressed="example === item" @click="example = item">{{ item.title }}<ArrowRight aria-hidden="true" /></button>
            <p aria-live="polite">{{ example.text }}</p>
          </div>
          <AgentFlow :key="example.title" class="agents-sheet" :steps="example.steps" :rows="example.rows" />
        </div>
      </section>

      <dl v-if="metrics" class="operations-readout" aria-label="Actividade de todos os laboratórios">
        <div v-for="metric in publicMetrics" :key="metric.label">
          <dt>{{ metric.label }}</dt>
          <dd>{{ metric.count == null ? '—' : number.format(metric.count) }}</dd>
        </div>
      </dl>

      <section v-if="portalEnabled" id="clientes" aria-labelledby="customer-heading">
        <div class="wrap">
        <h2 id="customer-heading">Uma conversa com o laboratório para cada pedido.</h2>
        <ol class="thread" aria-label="Exemplo de um pedido no portal">
          <li v-for="part in conversation" :key="part.title">
            <div>
              <h3>{{ part.title }}</h3>
              <p>{{ part.description }}</p>
            </div>
            <div class="messages">
              <p v-for="message in part.messages" :key="message.body" :class="{ client: message.client, file: message.file }">
                <span class="sr-only">{{ message.client ? 'Cliente: ' : 'Laboratório: ' }}</span>
                <FileText v-if="message.file" aria-hidden="true" />{{ message.body }}
              </p>
            </div>
          </li>
        </ol>
        </div>
      </section>

      <section id="perguntas" class="wrap" aria-labelledby="questions-heading">
        <h2 id="questions-heading">Perguntas frequentes</h2>
        <details v-for="[question, answer] in questions" :key="question" name="perguntas">
          <summary>{{ question }}<Plus aria-hidden="true" /></summary>
          <p>{{ answer }}</p>
        </details>
      </section>
    </main>

    <footer>
      <Link v-if="portalEnabled" :href="route('portal.login')" class="door" :style="{ color: doors.client[lit.client ? 'lit' : 'rest'].text }" @pointerenter="lit.client = true" @pointerleave="lit.client = false" @focus="lit.client = true" @blur="lit.client = false">
        <WellPlate :scene="doors.client[lit.client ? 'lit' : 'rest']" place="corner" lively />
        <span>Sou cliente</span>
        <strong>Entrar no portal <ArrowUpRight aria-hidden="true" /></strong>
      </Link>
      <Link :href="route('login')" class="door" :style="{ color: doors.staff[lit.staff ? 'lit' : 'rest'].text }" @pointerenter="lit.staff = true" @pointerleave="lit.staff = false" @focus="lit.staff = true" @blur="lit.staff = false">
        <WellPlate :scene="doors.staff[lit.staff ? 'lit' : 'rest']" place="corner" lively />
        <span>Trabalho no laboratório</span>
        <strong>Área interna <ArrowUpRight aria-hidden="true" /></strong>
      </Link>
    </footer>
  </div>
</template>

<style scoped>
.landing-shell {
  font-family: var(--font-sans);
  color: var(--pl-fg);
  background: var(--pl-bg);
  overflow-wrap: break-word;
  overflow-x: clip;
  font-size: 1rem;
  --gutter: clamp(20px, 5vw, 96px);
  --header: 76px;
  --space: clamp(80px, 10vw, 176px);
}
.wrap, .operations-readout { margin-inline: auto; width: min(calc(100% - var(--gutter) * 2), 96rem); }
a, summary, button { font-weight: 600; cursor: pointer; transition: background .2s, color .2s, border-color .2s; }
h1, h2, h3 { font-weight: 650; text-wrap: balance; }
h1 { font-size: clamp(2.9rem, 7.3vw, 8.25rem); line-height: .96; letter-spacing: -.055em; }
h2 { font-size: clamp(2.3rem, 5.2vw, 5.75rem); line-height: 1; letter-spacing: -.05em; max-width: 15ch; }
h3 { font-size: clamp(1.6rem, 2.5vw, 2.6rem); line-height: 1.08; letter-spacing: -.04em; }
section p { line-height: 1.55; }

section[id], .track span { scroll-margin-top: var(--header); }

.landing-bar { position: sticky; top: 0; z-index: 10; background: var(--pl-bg); }
.landing-header, .landing-logo, .landing-actions, .button { display: flex; align-items: center; gap: 16px; }
.landing-header { height: var(--header); justify-content: space-between; }
.landing-logo { min-height: 44px; font-size: 1.4rem; letter-spacing: -.04em; gap: 13px; }
.landing-logo strong { border-left: 1px solid var(--pl-line-strong); padding-left: 13px; line-height: 1.15; }
.landing-toggle { display: none; }
#landing-navigation { display: flex; gap: clamp(22px, 3vw, 48px); }
#landing-navigation a { line-height: 48px; font-size: .96rem; }
#landing-navigation a:hover { color: var(--pl-accent-text); }
.button { display: inline-flex; min-height: 58px; padding: 0 26px; justify-content: center; }
.button svg { width: 20px; flex-shrink: 0; }
.staff { font-size: .94rem; min-height: 44px; padding-inline: 18px; border: 1px solid var(--pl-line-strong); gap: 10px; }
.staff svg { width: 17px; }
.staff:hover { background: var(--pl-fg); color: var(--pl-bg); border-color: var(--pl-fg); }

/* One plate for the whole journey. It stays while the stages pass, and each
   stage floods it with its own colour before drawing its picture. */
.scenes { --screen: calc(100svh - var(--header)); position: relative; height: calc(var(--screen) * 5.4); }
.pin { position: sticky; top: var(--header); isolation: isolate; display: grid; height: var(--screen); overflow: hidden; }
.track { position: absolute; inset: 0; z-index: -1; pointer-events: none; }
.track span { display: block; height: calc(var(--screen) * 1.1); }
.track span:first-child { height: var(--screen); }
.panel { grid-area: 1 / 1; align-self: center; padding-bottom: 72px; color: var(--text); opacity: 0; pointer-events: none; transition: opacity .16s; }
.panel.current { opacity: 1; pointer-events: auto; transition: opacity .4s .42s; }
.panel:first-of-type.current { transition-delay: 0s; }
.panel > * { max-width: 47%; }
.panel h3 { font-size: clamp(2.5rem, 6.2vw, 7rem); line-height: .96; letter-spacing: -.055em; }
.panel p { margin-top: 28px; font-size: clamp(1.1rem, 1.5vw, 1.5rem); line-height: 1.45; }
.panel > p { max-width: min(45%, 38rem); }
.panel small { display: block; margin-top: 24px; font-size: 1rem; }
.landing-actions { flex-wrap: wrap; margin-top: 36px; gap: 12px; }
.primary { background: var(--paper); color: var(--action); }
.primary:hover { background: var(--ink); color: var(--paper); }
.secondary { background: var(--action); border: 1px solid color-mix(in srgb, var(--paper) 60%, transparent); }
.secondary:hover { background: var(--paper); color: var(--action); }
.pin :focus-visible { outline-color: currentColor; }
.stages { grid-area: 1 / 1; align-self: end; display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); color: var(--text); opacity: 0; pointer-events: none; transition: opacity .3s, color .3s .3s; }
.stages.current, .stages:focus-within { opacity: 1; pointer-events: auto; }
.stages a { position: relative; padding-block: 20px 24px; font-size: 1.05rem; }
.stages a::before { content: ''; position: absolute; inset: 0 0 auto; height: 4px; background: currentColor; opacity: .3; transition: opacity .2s; }
.stages a:hover::before, .stages a[aria-current]::before { opacity: 1; }
.scenes.flat, .flat .pin { height: auto; }
.flat .pin { position: static; display: block; }
.flat .panel { width: 100%; padding: 40px var(--gutter); background: var(--ground); opacity: 1; pointer-events: auto; }
.flat .panel > * { max-width: 44rem; }

.operations-readout { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 32px; padding-block: clamp(56px, 6vw, 104px); }
.operations-readout div { display: flex; flex-direction: column-reverse; justify-content: flex-end; gap: 8px; }
dd { font-size: clamp(2.2rem, 4.6vw, 4.75rem); font-weight: 650; line-height: 1; letter-spacing: -.05em; color: var(--pl-accent-text); font-variant-numeric: tabular-nums; }

/* Agents: a real sheet, read line by line, then handed to a person. */
#agentes { background: var(--ink); color: var(--paper); padding-block: clamp(64px, 6.5vw, 120px); }
.agents { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 48px clamp(32px, 6vw, 112px); align-items: end; }
.agents-intro { grid-column: 1 / -1; display: flex; flex-wrap: wrap; align-items: end; justify-content: space-between; gap: 24px 48px; }
.agents-intro p { max-width: 30rem; font-size: 1.15rem; }
.agents-sheet { grid-row: 2; }
.examples { align-self: stretch; display: flex; flex-direction: column; }
.examples button { display: flex; align-items: center; justify-content: space-between; gap: 16px; width: 100%; padding: 22px 0; border-bottom: 1px solid color-mix(in srgb, var(--paper) 30%, transparent); font-size: clamp(1.35rem, 2.2vw, 2.2rem); letter-spacing: -.035em; text-align: left; color: color-mix(in srgb, var(--paper) 66%, var(--ink)); }
.examples button svg { width: 28px; flex: none; opacity: 0; translate: -12px; transition: opacity .2s, translate .2s; }
.examples button:hover { color: var(--paper); }
.examples button[aria-pressed=true] { color: var(--paper); border-color: var(--paper); }
.examples button[aria-pressed=true] svg { opacity: 1; translate: 0; }
.examples p { margin-top: auto; padding-top: 32px; max-width: 34rem; font-size: 1.1rem; }
#agentes :focus-visible { outline-color: var(--paper); }

/* The portal: what the client can do beside the conversation it happens in. */
#clientes { padding-block: clamp(64px, 7.5vw, 136px); background: color-mix(in srgb, var(--action) 24%, var(--paper)); color: var(--ink); }
.thread { margin-top: clamp(40px, 5vw, 80px); }
.thread li { display: grid; grid-template-columns: minmax(0, 5fr) minmax(0, 7fr); gap: 24px clamp(32px, 6vw, 112px); padding-block: clamp(32px, 3.4vw, 56px); border-top: 1px solid color-mix(in srgb, var(--ink) 26%, transparent); }
.thread h3 + p { margin-top: 14px; max-width: 30rem; font-size: 1.15rem; }
.messages { display: flex; flex-direction: column; align-items: flex-start; gap: 12px; }
.messages p { max-width: min(38rem, 90%); padding: 22px 28px; background: var(--paper); font-size: clamp(1.15rem, 1.9vw, 1.95rem); line-height: 1.25; letter-spacing: -.02em; }
.messages .client { align-self: flex-end; background: var(--action); color: var(--paper); }
.messages .file { display: flex; align-items: center; gap: 14px; background: var(--ink); color: var(--paper); font-weight: 600; }
.messages svg { width: 1.4em; height: 1.4em; flex: none; }

#perguntas { padding-block: var(--space); }
#perguntas h2 { margin-bottom: clamp(32px, 4vw, 64px); }
details { border-top: 1px solid var(--pl-line); }
details:last-child { border-bottom: 1px solid var(--pl-line); }
summary { display: flex; align-items: center; justify-content: space-between; gap: 24px; padding: 24px 8px 24px 0; font-size: clamp(1.2rem, 1.9vw, 1.85rem); line-height: 1.2; letter-spacing: -.03em; list-style: none; }
summary::-webkit-details-marker { display: none; }
summary:hover { color: var(--pl-accent-text); }
summary svg { width: 26px; flex: none; transition: rotate .25s var(--pl-ease); }
details[open] summary svg { rotate: 45deg; }
details p { max-width: 44rem; padding-bottom: 32px; font-size: 1.1rem; color: var(--pl-muted); }

/* Two ways in, one for each reader of this page. */
footer { display: grid; grid-auto-flow: column; grid-auto-columns: minmax(0, 1fr); }
.door { position: relative; isolation: isolate; overflow: hidden; display: flex; flex-direction: column; justify-content: space-between; min-height: clamp(20rem, 42vw, 44rem); padding: clamp(28px, 3.4vw, 56px) var(--gutter); transition: color .3s .25s; }
.door span { max-width: 45%; font-size: 1.25rem; line-height: 1.3; }
.door strong { display: flex; align-items: flex-end; justify-content: space-between; gap: 16px; font-size: clamp(2.2rem, 4.8vw, 5.4rem); font-weight: 650; line-height: 1; letter-spacing: -.055em; }
.door svg { width: .9em; height: .9em; flex: none; transition: translate .25s var(--pl-ease); }
.door:hover svg { translate: 6px -6px; }
.door:focus-visible { outline-color: currentColor; outline-offset: -8px; }

@media (width < 61.75rem) {
  .landing-toggle { display: inline-grid; }
  .landing-logo { margin-right: auto; }
  #landing-navigation { display: none; position: absolute; top: 100%; left: 0; width: 100%; padding: 0 var(--gutter) 16px; gap: 0; background: var(--pl-bg); border-bottom: 1px solid var(--pl-line); }
  #landing-navigation.open { display: grid; }
  #landing-navigation a { border-top: 1px solid var(--pl-line); }
  .scenes:not(.flat) .panel { align-self: start; padding: clamp(28px, 5svh, 72px) 0 0; }
  .panel > *, .panel > p { max-width: 40rem; }
  .panel p { margin-top: 16px; }
  .panel small { margin-top: 14px; }
  .landing-actions { margin-top: 24px; }
  .agents { grid-template-columns: minmax(0, 1fr); gap: 40px; }
  .agents-sheet { grid-row: auto; }
}
@media (width < 48rem) {
  .landing-shell { --header: 68px; }
  .landing-logo { font-size: 1.15rem; gap: 8px; }
  .landing-logo .brand-mark { max-width: 48px; }
  .landing-logo strong { padding-left: 8px; }
  .landing-header { gap: 8px; }
  .staff { font-size: .85rem; padding-inline: 12px; }
  .landing-actions { gap: 8px; }
  .button:not(.staff) { min-height: 52px; padding-inline: 14px; gap: 9px; font-size: .95rem; }
  .stages a { padding-block: 12px 14px; font-size: .84rem; }
  .operations-readout { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .thread li { grid-template-columns: minmax(0, 1fr); }
  footer { grid-auto-flow: row; }
}
@media (width < 25rem) { .staff svg { display: none; } }
@media (prefers-reduced-motion: no-preference) {
  .landing-shell { interpolate-size: allow-keywords; }
  details::details-content { height: 0; overflow: clip; transition: height .3s var(--pl-ease), content-visibility .3s allow-discrete; }
  details[open]::details-content { height: auto; }
  /* The conversation is written as it is read, each message from its own side. */
  @supports (animation-timeline: view()) {
    .messages p { animation: said linear both; animation-timeline: view(); animation-range: entry 20% cover 26%; --from: -48px; }
    .messages .client { --from: 48px; }
  }
  @keyframes said { from { opacity: 0; translate: var(--from) 0; } }
}
@media (prefers-reduced-motion: reduce) {
  a, button, summary, svg, .panel, .stages, .door { transition: none !important; }
}
</style>
