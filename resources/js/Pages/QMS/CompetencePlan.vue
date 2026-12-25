<script setup>
import { computed, ref } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import { FileDown, Link2, RotateCcw, Send } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import Journey from '@/Components/plano/Journey.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import CompetenceForm from './partials/CompetenceForm.vue'
import CompetenceHistory from './partials/CompetenceHistory.vue'
import { actionLabels, attention, nextTrainingStep, trainingJourney, trainingTone } from '@/Support/competence.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  plan: { type: Object, required: true }, people: { type: Array, required: true }, labId: Number, operatorId: Number,
  today: String, activities: Object, methods: Object, departments: Array, sourceTypes: [Object, Array],
  canEdit: Boolean, canViewMatrix: Boolean, readOnly: Boolean,
})
const parent = computed(() => props.canViewMatrix
  ? { title: 'Matriz de competências', url: route('competence-matrix.index', { view: 'training' }) }
  : { title: 'A minha formação', url: route('competence-plans.mine') })
const acting = ref(null)
function open(operation, item = null) { acting.value = { operation, item } }
const can = action => props.plan.actions.includes(action)
const step = computed(() => nextTrainingStep(props.plan, props.today, props.operatorId))
const standing = computed(() => ['authorized', 'suspended'].includes(props.plan.status))
const canRenew = computed(() => props.canEdit && props.plan.active && standing.value && !props.plan.next)
const canLink = computed(() => can('link') && Object.keys(props.sourceTypes).length && (props.plan.open || (!props.plan.changed && props.plan.standing !== 'expired')))
const readings = computed(() => props.plan.documents.length - props.plan.unread)
const retry = computed(() => props.plan.status === 'identified' && props.plan.cycle
  ? props.plan.events.find(row => row.next_steps || ['return', 'documents'].includes(row.operation)) : null)
</script>

<template>
  <div class="pl-page min-w-0 space-y-5" data-template="dossier">
    <Head :title="plan.reference + ' · ' + plan.name" />
    <PageHeader :title="plan.capability" :trail="[parent, { title: plan.reference }]"
      :lede="[plan.name, plan.department || 'Todo o laboratório', plan.cycle ? 'Ciclo ' + plan.cycle : null].filter(Boolean).join(' · ')">
      <template #badges>
        <StatusChip :tone="trainingTone(plan)">{{ plan.stage }}</StatusChip>
        <StatusChip v-if="plan.late" tone="bad">Em atraso</StatusChip>
        <StatusChip v-if="plan.priority === 'high' && plan.open" tone="wait">Prioridade alta</StatusChip>
        <StatusChip v-if="attention(plan) && plan.standing !== 'expired'" tone="wait">{{ attention(plan) }}</StatusChip>
      </template>
      <template #actions>
        <a :href="route('competence-plans.pdf', plan.id)" class="ds-button ds-button-secondary"><FileDown aria-hidden="true" /> Ficha em PDF</a>
        <Link v-if="canRenew" :href="route('competence-matrix.index', { renew: plan.qualification_id })" class="ds-button ds-button-secondary"><RotateCcw aria-hidden="true" /> Renovar</Link>
      </template>
      <Journey :steps="trainingJourney(plan)" label="Percurso da formação" />
    </PageHeader>

    <NextStepBar :label="plan.open || standing ? 'A seguir' : 'Situação'">
      {{ step.text }}
      <template v-if="(step.href && !readOnly) || step.action" #actions>
        <Link v-if="step.href" :href="step.href" class="ds-button ds-button-primary">Abrir leitura</Link>
        <button v-else type="button" class="ds-button ds-button-primary" @click="open(step.action, step.item)">{{ actionLabels[step.action] }}</button>
      </template>
    </NextStepBar>
    <p v-if="readOnly" class="pl-banner">Consulta em modo de representação. Não é possível alterar o plano.</p>
    <p v-if="retry" class="pl-banner pl-banner-warn whitespace-pre-line wrap-anywhere"><strong>Antes de voltar a planear</strong> · {{ retry.next_steps || retry.reason }}</p>

    <div class="pl-dossier-grid">
      <div class="grid min-w-0 content-start gap-5">
        <section class="pl-panel min-w-0" aria-labelledby="fc-training">
          <header class="pl-panel-head flex-wrap gap-2">
            <h2 id="fc-training" class="pl-k">Plano individual</h2>
            <button v-if="can('plan') && plan.status === 'planned' && step.action !== 'plan'" type="button" class="ds-link text-sm" @click="open('plan')">Alterar plano</button>
            <button v-if="can('reschedule') && step.action !== 'reschedule'" type="button" class="ds-link text-sm" @click="open('reschedule')">Alterar avaliação</button>
          </header>
          <div class="grid gap-4 p-5 text-sm wrap-anywhere">
            <p class="whitespace-pre-line">{{ plan.need }}</p>
            <dl class="grid gap-3 sm:grid-cols-2">
              <div><dt class="pl-muted">Coordenação</dt><dd class="font-medium">{{ plan.coordinator }}</dd></div>
              <div><dt class="pl-muted">Concluir até</dt><dd class="font-medium">{{ formatDate(plan.due_on) }}</dd></div>
              <template v-if="plan.scheduled_on">
                <div><dt class="pl-muted">Formação</dt><dd class="font-medium">{{ plan.trainer }} · {{ formatDate(plan.trained_on || plan.scheduled_on) }}</dd></div>
                <div><dt class="pl-muted">Avaliação</dt><dd class="font-medium">{{ plan.assessor }} {{ plan.assessed_on ? '· ' + formatDate(plan.assessed_on) : '' }}</dd></div>
              </template>
            </dl>
            <template v-if="plan.scheduled_on">
              <div><h3 class="mb-1 font-semibold">Conteúdo e actividades</h3><p class="whitespace-pre-line">{{ plan.programme }}</p></div>
              <div>
                <h3 class="mb-1 font-semibold">{{ methods[plan.method] }} {{ plan.minimum_score ? '· Mínimo de ' + plan.minimum_score + '%' : '' }}</h3>
                <p class="whitespace-pre-line">{{ plan.criteria }}</p>
              </div>
              <p v-if="plan.training_reference"><span class="pl-muted">Referência</span> · {{ plan.training_reference }}</p>
            </template>
            <div v-if="can('return') || can('cancel')" class="flex flex-wrap gap-3 border-t border-[var(--pl-line)] pt-3">
              <button v-if="can('return')" type="button" class="ds-table-action" @click="open('return')">Pedir reforço</button>
              <button v-if="can('cancel')" type="button" class="ds-table-action" @click="open('cancel')">Encerrar sem autorizar</button>
            </div>
          </div>
        </section>

        <section class="pl-panel min-w-0" aria-labelledby="fc-docs">
          <header class="pl-panel-head flex-wrap gap-2">
            <h2 id="fc-docs" class="pl-k">Leituras <span v-if="plan.documents.length" class="pl-num">· {{ readings }}/{{ plan.documents.length }}</span></h2>
            <button v-if="can('documents') && step.action !== 'documents'" type="button" class="ds-link text-sm" @click="open('documents')">{{ plan.documents.length ? 'Alterar documentos' : 'Adicionar documentos' }}</button>
          </header>
          <ul v-if="plan.documents.length" class="divide-y divide-[var(--pl-line)] text-sm">
            <li v-for="(row, index) in plan.documents" :key="row.current?.id || index" class="grid min-w-0 gap-2 px-5 py-4 wrap-anywhere">
              <div class="flex flex-wrap items-baseline justify-between gap-2">
                <strong>{{ [row.current?.code || row.assigned?.code, row.current?.name || row.assigned?.name || 'Documento de acesso restrito'].filter(Boolean).join(' · ') }}</strong>
                <StatusChip :tone="row.read_at ? 'ok' : 'wait'">{{ row.read_at ? 'Leitura confirmada' : row.sent ? 'Enviada' : 'Por confirmar' }}</StatusChip>
              </div>
              <p v-if="row.changed" class="pl-muted">Revisão do plano · {{ row.revision }}. {{ row.current ? 'Em vigor · ' + row.current.revision : 'Edição em vigor indisponível.' }}</p>
              <p v-if="row.read_at" class="pl-muted">{{ plan.name }} · {{ formatDate(row.read_at, true) }}</p>
              <p v-else-if="row.sent && row.due_on" class="pl-muted">Confirmar até {{ formatDate(row.due_on) }}</p>
              <p v-else-if="!row.current" class="pl-muted">Peça à gestão documental que confirme a edição e o acesso.</p>
              <div class="flex flex-wrap items-center gap-3">
                <Link v-if="row.current" :href="row.current.url" class="ds-link">Abrir {{ row.current.revision }}</Link>
                <Link v-if="row.assigned && row.changed" :href="row.assigned.url" class="ds-link">Consultar {{ row.revision }}</Link>
                <button v-if="row.can_send && can('distribute') && step.item !== row" type="button" class="ds-table-action" @click="open('distribute', row)"><Send aria-hidden="true" /> Enviar para leitura</button>
              </div>
            </li>
          </ul>
          <p v-else class="pl-muted p-5 text-sm">Sem leituras obrigatórias neste plano.</p>
        </section>
        <CompetenceHistory :events="plan.events" :methods="methods" />
      </div>

      <div class="grid min-w-0 content-start gap-5">
        <section class="pl-panel min-w-0" aria-labelledby="fc-grant">
          <header class="pl-panel-head"><h2 id="fc-grant" class="pl-k">Autorização</h2></header>
          <div class="grid gap-3 p-5 text-sm wrap-anywhere">
            <div><strong>{{ plan.name }}</strong><p class="pl-muted">{{ plan.department || 'Todo o laboratório' }}</p></div>
            <template v-if="plan.qualification_id">
              <p>{{ plan.stage }} · {{ formatDate(plan.authorized_from) }} – {{ formatDate(plan.authorized_until) }}</p>
              <p>Autorizada por {{ plan.authorized_by }}</p>
            </template>
            <p v-else-if="plan.status === 'passed'">A avaliação foi favorável. A autorização está por decidir.</p>
            <p v-else class="pl-muted">Este plano ainda não conferiu autorização.</p>
            <div v-if="plan.previous || plan.next" class="flex flex-wrap gap-3">
              <Link v-if="plan.previous" :href="plan.previous" class="ds-link">Ciclo anterior</Link>
              <Link v-if="plan.next" :href="plan.next" class="ds-link">Ver renovação</Link>
            </div>
            <div v-if="can('suspend') || can('withdraw')" class="flex flex-wrap gap-2 border-t border-[var(--pl-line)] pt-3">
              <button v-if="can('suspend') && plan.standing !== 'expired'" type="button" class="ds-table-action" @click="open('suspend')">Suspender</button>
              <button v-if="can('withdraw')" type="button" class="ds-table-action" @click="open('withdraw')">Revogar</button>
            </div>
          </div>
        </section>
        <section v-if="plan.sources.length || canLink" class="pl-panel min-w-0" aria-labelledby="fc-sources">
          <header class="pl-panel-head flex-wrap gap-2">
            <h2 id="fc-sources" class="pl-k">Registos da qualidade</h2>
            <button v-if="canLink" type="button" class="ds-table-action" @click="open('link')"><Link2 aria-hidden="true" /> Associar registo</button>
          </header>
          <ul v-if="plan.sources.length" class="divide-y divide-[var(--pl-line)] text-sm">
            <li v-for="row in plan.sources" :key="row.id" class="grid min-w-0 justify-items-start gap-2 px-5 py-4 wrap-anywhere">
              <Link class="ds-link" :href="row.source.url">{{ row.source.reference }} · {{ row.source.name }}</Link>
              <p v-if="row.reason && row.reason !== plan.need" class="whitespace-pre-line">{{ row.reason }}</p>
              <p v-if="row.withdrawal" class="pl-muted whitespace-pre-line">Pedido retirado · {{ row.withdrawal }}</p>
              <p v-else-if="row.fulfilled_at" class="pl-muted">Autorização registada em {{ formatDate(row.fulfilled_at) }}</p>
              <p v-else class="pl-muted">Seguimento pendente até à autorização.</p>
              <button v-if="can('unlink') && row.can_withdraw" type="button" class="ds-table-action" @click="open('unlink', row)">Retirar pedido</button>
            </li>
          </ul>
          <p v-else class="pl-muted p-5 text-sm">Associe uma constatação de auditoria ou uma não conformidade que exija esta formação.</p>
        </section>
      </div>
    </div>
    <CompetenceForm v-if="acting" :context="props" :operation="acting.operation" :item="acting.item" @closed="acting = null" />
  </div>
</template>
