<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { Link, router, usePage } from '@inertiajs/vue3'
import {
  ArrowLeft, ArrowRight, ArrowUpRight, BookOpen, Check, CircleCheck, ClipboardCheck,
  Compass, FlaskConical, NotebookPen, Package, Pause, Receipt, RotateCcw, Settings2,
} from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import LaboratoryIllustration from '@/Components/plano/LaboratoryIllustration.vue'
import PendingLaboratory from '@/Components/PendingLaboratory.vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import { usePermission } from '@/Composables/usePermissions'
import { laboratorySetupSteps } from '@/Support/laboratory-setup.mjs'
import { guideTracks, guideTopics } from '@/Support/laboratory-guide.mjs'

defineOptions({ layout: Layout })
const props = defineProps({ paths: Object, guide: Object, coverage: Object, setup: Object, confirmsTwoFactorAuthentication: Boolean })
const page = usePage()
const { hasPermission } = usePermission()
const lab = computed(() => page.props.laboratory.active_lab)
const user = computed(() => page.props.auth.user)
const firstName = computed(() => user.value.name.trim().split(/\s+/).find(part => /^\p{L}/u.test(part)))
const icons = { start: Compass, samples: FlaskConical, quality: ClipboardCheck, inventory: Package, commercial: Receipt, admin: Settings2 }
const identityLabels = { laboratory: 'Laboratório', address: 'Morada', director: 'Direcção', email: 'Correio electrónico' }
const tracks = computed(() => Object.keys(icons).filter(key => props.paths[key]))
const path = computed(() => props.guide?.path)
const track = computed(() => guideTracks[path.value])
const topics = computed(() => {
  if (path.value === 'quality') return Object.fromEntries(laboratorySetupSteps(props.coverage, props.coverage).map(step => [step.id, step]))
  if (path.value !== 'start' || hasPermission('view_samples')) return guideTopics
  return {
    ...guideTopics,
    today: {
      title: 'Explore as suas áreas',
      lead: 'A página Hoje apresenta as áreas disponíveis para a sua função neste laboratório.',
      route: 'dashboard', action: 'Ver as minhas áreas',
      tasks: [
        'Consulte os atalhos e os avisos. Se faltar uma área de trabalho, confirme o laboratório activo.',
        'Para alterar as suas permissões, contacte o responsável pelo acesso no laboratório.',
      ],
    },
  }
})
const steps = computed(() => props.paths[path.value])
const reviewed = key => props.guide?.seen[key] ?? []
const pathOptions = computed(() => tracks.value.map(key => ({
  value: key, label: guideTracks[key].title + ' · ' + reviewed(key).length + '/' + props.paths[key].length,
})))
const seen = computed(() => reviewed(path.value))
const current = computed(() => props.guide?.step)
const step = computed(() => topics.value[current.value])
const index = computed(() => steps.value.indexOf(current.value))
const following = computed(() => tracks.value.find(key => reviewed(key).length < props.paths[key].length))
const remaining = computed(() => steps.value.filter(id => !seen.value.includes(id) && id !== current.value))
const heading = ref(null)
const saving = ref(false)
const error = ref('')
const practising = ref(false)
const answer = ref(null)
const feedback = ref(null)
watch(answer, () => feedback.value?.scrollIntoView({ block: 'nearest', behavior: 'instant' }), { flush: 'post' })

async function openPage(exercise) {
  practising.value = exercise
  answer.value = null
  await nextTick()
  heading.value?.focus({ preventScroll: true })
  heading.value?.scrollIntoView({ block: 'nearest', behavior: 'instant' })
}

function change(operation, target = path.value, topic = null) {
  if (saving.value) return
  saving.value = true
  error.value = ''
  router.patch(route('users.guide.update'), {
    lab_id: lab.value.id, revision: props.guide.revision, operation, path: target, step: topic,
  }, {
    replace: true,
    preserveScroll: operation !== 'pause',
    preserveState: true,
    onSuccess: () => openPage(false),
    onError: errors => { error.value = Object.values(errors)[0] },
    onFinish: () => { saving.value = false },
  })
}
</script>

<template>
  <div class="pl-page guide">
    <PageHeader title="Primeiros passos" :trail="[{ title: 'Primeiros passos' }]">
      <template v-if="guide" #actions>
        <button type="button" class="ds-button ds-button-secondary" :disabled="saving" @click="change('pause')">
          <Pause aria-hidden="true" />Guardar e sair
        </button>
      </template>
    </PageHeader>

    <PendingLaboratory v-if="!guide" />
    <template v-else>
      <nav class="guide-tracks" aria-label="Percursos disponíveis">
        <button v-for="key in tracks" :key="key" type="button" :aria-current="path === key ? 'true' : undefined"
          :disabled="saving" :data-track="key" @click="path === key ? openPage(false) : change('select', key)">
          <component :is="icons[key]" aria-hidden="true" />{{ guideTracks[key].title }}
          <span class="guide-counter">{{ reviewed(key).length }}/{{ paths[key].length }}</span>
        </button>
      </nav>
      <div class="guide-picker">
        <span id="guide-path">Percurso</span>
        <BaseSelect :model-value="path" :options="pathOptions" aria-labelledby="guide-path" :disabled="saving" @update:model-value="change('select', $event)" />
      </div>

      <div v-if="error" role="alert" class="pl-banner pl-banner-bad">
        {{ error }}
        <Link :href="route('users.guide')" class="underline">Reabrir guia</Link>
      </div>
      <div class="guide-book" :aria-busy="saving">
        <nav class="guide-index" :aria-label="'Passos de ' + track.title">
          <div class="guide-overview">
            <p>Progresso geral <span>{{ guide.read }} de {{ guide.total }}</span></p>
            <progress :max="guide.total" :value="guide.read" aria-label="Passos lidos em todos os percursos" />
          </div>
          <ol>
            <li v-for="(id, position) in steps" :key="id">
              <button type="button" :aria-current="!practising && current === id ? 'step' : undefined" :disabled="saving"
                @click="id === current ? openPage(false) : change('select', path, id)">
                <span class="guide-number" :class="{ 'is-read': seen.includes(id) }">
                  <Check v-if="seen.includes(id)" aria-hidden="true" />
                  <span :class="{ 'sr-only': seen.includes(id) }">{{ position + 1 }}</span>
                </span>
                <span class="max-[881px]:sr-only">{{ topics[id].title }}<span v-if="seen.includes(id)" class="sr-only">, lido</span></span>
              </button>
            </li>
          </ol>
          <button type="button" class="guide-try" :aria-current="practising || !step ? 'step' : undefined" :disabled="saving"
            @click="openPage(Boolean(step))">
            <NotebookPen aria-hidden="true" /><span class="max-[439px]:sr-only">Praticar</span>
          </button>
        </nav>
        <article class="guide-sheet" aria-labelledby="guide-title">
          <div class="guide-section">
            <p class="guide-kicker" role="status">
              <template v-if="saving">A guardar…</template>
              <template v-else-if="practising">{{ track.title }} · Exercício opcional</template>
              <template v-else-if="step">Passo {{ index + 1 }} de {{ steps.length }}</template>
              <template v-else>{{ track.title }} · {{ seen.length }} de {{ steps.length }} lidos</template>
            </p>
            <h2 id="guide-title" ref="heading" tabindex="-1" class="pl-d2">{{ practising ? track.exercise : step?.title ?? 'Percurso revisto' }}</h2>
            <template v-if="step && !practising">
              <p v-if="step.lead" class="guide-lead">
                <span v-if="current === 'laboratory' && firstName">Olá, {{ firstName }}. </span>{{ step.lead }}
              </p>
              <div v-if="current === 'laboratory'" class="guide-site guide-lab">
                <div>
                  <p>Laboratório activo</p>
                  <strong>{{ lab.name }}</strong>
                  <p v-if="lab.network_name">{{ lab.network_name }}</p>
                </div>
                <LaboratoryIllustration />
              </div>
              <dl v-else-if="current === 'account'" class="guide-account">
                <div>
                  <dt>Correio electrónico</dt>
                  <dd>{{ user.email_verified_at ? 'Verificado' : 'Por verificar' }}</dd>
                </div>
                <div v-if="page.props.fortify?.canManageTwoFactorAuthentication">
                  <dt>Autenticação de dois factores</dt>
                  <dd>{{ confirmsTwoFactorAuthentication ? 'Activa' : user.two_factor_secret ? 'Por confirmar' : 'Por configurar' }}</dd>
                </div>
              </dl>
              <dl v-else-if="setup && current === 'identity'" class="guide-account">
                <div v-for="(label, key) in identityLabels" :key="key">
                  <dt>{{ label }}</dt>
                  <dd>{{ setup[key] ? 'Preenchido' : 'Por preencher' }}</dd>
                </div>
              </dl>
              <div v-else-if="setup" class="guide-site">
                <Settings2 aria-hidden="true" />
                <div v-if="current === 'team'">
                  <p>{{ lab.name }} · Contas activas com correio verificado</p>
                  <strong>{{ setup.verified }} de {{ setup.active }}</strong>
                </div>
                <div v-else-if="current === 'intake'">
                  <p>{{ lab.name }} · Validação da recepção</p>
                  <strong>{{ setup.qualified ? 'Qualificação activa' : 'Sem qualificação activa' }}</strong>
                  <p>{{ setup.qualified ? 'Confira o departamento autorizado antes de registar.' : 'Pode explorar o formulário. Para registar, fale com o responsável técnico.' }}</p>
                </div>
                <div v-else-if="current === 'signing'">
                  <p>Par de chaves do sistema</p>
                  <strong>{{ setup.verified ? 'Verificado' : 'Verificação pendente' }}</strong>
                </div>
                <div v-else-if="current === 'templates'">
                  <p>Tipos de documento com modelo predefinido activo</p>
                  <strong>{{ setup.defaults }}</strong>
                </div>
              </div>
              <div v-else-if="step.detail" class="guide-site">
                <ClipboardCheck aria-hidden="true" />
                <div><p>{{ lab.name }}</p><strong>{{ step.detail }}</strong></div>
              </div>
              <ul class="guide-tasks">
                <li v-for="task in step.tasks" :key="task">{{ task }}</li>
              </ul>
              <Link v-if="step.route && (!step.permission || hasPermission(step.permission))" :href="route(step.route, { ...step.params, guia: 1 })" class="pl-acc guide-link">
                {{ step.action }}<ArrowUpRight aria-hidden="true" />
              </Link>
              <p v-else-if="step.permission" class="guide-note">Peça ao responsável da área que confirme estes registos consigo.</p>
              <Link v-if="current === 'account' && page.props.fortify?.canManageTwoFactorAuthentication"
                :href="route('users.security', { guia: 1 }) + '#two-factor'" class="pl-acc guide-link">
                {{ confirmsTwoFactorAuthentication ? 'Rever' : 'Configurar' }} dois factores<ArrowUpRight aria-hidden="true" />
              </Link>
            </template>
            <template v-else>
              <p v-if="!practising" class="guide-lead">
                {{ following ? 'Leu todos os passos deste percurso.' : 'Leu todos os passos disponíveis para a sua função.' }}
                Pode praticar com este exemplo ou continuar.
              </p>
              <p class="guide-note">Exemplo com dados fictícios. A sua resposta não será guardada.</p>
              <dl class="guide-example">
                <div v-for="(value, label) in track.example" :key="label"><dt>{{ label }}</dt><dd>{{ value }}</dd></div>
              </dl>
              <fieldset class="guide-practice">
                <legend>{{ track.question }}</legend>
                <label v-for="(choice, value) in track.choices" :key="value">
                  <RadioInput v-model="answer" name="practice" :value="value" />{{ choice }}
                </label>
                <p v-if="answer !== null" ref="feedback" class="guide-reply" role="status">
                  <strong v-if="answer === track.correct"><CircleCheck aria-hidden="true" />Decisão correcta.</strong>
                  <strong v-else>Reveja a escolha.</strong>
                  {{ track.explanation }}
                </p>
              </fieldset>
            </template>
          </div>
          <footer class="guide-actions">
            <button v-if="practising" type="button" class="ds-button ds-button-secondary" @click="openPage(false)">
              <ArrowLeft aria-hidden="true" />Voltar ao passo {{ index + 1 }}
            </button>
            <button v-else-if="index > 0" type="button" class="ds-button ds-button-secondary" :disabled="saving" @click="change('select', path, steps[index - 1])">
              <ArrowLeft aria-hidden="true" />Anterior
            </button>
            <button v-if="step && !practising" type="button" data-review-step class="ds-button ds-button-primary" :disabled="saving" @click="change('review', path, current)">
              {{ remaining.length ? 'Marcar como lido' : 'Concluir leitura' }}<ArrowRight aria-hidden="true" />
            </button>
            <template v-else-if="!step">
              <button type="button" class="ds-button ds-button-secondary" :disabled="saving" @click="change('restart')">
                <RotateCcw aria-hidden="true" />Reler
              </button>
              <button v-if="following" type="button" class="ds-button ds-button-primary" :disabled="saving" @click="change('select', following)">
                {{ guideTracks[following].title }}<ArrowRight aria-hidden="true" />
              </button>
              <Link v-else :href="route('dashboard')" class="ds-button ds-button-primary">Ir para Hoje<ArrowRight aria-hidden="true" /></Link>
            </template>
          </footer>
        </article>
      </div>
    </template>
    <footer class="guide-foot">
      <p>O guia guarda apenas a sua leitura. A qualificação e a autorização para trabalhar são avaliadas separadamente.</p>
      <Link :href="route('users.help')" class="pl-acc guide-link"><BookOpen aria-hidden="true" />Manual operacional</Link>
    </footer>
  </div>
</template>

<style scoped>
.guide { max-width: 1280px; margin-inline: auto; overflow-wrap: anywhere; font-size: var(--type-body); }
.guide-foot, .guide-actions, .guide-tracks, .guide-link, .guide-site, .guide-reply strong { display: flex; align-items: center; gap: 12px; }
.guide-foot, .guide-actions { flex-wrap: wrap; justify-content: space-between; }
.guide svg { width: 16px; height: 16px; flex: none; }
.guide-tracks { flex-wrap: wrap; gap: 4px 16px; margin-bottom: 24px; border-bottom: 1px solid var(--pl-line); }
.guide-tracks button, .guide-index button, .guide-practice label {
  display: flex; gap: 8px; min-height: 48px; align-items: center; text-align: left; color: var(--pl-muted); cursor: pointer;
}
.guide-tracks button { font-weight: 600; border-bottom: 2px solid transparent; }
.guide-tracks button[aria-current] { color: var(--pl-accent-text); border-color: currentColor; }
.guide-tracks button:hover, .guide-index button:hover { color: var(--pl-accent-text); }
.guide-counter, .guide-kicker, .guide-number { font: 500 var(--type-caption)/1.5 var(--pl-mono); }
.guide-picker { display: none; }
.guide-book { display: grid; grid-template-columns: minmax(208px, 26%) minmax(0, 1fr); border: 1px solid var(--pl-line); }
.guide-index { background: var(--pl-layer); padding: 32px 16px; border-inline-end: 1px solid var(--pl-line); }
.guide-overview { margin: 0 12px 20px; }
.guide-overview p { display: flex; align-items: center; gap: 4px; flex-wrap: wrap; justify-content: space-between; font-weight: 600; }
.guide-overview span { font: 500 var(--type-caption)/1.5 var(--pl-mono); color: var(--pl-muted); }
.guide-overview progress { display: block; width: 100%; height: 4px; margin-top: 12px; border: none; appearance: none; background-color: var(--pl-line); }
.guide-overview progress::-webkit-progress-bar { background-color: var(--pl-line); }
.guide-overview progress::-webkit-progress-value { background-color: var(--pl-accent); }
.guide-overview progress::-moz-progress-bar { background-color: var(--pl-accent); }
.guide-index li { position: relative; }
.guide-index li:not(:last-child)::before { content: ''; position: absolute; inset: 50% auto -50% 24px; width: 1px; background: var(--pl-line-strong); pointer-events: none; }
.guide-index button { width: 100%; padding: 12px; gap: 12px; font-weight: 500; }
.guide-index button:hover { background: var(--pl-bg); }
.guide-index button[aria-current] { background: var(--pl-bg); color: var(--pl-accent-text); font-weight: 700; box-shadow: inset 2px 0 currentColor; }
.guide-index .guide-try { color: var(--pl-accent-text); margin-top: 12px; font-weight: 600; }
.guide-try svg { margin-inline: 4px; }
.guide-number { position: relative; display: grid; place-items: center; flex: none; width: 24px; height: 24px; background: var(--pl-bg); border: 1px solid var(--pl-line-strong); }
.guide-number.is-read { color: var(--pl-ok); border-color: currentColor; }
[aria-current] .guide-number { background: var(--pl-accent); color: var(--pl-accent-ink); border-color: var(--pl-accent); }
.guide-sheet { display: flex; flex-direction: column; min-width: 0; }
.guide-section { padding: 32px 40px; flex: 1; max-width: 92ch; }
.guide-kicker { color: var(--pl-accent-text); margin-bottom: 8px; }
#guide-title { scroll-margin-top: 32px; }
#guide-title:focus { outline: none; }
.guide-lead, .guide-tasks, .guide-practice { font-size: var(--type-lead); line-height: 1.5; }
.guide-lead { margin-top: 12px; color: var(--pl-muted); }
.guide-site { margin-top: 24px; padding: 16px 20px; gap: 16px; background: var(--pl-layer); border-left: 4px solid var(--pl-accent); }
.guide-site svg { width: 32px; height: 32px; color: var(--pl-accent-text); stroke-width: 1.5; }
.guide-site strong { display: block; font-size: var(--type-lead); margin-block: 4px; }
.guide-site p, .guide-foot, .guide-note { color: var(--pl-muted); }
.guide-lab { background: var(--ink); color: var(--paper); border: 1px solid var(--pl-line); padding: 0 20px; }
.guide-lab div { flex: 1; padding-block: 20px; }
.guide-lab p { color: color-mix(in srgb, var(--paper) 80%, var(--ink)); }
.guide-lab strong { font-size: var(--type-section); line-height: 1.25; }
.guide-lab svg { width: 36%; height: auto; color: var(--paper); stroke-width: 1; }
.guide-account, .guide-example { display: grid; border: 1px solid var(--pl-line); margin-top: 16px; }
.guide-account div { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 4px 16px; padding: 12px 16px; }
.guide-account div + div { border-top: 1px solid var(--pl-line); }
.guide-example { grid-template-columns: repeat(2, minmax(0, 1fr)); background: var(--pl-layer); }
.guide-example div { padding: 16px; }
.guide-example div + div { border-inline-start: 1px solid var(--pl-line); }
.guide dt { color: var(--pl-muted); }
.guide dd { font-weight: 600; }
.guide-example dd { font-size: var(--type-lead); margin-top: 4px; font-variant-numeric: tabular-nums; }
.guide-tasks { list-style: square; padding-left: 20px; margin-top: 24px; }
.guide-tasks li { padding-left: 4px; }
.guide-tasks li + li, .guide-note { margin-top: 12px; }
.guide-tasks li::marker { color: var(--pl-accent-text); }
.guide-link { display: inline-flex; min-height: 44px; gap: 8px; }
.guide-section .guide-link { margin-top: 16px; margin-inline-end: 24px; }
.guide-actions { padding: 16px 40px; border-top: 1px solid var(--pl-line); }
.guide-actions .ds-button-primary { margin-inline-start: auto; }
.guide-foot { margin-top: 16px; }
.guide-foot p { max-width: 68ch; }
.guide-practice { margin-top: 24px; }
.guide-practice legend { font-weight: 600; margin-bottom: 12px; }
.guide-practice label { padding: 12px; border: 1px solid var(--pl-line); gap: 12px; }
.guide-practice label:hover { background-color: var(--pl-layer); }
.guide-practice label:has(:checked) { border-color: var(--pl-accent); color: var(--pl-fg); background: color-mix(in srgb, var(--pl-accent) 6%, var(--pl-bg)); }
.guide-practice label + label { margin-top: 8px; }
.guide-practice :deep(.ds-radio) { flex: none; accent-color: var(--pl-accent); }
.guide-reply { padding: 16px; background: var(--pl-layer); margin-top: 12px; }
.guide-reply strong { margin-bottom: 4px; gap: 8px; }
.guide-reply svg { color: var(--pl-ok); }
@media (max-width: 1152px) {
  .guide-picker { display: flex; align-items: center; gap: 12px; font-weight: 600; margin-bottom: 16px; }
  .guide-picker :deep(.ds-field-group) { flex: 1; }
  .guide-tracks { display: none; }
  .guide-index { padding-inline: 8px; }
  .guide-section, .guide-actions { padding-inline: 24px; }
}
@media (max-width: 880px) {
  .guide-book { display: block; }
  .guide-index { display: flex; align-items: center; padding: 4px 8px; gap: 8px; border: none; border-bottom: 1px solid var(--pl-line); }
  .guide-index ol { display: flex; flex: 1; align-items: center; }
  .guide-index li { flex: 1; }
  .guide-index li:not(:last-child)::before { inset: 50% -50% auto 50%; width: auto; height: 1px; }
  .guide-index button { justify-content: center; padding: 4px; }
  .guide-index button[aria-current] { background: transparent; box-shadow: none; }
  .guide-index .guide-try { width: auto; min-width: 44px; gap: 4px; margin: 0; }
  .guide-index .guide-try[aria-current] { background-color: var(--pl-bg); }
  .guide-overview { display: none; }
  .guide :deep(.pl-page-head) { flex-flow: row wrap; align-items: center; margin-bottom: 16px; gap: 12px; }
  .guide :deep(.pl-page-actions .ds-button) { padding-inline: 12px; gap: 8px; }
  .guide-section { padding: 20px 16px; }
  .guide-actions { padding: 12px 16px; gap: 8px; }
  .guide-actions .ds-button { padding-inline: 12px; gap: 8px; min-height: 44px; }
  .guide-site:not(.guide-lab) { padding: 12px; gap: 12px; }
  .guide-site:not(.guide-lab) svg { width: 24px; height: 24px; }
  .guide-site, .guide-tasks { margin-top: 16px; }
  .guide-lab { padding: 0 12px; gap: 8px; }
  .guide-lab div { padding-block: 12px; }
  .guide-lab strong { font-size: var(--type-lead); }
  .guide-lab p { font-size: var(--type-caption); }
  .guide-lab svg { width: 32%; stroke-width: 1.5; }
  .guide-section .guide-link { margin-top: 8px; }
  .guide-example div { padding: 12px; }
}
@media (max-width: 880px) and (min-height: 600px) {
  .guide-index { position: sticky; top: var(--topbar-height); z-index: 10; }
  #guide-title { scroll-margin-top: calc(64px + 32px); }
  .guide-sheet :is(a, button, .guide-reply) { scroll-margin-top: 64px; }
}
@media (max-width: 359px) {
  .guide-actions .ds-button { width: 100%; justify-content: center; }
}
</style>
