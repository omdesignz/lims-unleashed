<script setup>
import { computed, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import NonConformityPanel from './NonConformityPanel.vue'
import { textToWhys, whysToText } from '@/Support/nonConformity.mjs'
import { laboratoryDate, shiftCalendarDay } from '@/Utils/presentation.mjs'

const props = defineProps({
  record: { type: Object, required: true },
  operation: { type: String, required: true },
  chartResponse: { type: String, default: null },
  action: { type: Object, default: null },
  workers: { type: Array, required: true },
})
const emit = defineEmits(['close'])
const revising = Boolean(props.action?.implemented_at || props.action?.checked_at)
const titles = {
  investigate: 'Investigar o desvio',
  plan: revising ? 'Rever intervenção' : props.action ? 'Editar acção' : 'Planear acção correctiva',
  implement: 'Registar execução',
  withdraw: 'Retirar acção do plano',
}
const labels = {
  investigate: 'Guardar investigação',
  plan: revising ? 'Guardar novo plano' : 'Guardar acção',
  implement: 'Confirmar execução',
  withdraw: 'Retirar acção',
}
const ownerId = props.action?.assigned_to_id ?? props.record.assigned_to_id
const initial = {
  investigate: {
    containment: props.record.containment ?? '',
    impact_assessment: props.record.impact_assessment ?? '',
    root_cause: props.record.root_cause ?? '',
    preventive_actions: props.record.preventive_actions ?? '',
  },
  plan: {
    action_id: props.action?.id ?? null,
    correction: props.action?.correction ?? '',
    corrective_action: props.action?.corrective_action ?? '',
    assigned_to_id: props.workers.some(person => person.id === ownerId) ? ownerId : '',
    due_at: revising ? '' : laboratoryDate(props.action?.due_at || props.record.due_date, true),
    effectiveness_criterion: props.action?.effectiveness_criterion ?? '',
    verification_due_on: revising ? '' : laboratoryDate(props.action?.verification_due_on),
    reason: '',
  },
  implement: { action_id: props.action?.id, evidence: '' },
  withdraw: { action_id: props.action?.id, evidence: '' },
}
const form = useForm({
  request_id: crypto.randomUUID(), workflow_revision: props.record.workflow_revision,
  ...initial[props.operation], attachment_files: [],
})
const stale = computed(() => form.workflow_revision !== props.record.workflow_revision || Boolean(form.errors.workflow_revision))
const whys = ref(textToWhys(form.root_cause))
function answerWhy(index, value) {
  whys.value[index] = value
  if (index === whys.value.length - 1 && value.trim() && whys.value.length < 5) whys.value.push('')
  form.root_cause = whysToText(whys.value)
}
function submit() {
  if (form.processing || stale.value) return
  form.post(route('vap_non_conformities.work', [props.record.id, props.operation]), {
    preserveScroll: true,
    onSuccess: () => emit('close'),
    onHttpException: response => {
      form.setError('request', response.status === 409
        ? 'O registo já mudou. Confira a versão guardada antes de repetir.'
        : 'Não foi possível guardar esta etapa. O rascunho foi mantido.')
      return false
    },
    onNetworkError: () => { form.setError('request', 'Ligação interrompida. Pode repetir o envio sem duplicar o registo.'); return false },
    onCancel: () => form.setError('request', 'Pedido cancelado. Os dados foram mantidos.'),
  })
}
</script>

<template>
  <NonConformityPanel v-model:files="form.attachment_files" :title="titles[operation]" :description="record.nc_number + ' · ' + record.title"
    :submit-label="labels[operation]" :processing="form.processing" :errors="form.errors" :dirty="form.isDirty"
    :disabled="stale || (operation === 'plan' && !workers.length)" :danger="operation === 'withdraw'" @close="emit('close')" @submit="submit">
    <p v-if="stale" role="alert" class="ds-alert ds-alert-danger">Este rascunho ficou desactualizado. Copie os dados necessários e reveja o dossier antes de continuar.</p>
    <p v-if="!record.tracks_actions" class="pl-banner text-sm">Ao guardar, este dossier passa a exigir investigação, execução documentada e verificação por acção.</p>
    <template v-if="operation === 'investigate'">
      <p class="text-sm text-[var(--pl-muted)]">Registe já a contenção. Pode completar o impacto e a causa à medida que apura os factos.</p>
      <div v-if="chartResponse && !record.containment" class="space-y-2 border-l-2 border-[var(--pl-accent-text)] pl-3 text-sm">
        <p class="font-semibold">Resposta na carta à data da abertura</p>
        <p class="whitespace-pre-line wrap-anywhere">{{ chartResponse }}</p>
        <button v-if="!form.containment && chartResponse.length <= 10000" type="button" class="ds-link" @click="form.containment = chartResponse">Usar na contenção</button>
        <p class="text-xs text-[var(--pl-muted)]">Confirme o texto antes de guardar. A contenção fica visível a quem consultar o dossier.</p>
      </div>
      <BaseTextarea v-model="form.containment" label="Contenção imediata" hint="O que ficou retido ou protegido? Se não se aplica, justifique." :error="form.errors.containment" :rows="3" maxlength="10000" required />
      <BaseTextarea v-model="form.impact_assessment" label="Avaliação do impacto" hint="Indique lotes, resultados ou relatórios afectados e quem foi informado." :error="form.errors.impact_assessment" :rows="3" maxlength="10000" />
      <div class="space-y-2">
        <template v-if="whys">
          <BaseInput v-for="(answer, i) in whys" :key="i" :model-value="answer" :label="i ? 'Porquê ' + (i + 1) : 'Porque aconteceu?'" maxlength="1950" @update:model-value="answerWhy(i, $event)" />
          <button type="button" class="ds-link text-sm" @click="whys = null">Voltar ao texto livre</button>
        </template>
        <template v-else>
          <BaseTextarea v-model="form.root_cause" label="Causa raiz" hint="Que evidência sustenta a causa identificada?" :error="form.errors.root_cause" :rows="3" maxlength="10000" />
          <button v-if="form.root_cause.length <= 1950 && !form.root_cause.includes('\n')" type="button" class="ds-link text-sm" @click="whys = [form.root_cause.trim(), '']">Usar os cinco porquês</button>
        </template>
      </div>
      <BaseTextarea v-model="form.preventive_actions" label="Prevenção da repetição (opcional)" :error="form.errors.preventive_actions" :rows="2" maxlength="10000" />
    </template>
    <template v-else-if="operation === 'plan'">
      <template v-if="revising">
        <p class="pl-banner text-sm">A execução e a avaliação anteriores ficam no histórico. A nova intervenção exige outra execução.</p>
        <p v-if="action.evidence" class="text-sm whitespace-pre-line wrap-anywhere"><strong>Última avaliação · </strong>{{ action.evidence }}</p>
        <BaseTextarea v-model="form.reason" label="Motivo da revisão" :rows="2" :error="form.errors.reason" maxlength="10000" required />
      </template>
      <BaseTextarea v-model="form.corrective_action" label="Acção correctiva" hint="O que muda para eliminar a causa do desvio?" :error="form.errors.corrective_action" :rows="3" maxlength="10000" required />
      <BaseTextarea v-model="form.correction" label="Correcção imediata (opcional)" :rows="2" :error="form.errors.correction" maxlength="10000" />
      <p v-if="!workers.length" class="ds-field-error" role="alert">O laboratório não tem um membro activo com acesso ao plano de acções.</p>
      <BaseSelect v-else v-model="form.assigned_to_id" label="Responsável pela execução" :error="form.errors.assigned_to_id" required>
        <option value="">Escolher membro do laboratório</option>
        <option v-for="person in workers" :key="person.id" :value="person.id">{{ person.name }}</option>
      </BaseSelect>
      <BaseInput v-model="form.due_at" type="datetime-local" label="Executar até" :error="form.errors.due_at" required />
      <BaseTextarea v-model="form.effectiveness_criterion" label="Critério de eficácia" hint="Que resultado observável permitirá concluir que a acção funcionou?" :error="form.errors.effectiveness_criterion" :rows="3" maxlength="10000" required />
      <div class="space-y-2">
        <BaseInput v-model="form.verification_due_on" type="date" label="Verificar eficácia até" :min="form.due_at?.slice(0, 10) || undefined" :error="form.errors.verification_due_on" required />
        <div v-if="laboratoryDate(form.due_at)" class="flex flex-wrap gap-2" role="group" aria-label="Dias após o prazo de execução">
          <button v-for="days in [7, 14, 30]" :key="days" type="button" class="ds-chip" @click="form.verification_due_on = shiftCalendarDay(laboratoryDate(form.due_at), days)">+ {{ days }} dias</button>
        </div>
      </div>
    </template>
    <template v-else>
      <div class="space-y-2 text-sm wrap-anywhere">
        <p class="font-semibold whitespace-pre-line">#{{ action.id }} · {{ action.corrective_action || action.correction }}</p>
        <p v-if="action.effectiveness_criterion"><strong>Critério de eficácia · </strong>{{ action.effectiveness_criterion }}</p>
      </div>
      <template v-if="operation === 'implement'">
        <BaseTextarea v-model="form.evidence" label="Evidência de execução" hint="Descreva o que foi feito e indique o registo que o confirma." :error="form.errors.evidence" :rows="5" maxlength="10000" required />
        <p class="text-sm text-[var(--pl-muted)]">O seu nome e a data ficam associados à execução. A eficácia será avaliada na etapa de verificação.</p>
      </template>
      <template v-else>
        <p class="pl-banner text-sm">Esta acção sai do plano activo e mantém-se no histórico. Para resolver o dossier é necessária, pelo menos, uma intervenção executada.</p>
        <BaseTextarea v-model="form.evidence" label="Motivo da retirada" :error="form.errors.evidence" :rows="4" maxlength="10000" required />
      </template>
    </template>
  </NonConformityPanel>
</template>
