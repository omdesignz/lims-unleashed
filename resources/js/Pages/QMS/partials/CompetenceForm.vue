<script setup>
import { computed, onUnmounted, watch } from 'vue'
import { useForm, useHttp } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import AuditEvidenceFiles from './AuditEvidenceFiles.vue'
import TrainingLinks from './TrainingLinks.vue'
import { auditEvidenceError } from '@/Support/audits.mjs'
import { actionLabels, assessScore, canIssueReadings, documentChoice, firstAssessmentDate, linkChoice, relevantSchedule, sourcePayload, trainingConflicts } from '@/Support/competence.mjs'
import { formatDate, shiftCalendarDay } from '@/Utils/presentation.mjs'

const props = defineProps({
  context: { type: Object, required: true }, operation: { type: String, required: true },
  initial: { type: Object, default: () => ({}) }, item: { type: Object, default: null },
})
const emit = defineEmits(['closed'])
const { today, plan, activities, methods, sourceTypes, people, labId } = props.context
const op = props.operation
const creating = op === 'identify'
const renewal = !!props.initial.renewal_of_id
const initial = props.initial
const current = plan?.documents.map(row => row.current).filter(Boolean) || []
const subject = activities[initial.capability] ? initial.capability : 'other'
const due = plan?.due_on && plan.due_on >= today ? plan.due_on : shiftCalendarDay(today, 30)
const form = useForm({
  existing: false, target: null, user_ids: initial.user_ids || [],
  activity: initial.capability ? subject : '', capability: initial.capability || '',
  department_id: initial.department_id ?? null, priority: 'normal', due_on: due,
  need: renewal ? 'Renovar a autorização e confirmar o desempenho.' : '',
  schedule_now: false, trainer_id: plan?.trainer_id ?? null, assessor_id: plan?.assessor_id ?? null,
  scheduled_on: plan?.scheduled_on && plan.scheduled_on >= today ? plan.scheduled_on : today,
  programme: plan?.programme || '', method: plan?.method || 'observation', criteria: plan?.criteria || '',
  minimum_score: plan?.minimum_score ?? '', trained_on: today, training_reference: '', evidence: '',
  assessed_on: today, score: '', outcome: '', next_steps: '', attachment_files: [],
  authorized_until: shiftCalendarDay(today, 0, 12), reason: '',
  source_type: initial.source?.type || (op === 'link' ? Object.keys(sourceTypes)[0] : ''), source: null,
  documents: (initial.documents || current).map(documentChoice), issue_readings: false,
})
const origin = computed(() => initial.source ?? form.source?.record)
const conflicts = computed(() => creating && !form.existing ? trainingConflicts(props.context, form, initial.renewal_of_id) : [])
const lookup = useHttp({})
onUnmounted(() => lookup.cancel())

async function reusePlan(row) {
  form.clearErrors('selection')
  try {
    const matches = await lookup.get(route('competence-plans.choices', { context_lab_id: labId, type: 'plan', term: row.reference }))
    const record = matches.find(item => item.id === row.id)
    if (!record) return form.setError('selection', 'O plano mudou. Actualize a lista antes de o associar.')
    if (!origin.value || form.user_ids.length !== 1 || !conflicts.value.some(item => item.plan?.id === row.id)) return
    form.target = linkChoice(record)
    form.existing = true
    if (!form.reason) form.reason = form.need
  } catch {
    form.setError('selection', 'Não foi possível consultar o plano. Tente de novo.')
  }
}

const canIssue = computed(() => creating && canIssueReadings(form.documents, form.user_ids, props.context.operatorId))
watch(canIssue, permitted => { if (!permitted) form.issue_readings = false })
const team = computed(() => people.filter(row => row.id !== plan?.person_id && !form.user_ids.includes(row.id)))
const schedule = computed(() => op === 'plan' || (creating && form.schedule_now && !form.existing))
const general = computed(() => ['revision', 'context_lab_id', 'selection', 'history', 'operation', 'source_revision', 'source_type', 'link_id', 'renewal_of_id', 'recipient_ids', 'version_id', 'issue_readings',
  ...(!creating || form.existing ? ['capability'] : []), ...(op !== 'link' && (!creating || initial.source) ? ['source_id'] : []),
  ...(!['identify', 'documents'].includes(op) || form.existing ? ['document_version_ids'] : []),
  ...Object.keys(form.errors).filter(key => /^(document_version_ids|user_ids)\./.test(key))])
const title = computed(() => form.existing ? 'Associar plano existente' : renewal ? 'Renovar autorização' : actionLabels[op])
const save = computed(() => form.existing ? 'Associar plano' : creating ? (form.schedule_now ? 'Guardar plano' : 'Registar necessidade')
  : ({ plan: 'Guardar plano', reschedule: 'Guardar', complete: 'Confirmar formação', assess: 'Guardar avaliação', authorize: 'Autorizar',
    return: 'Pedir reforço', cancel: 'Encerrar plano', suspend: 'Suspender', withdraw: 'Revogar', resume: 'Reactivar',
    documents: 'Actualizar documentos', review: 'Confirmar competência', distribute: 'Enviar cópia', link: 'Associar', unlink: 'Retirar pedido' })[op])
const scoreError = computed(() => assessScore(plan?.minimum_score, form.score))
const notice = {
  authorize: 'A autorização começa hoje. Os acessos da conta mantêm-se. Esta decisão confirma a competência para a actividade e o departamento indicados.',
  suspend: 'A pessoa perde a autorização para esta actividade até a suspensão ser levantada.',
  resume: 'A autorização volta a vigorar com a data de validade original.',
  withdraw: 'A autorização termina agora. Para voltar a exercer a actividade será necessário um novo ciclo.',
  return: 'A avaliação fica no histórico. Planeie o reforço antes de repetir a avaliação.',
  cancel: 'A formação fica no histórico. Os pedidos de formação associados serão retirados com este motivo. Uma autorização anterior mantém a validade.',
  documents: 'Ao alterar as revisões, terá de planear a formação e confirmar novamente a competência. As tentativas anteriores ficam no histórico.',
  review: 'Confirme apenas se as novas revisões não alteram a competência necessária. Se for preciso reforço, inicie outro ciclo e avalie a suspensão da autorização.',
  unlink: 'O motivo fica no registo de origem. O plano continua em curso.',
  link: plan?.status === 'authorized' ? 'A autorização em vigor ficará como evidência.' : 'O seguimento ficará pendente até haver autorização ou retirada justificada.',
}
const reasonLabel = {
  authorize: 'Fundamento da autorização', suspend: 'Motivo da suspensão', withdraw: 'Motivo da revogação',
  resume: 'Como foi resolvida a causa da suspensão', return: 'O que precisa de ser reforçado',
  cancel: 'Motivo do encerramento', unlink: 'Motivo da retirada', link: 'Relação com o registo',
  review: 'Alterações revistas e fundamento para manter a competência', documents: 'Motivo da alteração', reschedule: 'Motivo da alteração',
}
watch(() => form.source_type, () => { form.source = null; form.clearErrors('source_id') })
watch(() => form.existing, () => form.clearErrors())
watch(() => form.user_ids, ids => {
  if (ids.includes(form.trainer_id)) form.trainer_id = null
  if (ids.includes(form.assessor_id)) form.assessor_id = null
})
watch(() => form.score, () => {
  form.clearErrors('score')
  if (form.score !== '' && Number(form.score) < plan?.minimum_score) form.outcome = 'retrain'
})

function submit() {
  if (lookup.processing || form.processing || auditEvidenceError(form.attachment_files)) return
  const source = origin.value
  if ((creating || op === 'link') && form.source_type && !source) return form.setError('source_id', 'Escolha o registo de origem.')
  if (form.existing && !form.target) return form.setError('target', 'Escolha um plano.')
  if (op === 'assess' && scoreError.value && (form.outcome === 'passed' || form.score === '')) return form.setError('score', scoreError.value)
  const target = form.existing ? form.target.record : plan
  const documents = form.documents.map(option => option.value)
  const common = { context_lab_id: labId }
  const done = { onSuccess: () => emit('closed'), preserveScroll: !creating, preserveState: creating ? 'errors' : true }
  if (creating && !form.existing) {
    return form.transform(data => ({
      ...common, ...sourcePayload(source), user_ids: data.user_ids, capability: data.activity === 'other' ? data.capability : data.activity,
      department_id: data.department_id, priority: data.priority, due_on: data.due_on, need: data.need, document_version_ids: documents, issue_readings: canIssue.value && data.issue_readings,
      renewal_of_id: initial.renewal_of_id ?? null, schedule_now: data.schedule_now, ...(data.schedule_now ? relevantSchedule(data) : {}),
    })).post(route('competence-plans.store'), done)
  }
  const operation = form.existing ? 'link' : op
  const fields = {
    plan: relevantSchedule(form), reschedule: { assessor_id: form.assessor_id, due_on: form.due_on },
    complete: { training_reference: form.training_reference, trained_on: form.trained_on, evidence: form.evidence },
    assess: { assessed_on: form.assessed_on, outcome: form.outcome, evidence: form.evidence, score: form.score === '' ? null : form.score,
      next_steps: form.outcome === 'retrain' ? form.next_steps : null },
    authorize: { authorized_until: form.authorized_until }, link: sourcePayload(source), unlink: { link_id: props.item?.id },
    distribute: { version_id: props.item?.current?.id, due_on: form.due_on },
    documents: { document_version_ids: documents }, review: { document_version_ids: documents },
  }
  form.transform(() => ({
    ...common, revision: target.revision, operation, reason: form.reason, ...fields[operation],
    ...(form.attachment_files.length ? { attachment_files: form.attachment_files } : {}),
  })).post(route('competence-plans.work', target.id), done)
}
</script>

<template>
  <FormPanel :form="form" :title="title" :save="save" :general="general" :size="creating || schedule ? 'wide' : 'narrow'" @submit="submit" @closed="emit('closed')">
    <div v-if="plan" class="grid gap-1 border-b border-[var(--pl-line)] pb-4 text-sm">
      <strong>{{ plan.name }} · {{ plan.capability }}</strong>
      <span class="pl-muted">{{ plan.reference }} · {{ plan.department || 'Todo o laboratório' }}</span>
    </div>
    <div v-if="creating && (initial.source || form.existing) && origin" class="grid gap-3 text-sm">
      <p class="wrap-anywhere"><strong>{{ origin.reference }}</strong> · {{ origin.name }}</p>
      <label class="pl-choice"><CheckboxInput v-model="form.existing" class="ds-checkbox" /><span><strong>Usar plano existente</strong><small>Associe formação já em curso ou uma autorização válida.</small></span></label>
    </div>
    <template v-if="form.existing">
      <TrainingLinks v-model="form.target" :lab-id="labId" type="plan" label="Plano de formação" :error="form.errors.target" />
      <BaseTextarea v-model="form.reason" label="Relação com o registo" :rows="3" maxlength="3000" :error="form.errors.reason" required />
    </template>
    <template v-if="creating && !form.existing">
      <div class="grid gap-4 sm:grid-cols-2">
        <RecordSelect v-model="form.user_ids" class="sm:col-span-2" :records="people" label="Pessoas a formar" placeholder="Escolher uma ou várias pessoas" multiple :disabled="renewal" :error="form.errors.user_ids" />
        <p v-if="form.user_ids.length > 1" class="text-sm pl-muted sm:col-span-2">Serão criados {{ form.user_ids.length }} planos, cada um com a sua avaliação e autorização.</p>
        <BaseSelect v-model="form.activity" label="Actividade" :disabled="renewal" :error="form.activity === 'other' ? '' : form.errors.capability" required>
          <option value="" disabled>Escolher actividade</option>
          <option v-for="(label, code) in activities" :key="code" :value="code">{{ label }}</option>
          <option value="other">Outra competência</option>
        </BaseSelect>
        <RecordSelect v-model="form.department_id" :records="context.departments" label="Departamento" placeholder="Todo o laboratório" :disabled="renewal" :error="form.errors.department_id" />
        <div v-if="form.activity === 'other'" class="sm:col-span-2"><BaseInput v-model="form.capability" label="Competência" placeholder="Ex. Conferência de registos" :disabled="renewal" required maxlength="255" :error="form.errors.capability" /></div>
        <div v-if="conflicts.length" class="pl-banner pl-banner-warn grid gap-2 text-sm sm:col-span-2" role="status">
          <strong>Já existe formação ou autorização neste âmbito.</strong>
          <ul class="grid gap-2">
            <li v-for="match in conflicts" :key="match.person.id" class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
              <span class="wrap-anywhere">{{ match.person.name }} · {{ match.department || 'Todo o laboratório' }} · {{ match.plan?.stage || 'Autorização registada' }}</span>
              <a v-if="match.plan" class="ds-link" :href="match.plan.url" target="_blank" rel="noopener">Abrir {{ match.plan.reference }}</a>
              <a v-else-if="match.grant.capability !== '*'" class="ds-link" :href="route('competence-matrix.index', { renew: match.grant.id })" target="_blank" rel="noopener">Renovar</a>
              <button v-if="form.user_ids.length > 1" type="button" class="ds-link" :aria-label="'Retirar ' + match.person.name + ' da lista'" @click="form.user_ids = form.user_ids.filter(id => id !== match.person.id)">Retirar da lista</button>
              <button v-else-if="origin && (match.plan?.open || (match.plan?.status === 'authorized' && !match.plan.changed && !match.plan.unread))" type="button" class="ds-link" :disabled="lookup.processing" @click="reusePlan(match.plan)">Associar este plano</button>
            </li>
          </ul>
        </div>
        <div class="sm:col-span-2"><BaseTextarea v-model="form.need" label="Necessidade de formação" :rows="3" required maxlength="3000" :error="form.errors.need" placeholder="O que falta à pessoa para executar esta actividade?" /></div>
        <BaseSelect v-model="form.priority" label="Prioridade" :error="form.errors.priority"><option value="normal">Normal</option><option value="high">Alta</option></BaseSelect>
        <BaseInput v-model="form.due_on" label="Concluir até" type="date" :min="today" required :error="form.errors.due_on" />
      </div>
      <p v-if="renewal" class="text-sm pl-muted">A autorização anterior {{ initial.expires ? 'tem validade até ' + formatDate(initial.expires) : 'não tem data de fim' }}. A renovação só a substitui com nova aprovação.</p>
    </template>
    <div v-if="(creating && !form.existing) || op === 'documents'" class="grid gap-2">
      <TrainingLinks v-model="form.documents" :lab-id="labId" type="document" label="Documentos em vigor" :error="form.errors.document_version_ids" />
      <p v-if="initial.missing_documents || (op === 'documents' && plan.documents.length > current.length)" class="pl-banner pl-banner-bad text-sm">Há edições indisponíveis. Confira a lista e seleccione as substituições antes de guardar.</p>
      <p class="text-sm pl-muted">É necessário confirmar cada leitura antes da avaliação.</p>
      <label v-if="canIssue" class="pl-choice">
        <CheckboxInput v-model="form.issue_readings" class="ds-checkbox" />
        <span><strong>Enviar cópias para leitura ao guardar</strong>
          <small>As pessoas seleccionadas terão acesso às revisões indicadas até à sua substituição ou retirada. Prazo de leitura {{ form.due_on ? 'até ' + formatDate(form.due_on) : 'igual ao da formação' }}. As cópias já enviadas ou lidas não se repetem.</small>
        </span>
      </label>
      <p v-else-if="creating && form.documents.length" class="text-sm pl-muted">Peça à gestão documental que distribua as cópias em falta.</p>
    </div>
    <template v-if="(creating && !form.existing && !initial.source && Object.keys(sourceTypes).length) || op === 'link'">
      <BaseSelect v-model="form.source_type" label="Origem da necessidade" :required="op === 'link'">
        <option v-if="creating" value="">Iniciativa do laboratório</option>
        <option v-for="(name, key) in sourceTypes" :key="key" :value="key">{{ name }}</option>
      </BaseSelect>
      <TrainingLinks v-if="form.source_type" :key="form.source_type" v-model="form.source" :lab-id="labId" :type="form.source_type" label="Registo da qualidade" :error="form.errors.source_id" />
    </template>
    <p v-if="creating && form.source_type && !form.existing" class="pl-banner text-sm">O seguimento ficará pendente até haver autorização ou retirada justificada para cada pessoa.</p>
    <label v-if="creating && !form.existing" class="pl-choice"><CheckboxInput v-model="form.schedule_now" class="ds-checkbox" /><span><strong>Planear já a formação</strong><small>Defina a data, os intervenientes e o critério de avaliação num só passo.</small></span></label>
    <div v-if="schedule" class="grid gap-4 sm:grid-cols-2">
      <div class="sm:col-span-2"><BaseTextarea v-model="form.programme" label="Conteúdo e actividades" :rows="3" maxlength="3000" required :error="form.errors.programme" /></div>
      <RecordSelect v-model="form.trainer_id" :records="team" label="Quem dá a formação" :error="form.errors.trainer_id" />
      <RecordSelect v-model="form.assessor_id" :records="team" label="Quem avalia" :error="form.errors.assessor_id" />
      <BaseInput v-model="form.scheduled_on" label="Data da formação" type="date" :min="today" :max="form.due_on" required :error="form.errors.scheduled_on" />
      <BaseInput v-if="!creating" v-model="form.due_on" label="Concluir até" type="date" :min="today" required :error="form.errors.due_on" />
      <BaseSelect v-model="form.method" label="Método de avaliação" required :error="form.errors.method"><option v-for="(label, key) in methods" :key="key" :value="key">{{ label }}</option></BaseSelect>
      <BaseInput v-model="form.minimum_score" label="Classificação mínima (%)" type="number" min="1" max="100" step="1" :required="form.method === 'test'" :error="form.errors.minimum_score" />
      <div class="sm:col-span-2"><BaseTextarea v-model="form.criteria" label="Critérios de aceitação" :rows="3" maxlength="3000" placeholder="Que desempenho será considerado satisfatório?" required :error="form.errors.criteria" /></div>
    </div>
    <template v-if="op === 'reschedule'">
      <RecordSelect v-model="form.assessor_id" :records="team" label="Quem avalia" :error="form.errors.assessor_id" />
      <BaseInput v-model="form.due_on" label="Concluir até" type="date" :min="today" required :error="form.errors.due_on" />
    </template>
    <template v-if="op === 'complete'">
      <p class="text-sm whitespace-pre-line">{{ plan.programme }}</p>
      <BaseInput v-model="form.trained_on" label="Realizada em" type="date" :min="plan.scheduled_on" :max="today" required :error="form.errors.trained_on" />
      <BaseInput v-model="form.training_reference" label="Referência da formação ou certificado" required maxlength="255" :error="form.errors.training_reference" />
      <BaseTextarea v-model="form.evidence" label="Actividades realizadas e evidência" :rows="4" required maxlength="3000" :error="form.errors.evidence" />
    </template>
    <template v-if="op === 'assess'">
      <div class="grid gap-1 text-sm"><strong>{{ methods[plan.method] }} {{ plan.minimum_score ? '· Mínimo de ' + plan.minimum_score + '%' : '' }}</strong><p class="whitespace-pre-line">{{ plan.criteria }}</p></div>
      <BaseInput v-model="form.assessed_on" label="Avaliada em" type="date" :min="firstAssessmentDate(plan)" :max="today" required :error="form.errors.assessed_on" />
      <BaseInput v-model="form.score" label="Classificação obtida (%)" type="number" min="0" max="100" step="1" :required="plan.minimum_score != null" :error="form.errors.score" />
      <p v-if="form.score !== '' && scoreError" class="pl-banner pl-banner-bad text-sm" role="status">{{ scoreError }}</p>
      <BaseTextarea v-model="form.evidence" label="Desempenho observado e evidência" :rows="4" required maxlength="3000" :error="form.errors.evidence" />
      <BaseSelect v-model="form.outcome" label="Conclusão" required :error="form.errors.outcome">
        <option value="" disabled>Escolher conclusão</option>
        <option value="passed" :disabled="!!scoreError">Cumpre os critérios</option>
        <option value="retrain">Precisa de reforço</option>
      </BaseSelect>
      <BaseTextarea v-if="form.outcome === 'retrain'" v-model="form.next_steps" label="Reforço necessário" :rows="3" required maxlength="3000" :error="form.errors.next_steps" />
    </template>
    <AuditEvidenceFiles v-if="['complete', 'assess'].includes(op)" v-model="form.attachment_files" :form="form" :disabled="form.processing" />
    <template v-if="op === 'distribute'">
      <p class="text-sm">Enviar {{ item.current.code }} · {{ item.current.name }} ({{ item.current.revision }}) a <strong>{{ plan.name }}</strong> para leitura e confirmação.</p>
      <BaseInput v-model="form.due_on" label="Confirmar leitura até" type="date" :min="today" required :error="form.errors.due_on" />
    </template>
    <p v-if="notice[op]" class="pl-banner text-sm">{{ notice[op] }}</p>
    <ul v-if="op === 'review'" class="grid gap-2 text-sm"><li v-for="edition in current" :key="edition.id">{{ edition.code }} · {{ edition.name }} · {{ edition.revision }}</li></ul>
    <template v-if="op === 'authorize'">
      <p class="text-sm">{{ plan.assessor }} · Avaliação de {{ formatDate(plan.assessed_on) }}<span v-if="plan.score != null"> · {{ plan.score }}%</span></p>
      <BaseInput v-model="form.authorized_until" label="Autorizar até" type="date" :min="shiftCalendarDay(today, 1)" required :error="form.errors.authorized_until" />
    </template>
    <p v-if="op === 'unlink'" class="text-sm">{{ item.source.reference }} · {{ item.source.name }}</p>
    <BaseTextarea v-if="reasonLabel[op]" v-model="form.reason" :label="reasonLabel[op]" :rows="4" required maxlength="3000" :error="form.errors.reason" />
  </FormPanel>
</template>
