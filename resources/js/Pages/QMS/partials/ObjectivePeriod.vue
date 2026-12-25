<script setup>
import LinkedImprovements from '@/Components/LinkedImprovements.vue'
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight, FilePlus2, Link2, Paperclip } from '@lucide/vue'
import ObjectiveDeadlines from './ObjectiveDeadlines.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { amount, comparison, objectiveTone, periodAction, periodName } from '@/Support/objectives.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  linkedImprovements: { type: Array, default: () => [] },
  objective: { type: Object, required: true }, period: { type: Object, required: true },
  canManage: Boolean, canWork: Boolean, canLink: Boolean, canOpenCase: Boolean,
})
const emit = defineEmits(['open'])
const active = computed(() => props.objective.status === 'active' && props.canWork)
const follow = computed(() => props.period.follow_up)
const action = computed(() => periodAction(props.period, props.objective, props.canManage, props.canWork))
const manual = computed(() => props.objective.source === 'manual')
const attachments = computed(() => props.objective.events.filter(event => event.period_start === props.period.start).flatMap(event => event.files))
const canCreate = computed(() => props.canOpenCase && !props.period.sources.some(item => item.type === 'non_conformity'))
const caseUrl = computed(() => route('vap_non_conformities.create', { quality_objective: props.objective.id, period_start: props.period.start }))
function open(key, source = null) {
  emit('open', key, props.period, source)
}
</script>

<template>
  <div class="grid min-w-0 gap-4 border-t border-[var(--pl-line)] bg-[var(--pl-layer)] p-4 text-sm wrap-anywhere sm:p-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div class="grid min-w-0 gap-1">
        <p class="font-semibold">{{ formatDate(period.from) }} a {{ formatDate(period.end) }}</p>
        <p v-if="period.value != null">{{ amount(period.value, objective.unit) }} · {{ comparison(objective, period.value) }}</p>
        <p v-if="period.detail" class="text-[var(--pl-muted)]">{{ period.detail }}</p>
        <p v-if="period.recorded_by" class="text-xs text-[var(--pl-muted)]">{{ period.recorded_by }} · {{ formatDate(period.recorded_at, true) }}</p>
      </div>
      <div v-if="active" class="flex flex-wrap gap-2">
        <button v-if="action" type="button" class="ds-button ds-button-primary" @click="open(action[0])">{{ action[1] }}</button>
        <button v-if="canManage && period.stage === 'missing'" type="button" class="ds-button ds-button-secondary" @click="open('document_gap')">Justificar falta</button>
        <button v-if="objective.can_measure && action?.[0] !== 'measure'" type="button" class="ds-button ds-button-secondary" @click="open('measure')">
          {{ manual ? (period.value == null ? 'Registar valor' : 'Rever medição') : period.note ? 'Alterar nota' : 'Anotar' }}
        </button>
      </div>
    </div>
    <div v-if="objective.can_view_ratings" class="flex flex-wrap gap-4">
      <Link :href="route('ratings.index', { tab: 'trends', start_date: period.from, end_date: period.end })" class="ds-link">Analisar satisfação no período <ArrowUpRight aria-hidden="true" /></Link>
      <Link v-if="period.value != null" :href="route('ratings.index', { scope: objective.source === 'low_ratings' ? 'low' : 'unsatisfied', start_date: period.from, end_date: period.end })" class="ds-link">
        {{ objective.source === 'low_ratings' ? 'Ver pontuações baixas' : 'Ver respostas abaixo do critério' }} <ArrowUpRight aria-hidden="true" />
      </Link>
    </div>
    <LinkedImprovements :items="linkedImprovements" source-type="quality_objective" :source-id="objective.id" :period="period.start" />
    <ObjectiveDeadlines v-if="objective.can_view_deadlines && (period.value != null || period.drift)" :key="period.period_revision" :objective="objective" :period="period" />
    <p v-if="period.absence_reason" class="whitespace-pre-line"><strong>Justificação</strong> · {{ period.absence_reason }}</p>
    <p v-if="period.note" class="whitespace-pre-line">{{ period.note }}</p>
    <p v-if="period.drift" class="pl-banner pl-banner-bad">Os dados mudaram após o encerramento. O valor actual é {{ amount(period.live.value, objective.unit) }}. O registo acima mantém o resultado original.</p>
    <p v-if="period.stage === 'plan'" class="text-[var(--pl-muted)]">Registe a causa, atribua uma resposta e defina como será verificada. Se o desvio exigir investigação, associe uma acção ou abra uma não conformidade.</p>
    <template v-if="follow">
      <div class="flex flex-wrap items-center justify-between gap-2 border-t border-[var(--pl-line)] pt-3">
        <div class="flex flex-wrap items-center gap-2"><h4 class="font-semibold">Resposta ao desvio</h4><StatusChip :tone="objectiveTone(period.stage)">{{ period.label }}</StatusChip></div>
        <button v-if="active && canManage && ['verify', 'recheck'].includes(period.stage) && action?.[0] !== 'reassign'" type="button" class="ds-link" @click="open('reassign')">Reatribuir verificação</button>
        <button v-if="active && canManage && ['implement', 'recheck'].includes(period.stage) && action?.[0] !== 'plan'" type="button" class="ds-link" @click="open('plan')">Rever plano</button>
      </div>
      <dl class="grid gap-4 sm:grid-cols-2">
        <div><dt class="pl-k">Causa e impacto</dt><dd class="mt-1 whitespace-pre-line">{{ follow.analysis }}</dd></div>
        <div><dt class="pl-k">Plano de recuperação</dt><dd class="mt-1 whitespace-pre-line">{{ follow.action_plan }}</dd></div>
        <div>
          <dt class="pl-k">Execução</dt>
          <dd class="mt-1">{{ follow.owner || 'Por reatribuir' }} · Até {{ formatDate(follow.due_on) }}</dd>
          <dd v-if="follow.implementation" class="mt-2 whitespace-pre-line">{{ follow.implementation }}<span class="mt-1 block text-xs text-[var(--pl-muted)]">{{ follow.implemented_by }} · {{ formatDate(follow.implemented_at, true) }}</span></dd>
        </div>
        <div>
          <dt class="pl-k">Verificação</dt>
          <dd class="mt-1">{{ follow.reviewer || 'Por reatribuir' }} · Até {{ formatDate(follow.verify_on) }}</dd>
          <dd class="mt-2 whitespace-pre-line">{{ follow.criterion }}</dd>
        </div>
        <div v-if="follow.verification" class="sm:col-span-2">
          <dt class="pl-k">{{ period.stage === 'recheck' ? 'Verificação anterior' : 'Resultado da verificação' }}</dt>
          <dd class="mt-1 whitespace-pre-line">{{ follow.verification }}</dd>
          <dd v-if="follow.confirmation_start" class="mt-1">Medição de {{ periodName(follow.confirmation_start, objective.frequency) }}</dd>
          <dd class="mt-1 text-xs text-[var(--pl-muted)]">{{ follow.verified_by }} · {{ formatDate(follow.verified_at, true) }}</dd>
        </div>
      </dl>
      <p v-if="period.unavailable && active" class="pl-banner">A pessoa designada já não tem o acesso necessário. Reveja a atribuição.</p>
      <p v-if="period.stage === 'recheck'" class="pl-banner pl-banner-bad">A evidência ou um registo associado mudou. É necessária uma nova verificação.</p>
    </template>
    <div v-if="period.sources.length || (canLink && active && period.pending)" class="grid gap-3 border-t border-[var(--pl-line)] pt-3">
      <h4 class="font-semibold">Não conformidades e acções correctivas</h4>
      <ul v-if="period.sources.length" class="grid gap-2">
        <li v-for="(item, index) in period.sources" :key="index" class="flex flex-wrap items-center justify-between gap-2">
          <div class="min-w-0 flex-1">
            <Link v-if="item.url" :href="item.url" class="ds-link">{{ item.reference }} · {{ item.title }} <ArrowUpRight aria-hidden="true" class="inline size-3.5" /></Link>
            <p v-else>{{ item.restricted ? 'Acesso reservado' : 'Registo indisponível' }}</p>
            <p v-if="item.state" class="text-xs text-[var(--pl-muted)]">{{ item.state }} · {{ item.ready ? 'Condição cumprida' : 'Aguarda conclusão' }}</p>
          </div>
          <button v-if="canLink && active && period.pending && !item.restricted" type="button" class="ds-link text-xs" @click="open('unlink', item)">Retirar ligação</button>
        </li>
      </ul>
      <p v-if="period.blocked" class="text-sm text-[var(--pl-muted)]">Confirme a eficácia da acção ou conclua o dossier associado antes de validar a resposta.</p>
      <div v-if="active && period.pending" class="flex flex-wrap items-center gap-x-5 gap-y-2">
        <button v-if="canLink" type="button" class="ds-link inline-flex items-center gap-1.5" @click="open('link')"><Link2 class="size-4" aria-hidden="true" /> Associar registo</button>
        <Link v-if="canCreate" :href="caseUrl" class="ds-link inline-flex items-center gap-1.5"><FilePlus2 class="size-4" aria-hidden="true" /> Abrir não conformidade</Link>
        <button v-if="period.blocked && period.can_verify" type="button" class="ds-link" @click="open('rework')">Devolver para revisão</button>
      </div>
    </div>
    <ul v-if="attachments.length" class="grid gap-2">
      <li v-for="file in attachments" :key="file.url"><a :href="file.url" class="ds-link inline-flex items-center gap-2"><Paperclip class="size-4 shrink-0" aria-hidden="true" /> {{ file.name }}</a></li>
    </ul>
  </div>
</template>
