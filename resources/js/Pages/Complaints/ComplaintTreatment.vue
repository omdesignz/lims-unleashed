<script setup>
import { computed, watch } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import { LockKeyhole, Send } from '@lucide/vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import Combobox from '@/Components/combobox.vue'
import ComplaintFiles from '@/Components/customer-requests/ComplaintFiles.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import { useComplaintFiles } from '@/Composables/useComplaintFiles'
import { complaintCategories, complaintOutcomes, complaintSeverities } from '@/Support/complaints.mjs'
import { reviewErrors } from '@/Support/managementReviews.mjs'
import { riskSourceOptions } from '@/Support/risks.mjs'
import { formatDate, shiftCalendarDay } from '@/Utils/presentation.mjs'

const props = defineProps({
  disconnected: Boolean,
  complaint: { type: Object, required: true }, operation: { type: String, required: true },
  revision: { type: String, required: true }, team: { type: Array, required: true },
  links: { type: Array, required: true }, dependencies: { type: Object, required: true },
  source: { type: Object, default: null }, today: { type: String, required: true }, operatorId: { type: Number, required: true },
  seen: { type: Array, required: true },
})
const emit = defineEmits(['closed'])
const { complaint: item, operation, revision, today, team, dependencies } = props
const portal = item.from_portal
const assigning = ['acknowledge', 'assign'].includes(operation)
const investigating = operation === 'draft'
const contacting = ['ask', 'message', 'follow_up'].includes(operation)
const publicFiles = portal && (contacting || operation === 'approve')
const attach = contacting || investigating || ['close', 'note', 'return', 'approve'].includes(operation)
const reviewers = team.filter(person => person.id !== props.operatorId && !item.authors.includes(person.id))
const titles = {
  acknowledge: ['Confirmar recepção', portal ? 'Confirmar e avisar cliente' : 'Confirmar recepção'],
  assign: ['Responsável e prazo', 'Guardar atribuição'],
  note: ['Nota interna', 'Guardar nota'],
  draft: ['Investigação e resposta', 'Enviar para revisão'],
  approve: ['Rever resposta', portal ? 'Aprovar e publicar' : 'Validar e registar comunicação'],
  return: ['Devolver à investigação', 'Devolver resposta'],
  message: [portal ? 'Mensagem para o cliente' : 'Registar contacto', portal ? 'Publicar mensagem' : 'Registar contacto'],
  ask: ['Pedir informação', portal ? 'Enviar pedido' : 'Registar pedido'],
  resume: ['Retomar investigação', 'Retomar investigação'],
  follow_up: ['Acompanhar a resposta', portal ? 'Enviar e agendar seguimento' : 'Registar seguimento'],
  close: ['Encerrar reclamação', 'Encerrar reclamação'],
  reopen: ['Reabrir reclamação', 'Reabrir reclamação'],
  link: ['Associar registo', 'Associar registo'],
  unlink: ['Retirar ligação', 'Retirar ligação'],
}
const [title, save] = titles[operation]
const general = ['revision', 'request', 'operation', 'sources_revision', 'source_id', 'source_type', 'source_stamp', 'seen']
const form = useForm({
  category: item.category, severity: item.severity, assigned_to_id: item.assigned_to_id || props.operatorId,
  response_due_on: operation === 'assign' && item.response_due_on ? item.response_due_on : shiftCalendarDay(today, 7),
  investigation: item.investigation || '', root_cause: item.root_cause || '', corrective_action: item.corrective_action || '',
  response: item.response || '', outcome: item.outcome || '', reviewer_id: null,
  reason: '', body: '', channel: '', independent: false, share_files: false, attachment_files: [],
  follow_up_on: shiftCalendarDay(today, 7), closure_basis: item.feedback === 'accepted' ? 'accepted' : portal ? '' : 'confirmed_offline',
  source_type: 'non_conformity', candidate: null,
})
const { fileError } = useComplaintFiles(form)
const newDeadline = computed(() => operation === 'assign' && item.response_due_on !== form.response_due_on)
const sharing = computed(() => portal && (contacting || ['acknowledge', 'approve', 'resume', 'close', 'reopen'].includes(operation) || newDeadline.value))
watch(() => form.source_type, () => {
  form.candidate = null
  form.clearErrors('source_id', 'source_stamp')
})
watch(() => form.attachment_files, () => { form.share_files = false })
function loadSources(term, apply) {
  const origin = form.source_type
  return new Promise((resolve, reject) => {
    router.get(route('complaints.show', item.id), { origin, term: term.trim().slice(0, 150) }, {
      only: ['candidates'], preserveScroll: true, preserveState: true, preserveUrl: true, replace: true,
      onSuccess: page => {
        if (form.source_type === origin) apply(riskSourceOptions(page.props.candidates, props.links))
        resolve()
      },
      onCancel: () => resolve([]), onError: () => reject(new Error()),
      onHttpException: () => { reject(new Error()); return false },
      onNetworkError: () => { reject(new Error()); return false },
    })
  })
}
function submit(draft = false) {
  if (form.processing || fileError.value) return
  const op = investigating && !draft ? 'propose' : operation
  if (op === 'link' && !form.candidate) return form.setError('source_id', 'Escolha o registo a associar.')
  if (assigning && !form.assigned_to_id) return form.setError('assigned_to_id', 'Escolha o responsável.')
  if (op === 'propose' && !form.reviewer_id) return form.setError('reviewer_id', 'Escolha quem vai rever a resposta.')
  form.clearErrors()
  form.transform(data => ({
    operation: op, revision,
    ...(contacting || op === 'approve' ? { seen: props.seen.slice(-100) } : {}),
    ...(assigning && { assigned_to_id: data.assigned_to_id, category: data.category, severity: data.severity }),
    ...((assigning || op === 'reopen') && { response_due_on: data.response_due_on }),
    ...(investigating && { investigation: data.investigation, root_cause: data.root_cause, corrective_action: data.corrective_action,
      outcome: data.outcome, response: data.response, reviewer_id: data.reviewer_id }),
    ...(op === 'approve' && { independent: data.independent, ...(!portal && { channel: data.channel }) }),
    ...(contacting && { body: data.body }),
    ...(publicFiles && { share_files: data.share_files }),
    ...(['approve', 'follow_up'].includes(op) && { follow_up_on: data.follow_up_on }),
    ...(op === 'close' && { closure_basis: data.closure_basis, sources_revision: dependencies.revision }),
    ...(op === 'link' && { source_type: data.source_type, source_id: data.candidate.value, source_stamp: data.candidate.source.stamp }),
    ...(op === 'unlink' && { source_type: props.source.type, source_id: props.source.id }),
    ...(data.reason && { reason: data.reason }),
    ...(data.attachment_files.length && { attachment_files: data.attachment_files }),
  })).post(route('complaints.work', item.id), {
    preserveScroll: true, ...reviewErrors(form),
    onSuccess: () => emit('closed'),
  })
}
</script>

<template>
  <FormPanel :form="form" :title="title" :save="save" :description="item.reference + ' · ' + item.title" :general="general"
    :size="investigating || operation === 'approve' ? 'wide' : 'narrow'" @submit="submit()" @closed="emit('closed')">
    <template v-if="investigating" #extra>
      <button type="button" class="ds-button ds-button-ghost" :disabled="form.processing" @click="submit(true)">Guardar rascunho</button>
    </template>
    <div v-if="assigning" class="grid min-w-0 gap-5">
      <RecordSelect v-model="form.assigned_to_id" :records="team" label="Responsável pela investigação" :error="form.errors.assigned_to_id" />
      <BaseSelect v-model="form.category" label="Tipo de reclamação" required :error="form.errors.category">
        <option v-for="(label, value) in complaintCategories" :key="value" :value="value">{{ label }}</option>
      </BaseSelect>
      <BaseSelect v-model="form.severity" label="Severidade" :hint="complaintSeverities[form.severity]?.guidance" :error="form.errors.severity" required>
        <option v-for="(severity, value) in complaintSeverities" :key="value" :value="value">{{ severity.label }}</option>
      </BaseSelect>
      <BaseInput v-model="form.response_due_on" type="date" label="Responder até" :disabled="disconnected" :min="operation === 'assign' && item.response_due_on < today ? item.response_due_on : today" required :error="form.errors.response_due_on" />
      <BaseTextarea v-if="newDeadline && item.response_due_on" v-model="form.reason" label="Motivo da alteração do prazo" :required="form.response_due_on > item.response_due_on" :error="form.errors.reason" :rows="2" maxlength="3000" />
      <p v-if="portal && sharing" class="pl-banner text-sm">O cliente recebe a data prevista na conversa. O responsável e a classificação ficam no dossier interno.</p>
      <p v-else-if="operation === 'acknowledge'" class="pl-muted text-sm">Registe a confirmação depois de comunicar a recepção e o prazo ao cliente.</p>
    </div>

    <template v-else-if="investigating">
      <section class="grid min-w-0 gap-4">
        <div class="flex items-center gap-2 text-sm font-semibold"><LockKeyhole class="size-4" aria-hidden="true" /> Investigação interna</div>
        <BaseTextarea v-model="form.investigation" label="Factos e verificações" hint="O que verificou, que registos consultou e qual o impacto?" :error="form.errors.investigation" :rows="3" maxlength="10000" required />
        <BaseSelect v-model="form.outcome" label="Conclusão" required :error="form.errors.outcome">
          <option value="">Escolher conclusão</option>
          <option v-for="(label, key) in complaintOutcomes" :key="key" :value="key">{{ label }}</option>
        </BaseSelect>
        <div class="grid min-w-0 gap-4 sm:grid-cols-2">
          <BaseTextarea v-model="form.root_cause" label="Causa ou fundamento" :error="form.errors.root_cause" :rows="4" maxlength="10000" required />
          <BaseTextarea v-model="form.corrective_action" label="Medidas tomadas ou justificação" :error="form.errors.corrective_action" :rows="4" maxlength="10000" required />
        </div>
        <ComplaintFiles :form="form" label="Evidências internas" />
      </section>
      <section class="grid min-w-0 gap-4 border-t border-[var(--pl-line)] pt-5">
        <h3 class="font-semibold">Resposta para revisão</h3>
        <BaseTextarea v-model="form.response" label="Texto para o cliente" hint="Explique o resultado, a solução e os próximos passos. A equipa de revisão poderá juntar documentos à resposta. As evidências internas ficam no laboratório." :rows="5" maxlength="5000" required :error="form.errors.response" />
        <RecordSelect v-model="form.reviewer_id" :records="reviewers" label="Revisão independente" placeholder="Escolher outra pessoa" :error="form.errors.reviewer_id" />
        <p v-if="!reviewers.length" role="status" class="ds-field-error">Guarde um rascunho. É preciso um membro activo com permissão para tratar reclamações que não tenha preparado a investigação ou a resposta.</p>
      </section>
    </template>

    <template v-else-if="operation === 'approve'">
      <section class="grid min-w-0 gap-3 text-sm wrap-anywhere">
        <h3 class="pl-k">Investigação de {{ item.proposer }}</h3>
        <p class="whitespace-pre-line">{{ item.investigation }}</p>
        <p class="whitespace-pre-line"><strong>{{ complaintOutcomes[item.outcome] }}</strong> · {{ item.root_cause }}</p>
        <p class="whitespace-pre-line">{{ item.corrective_action }}</p>
      </section>
      <div class="min-w-0 border-l-2 border-[var(--pl-accent)] pl-4 text-sm">
        <h3 class="font-semibold">Texto para o cliente</h3>
        <p class="mt-2 whitespace-pre-wrap leading-6 wrap-anywhere">{{ item.response }}</p>
      </div>
      <BaseSelect v-if="!portal" v-model="form.channel" label="Como comunicou a resposta?" :error="form.errors.channel" required>
        <option value="">Escolher meio de contacto</option>
        <option value="phone">Telefone</option><option value="email">E-mail</option><option value="letter">Carta</option><option value="meeting">Reunião</option>
      </BaseSelect>
      <BaseInput v-model="form.follow_up_on" type="date" label="Acompanhar o resultado até" :min="today" required :error="form.errors.follow_up_on" />
      <label class="flex items-start gap-3 text-sm leading-6">
        <CheckboxInput v-model="form.independent" class="ds-checkbox mt-1 shrink-0" />
        Não participei no trabalho reclamado. Verifiquei os factos e considero adequada a resposta ao cliente.
      </label>
      <p v-if="form.errors.independent" class="ds-field-error">{{ form.errors.independent }}</p>
    </template>

    <template v-else-if="contacting">
      <div v-if="portal" class="flex items-start gap-2 text-sm"><Send class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
        <p>O cliente verá esta mensagem na conversa do portal.<span v-if="operation === 'ask'"> A investigação ficará a aguardar a resposta.</span></p>
      </div>
      <BaseTextarea v-model="form.body" :label="portal ? 'Mensagem para o cliente' : 'Contacto efectuado e resultado'" :rows="5" maxlength="3000" required :error="form.errors.body" />
      <BaseInput v-if="operation === 'follow_up'" v-model="form.follow_up_on" type="date" label="Voltar a verificar em" :min="today" required :error="form.errors.follow_up_on" />
    </template>

    <template v-else-if="operation === 'close'">
      <p v-if="item.feedback === 'accepted'" class="pl-banner text-sm">O cliente aceitou a resposta em {{ formatDate(item.feedback_at, true) }}.</p>
      <div v-else class="grid min-w-0 gap-2">
        <BaseSelect v-model="form.closure_basis" label="Resultado do contacto" :error="form.errors.closure_basis" required>
          <option value="">Escolher resultado</option>
          <option v-if="!portal || item.last_follow_up_at" value="confirmed_offline">Confirmado fora do portal</option>
          <option v-if="item.can_close_silent" value="no_reply">Sem resposta após o seguimento</option>
        </BaseSelect>
        <p v-if="!item.can_close_silent" class="pl-muted text-xs">Para encerrar sem resposta, registe o contacto de seguimento e aguarde até à data marcada, pelo menos um dia.</p>
      </div>
      <BaseTextarea v-model="form.reason" label="Como confirmou o resultado?" hint="Registe a evidência, a data e o contacto de seguimento." :rows="4" maxlength="5000" required :error="form.errors.reason" />
      <p v-if="portal" class="pl-muted text-sm">O portal mostra apenas o aviso de encerramento. Os registos de verificação ficam internos.</p>
    </template>

    <template v-else-if="operation === 'link'">
      <BaseSelect v-model="form.source_type" label="Tipo de registo">
        <option value="non_conformity">Não conformidade</option>
        <option value="corrective_action">Acção correctiva</option>
      </BaseSelect>
      <Combobox :key="form.source_type" v-model="form.candidate" title-label="Registo a associar" placeholder="Pesquisar por referência ou descrição" :load-options="loadSources" :has-error="Boolean(form.errors.source_id)" no-results-text="Nenhum registo disponível." />
      <p v-if="form.candidate" class="text-sm wrap-anywhere"><strong>{{ form.candidate.source.reference }}</strong> · {{ form.candidate.source.state }}<br />{{ form.candidate.source.title }}</p>
      <p class="pl-muted text-sm">O encerramento da reclamação aguardará {{ form.source_type === 'non_conformity' ? 'o encerramento da não conformidade e a eficácia das suas acções.' : 'a confirmação de eficácia desta acção.' }}</p>
    </template>

    <template v-else>
      <p v-if="operation === 'unlink'" class="text-sm wrap-anywhere"><strong>{{ source.reference || 'Origem indisponível' }}</strong> · {{ source.title }}</p>
      <p v-if="operation === 'resume'" class="text-sm">O pedido de informação deixará de bloquear a proposta. O cliente poderá acrescentar novos dados.</p>
      <p v-if="operation === 'return'" class="text-sm">A resposta não será publicada. A investigação volta ao responsável.</p>
      <BaseTextarea v-model="form.reason" :label="({ note: 'Observação interna', return: 'O que precisa de ser revisto?', resume: 'Porque pode prosseguir?', unlink: 'Motivo da retirada', reopen: 'Motivo da reabertura' })[operation]"
        :rows="4" :maxlength="operation === 'unlink' ? 3000 : 5000" required :error="form.errors.reason" />
      <BaseInput v-if="operation === 'reopen'" v-model="form.response_due_on" type="date" label="Nova resposta até" :min="today" required :error="form.errors.response_due_on" />
      <p v-if="sharing" class="pl-muted text-sm">O cliente receberá um aviso sobre a investigação. A justificação fica no dossier interno.</p>
    </template>

    <ComplaintFiles v-if="attach && !investigating" :form="form" :label="publicFiles ? 'Documentos para o cliente' : 'Evidências internas'"
      :hint="publicFiles && operation === 'approve' ? 'Estes documentos seguem com a resposta. As evidências da investigação ficam no laboratório.' : ''" />
    <template v-if="publicFiles && form.attachment_files.length">
      <label class="flex items-start gap-2 text-sm">
        <CheckboxInput v-model="form.share_files" class="ds-checkbox mt-1 shrink-0" /> Confirmo que estes documentos podem ser partilhados com o cliente.
      </label>
      <p v-if="form.errors.share_files" class="ds-field-error">Confirme a partilha dos documentos.</p>
    </template>
  </FormPanel>
</template>
