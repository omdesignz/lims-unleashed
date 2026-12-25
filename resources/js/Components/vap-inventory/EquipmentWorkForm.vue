<script setup>
import SupplierNotice from '@/Components/vap-inventory/SupplierNotice.vue'
import { serviceScope } from '@/Support/supplierAssessments.mjs'
import { computed, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Plus, X } from '@lucide/vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import CheckboxInput from '@/Components/base/CheckboxInput.vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import AuditEvidenceFiles from '@/Pages/QMS/partials/AuditEvidenceFiles.vue'
import { formatDate } from '@/Utils/presentation.mjs'
import { afterDays, checkPayload, checkVerdict, evaluateCheck, freshChecks, impactStart, newCheck, workLabels } from '@/Support/equipment.mjs'

const props = defineProps({
  record: { type: Object, required: true },
  item: { type: Object, required: true },
  operation: { type: String, required: true },
  task: { type: Object, default: null },
  suppliers: { type: Array, default: () => [] },
})
const emit = defineEmits(['closed'])
const { record, operation, task, item } = props
const verifying = operation === 'verify'
const assessing = operation === 'assess'
const execution = task || (assessing ? record.pending_certificate : null)
const decision = ['release', 'retire'].includes(operation)
const recurring = operation === 'plan' && task
const title = recurring ? 'Planear próxima intervenção' : workLabels[operation]
const defaults = { configure: 'Guardar plano', plan: 'Planear', start: 'Iniciar', stop: 'Interromper', complete: 'Concluir', assess: 'Guardar decisão', verify: 'Guardar verificação' }
const advice = {
  start: 'Durante a manutenção o equipamento deixa de estar disponível para ensaios. Registe a execução quando a intervenção terminar.',
  stop: 'A tarefa continua em aberto e o equipamento fica fora de uso até nova verificação e autorização.',
  hold: 'O equipamento ficará indisponível. Os lotes de CQ interno com resultados no período indicado terão de ser revistos.',
  return: 'A verificação fica no histórico. Antes de autorizar o uso será necessário registar uma nova verificação.',
  retire: 'O equipamento deixa de estar disponível para novas intervenções. Esta decisão encerra os pedidos de verificação pendentes e preserva o histórico.',
  reactivate: 'A utilização permanece bloqueada até nova verificação e autorização.',
  release: 'Confirme os controlos e as restrições de utilização. Esta decisão responde aos pedidos pendentes. Cada origem conserva o seu próprio seguimento.',
}
const form = useForm({
  operation, context_lab_id: record.context_lab_id, revision: record.revision,
  owner_id: record.owner_id ?? '', critical: record.critical, calibration_required: record.calibration_required,
  procedure: record.procedure ?? item.acceptance_criteria ?? '', interval_days: record.interval_days ?? '', first_due_on: '',
  reason: '', impact_assessment: '', affected_from: impactStart(record, item),
  reference: '', notes: '', verified_on: record.today, verification_due_on: afterDays(record.today, record.interval_days),
  checks: verifying ? freshChecks(record, item) : [], attachment_files: [],
  task_id: task?.id ?? null, task_revision: task?.revision ?? '', name: task?.name ?? '', description: task?.description ?? '',
  category_id: task?.category_id ?? '', supplier_id: task?.supplier_id ?? '', acceptance_criteria: task?.acceptance_criteria ?? '',
  periodicity: task?.periodicity ?? '', periodicity_unit: task?.periodicity_unit ?? '', due_date: task?.due_date ?? record.today,
  performed_on: assessing ? execution.performed_on : record.today, result: recurring ? '' : task?.result ?? '',
  as_found_failed: false, calibration_status: assessing ? '' : task?.calibration_status ?? '',
  calibration_certificate_no: task?.calibration_certificate_no ?? '', valid_until: assessing && task?.due_date > task?.performed_on ? task.due_date : '',
})
const errors = computed(() => Object.keys(form.errors).filter(key => !key.startsWith('attachment_files')))
const supplier = computed(() => props.suppliers.find(row => row.id === Number(form.supplier_id)))
const scope = computed(() => task && !recurring ? (task.calibration ? 'calibration' : 'maintenance')
  : serviceScope(record.categories?.find(row => row.id === Number(form.category_id))?.code))
const verdict = computed(() => checkVerdict(form.checks))
const showPeriod = computed(() => operation === 'hold' || (verifying && verdict.value === 'fail')
  || ((assessing || operation === 'complete' && task?.calibration) && (form.calibration_status === 'rejected' || form.as_found_failed)))
const periodEnd = computed(() => verifying ? form.verified_on : operation === 'hold' ? record.today : form.performed_on)
watch(periodEnd, end => {
  if (end && form.affected_from > end) form.affected_from = ''
}, { immediate: true })
const deadline = computed(() => afterDays(form.verified_on, record.interval_days))
const lastVerification = record.last_check
watch(deadline, (value, previous) => {
  if (!form.verification_due_on || form.verification_due_on === previous) form.verification_due_on = value
})
watch(() => form.periodicity, value => {
  if (!value) form.periodicity_unit = ''
  else if (!form.periodicity_unit) form.periodicity_unit = 'months'
})

function submit() {
  const block = supplier.value?.qualification?.blocked[scope.value]
  if (block && ['plan', 'start'].includes(operation)) {
    form.setError('supplier_id', block)
    return
  }
  form.transform(data => ({
    ...data,
    ...(verifying && { checks: data.checks.map(checkPayload), verification_due_on: verdict.value === 'fail' ? null : data.verification_due_on }),
    affected_from: showPeriod.value ? data.affected_from : null,
    valid_until: data.calibration_status === 'approved' ? data.valid_until : null,
  })).post(route('vap-inventory.equipment.work', item.id), { preserveScroll: true, onSuccess: () => emit('closed') })
}
</script>

<template>
  <FormPanel :form="form" :title="title" :size="verifying ? 'wide' : 'narrow'" :save="defaults[operation] || title"
    :description="[item.internal_code || item.code, item.name].filter(Boolean).join(' · ')" :general="errors" @submit="submit" @closed="emit('closed')">
    <div v-if="task" class="grid gap-1 text-sm">
      <strong class="wrap-anywhere">{{ task.number }} · {{ task.name }}</strong>
      <p class="pl-muted">{{ task.category }}<template v-if="!assessing"> · {{ recurring ? 'Próxima' : 'Prevista para' }} {{ formatDate(task.due_date) }}</template><template v-if="task.supplier"> · {{ task.supplier }}</template></p>
      <SupplierNotice v-if="['start', 'complete'].includes(operation)" :supplier="supplier" :scope="scope" editing />
      <p v-if="task.acceptance_criteria" class="wrap-anywhere">{{ task.acceptance_criteria }}</p>
    </div>
    <p v-if="advice[operation]" class="pl-banner text-sm" :class="{ 'pl-banner-warn': ['hold','retire','stop'].includes(operation) }">{{ advice[operation] }}</p>
    <template v-if="operation === 'configure'">
      <BaseSelect v-model="form.owner_id" label="Responsável pelo equipamento" placeholder="Escolher pessoa" required :error="form.errors.owner_id">
        <option v-for="person in record.people" :key="person.id" :value="person.id">{{ person.name }}</option>
      </BaseSelect>
      <BaseTextarea v-model="form.procedure" label="Procedimento e critérios de aceitação" :rows="3" placeholder="Indique o procedimento, os pontos a verificar e as tolerâncias." required :error="form.errors.procedure" />
      <BaseInput v-model="form.interval_days" type="number" label="Intervalo entre verificações, em dias" min="1" max="3650" required :error="form.errors.interval_days" />
      <BaseInput v-if="!record.verified_on" v-model="form.first_due_on" type="date" label="Prazo da primeira verificação"
        :max="record.verification_due_on || undefined" :error="form.errors.first_due_on"
        :hint="record.verification_due_on ? 'Prazo actual de ' + formatDate(record.verification_due_on) + '. Só é possível antecipar esta data.' : 'Opcional. A data ficará na agenda da qualidade.'" />
      <div class="grid gap-4 text-sm">
        <label class="flex items-start gap-3"><CheckboxInput v-model="form.calibration_required" class="ds-checkbox mt-1" :disabled="Boolean(record.calibration_disposition)" />
          <span><strong>Calibração obrigatória</strong><small class="block pl-muted">Exige datas válidas e rastreabilidade antes de permitir o uso.</small></span></label>
        <label class="flex items-start gap-3"><CheckboxInput v-model="form.critical" class="ds-checkbox mt-1" />
          <span><strong>Equipamento crítico</strong><small class="block pl-muted">Quem verifica não pode autorizar o uso.</small></span></label>
      </div>
      <p v-if="['available','review'].includes(record.status.state)" class="pl-banner pl-banner-warn text-sm">Alterar a criticidade, o procedimento ou a obrigação de calibrar exige uma nova verificação. Alterar o intervalo não prolonga a validade actual.</p>
    </template>
    <template v-else-if="operation === 'plan'">
      <BaseInput v-model="form.name" label="Intervenção" placeholder="Ex. Manutenção preventiva" required maxlength="255" :error="form.errors.name" />
      <BaseSelect v-model="form.category_id" label="Categoria de manutenção" required :disabled="Boolean(recurring)" :error="form.errors.category_id">
        <option v-for="category in record.categories" :key="category.id" :value="category.id">{{ category.code }} · {{ category.name }}</option>
      </BaseSelect>
      <p v-if="!record.categories.length" class="pl-banner pl-banner-warn text-sm">Registe uma categoria de manutenção antes de planear a intervenção.</p>
      <BaseInput v-model="form.due_date" type="date" label="Data prevista" required :error="form.errors.due_date" />
      <div class="grid gap-3 sm:grid-cols-2">
        <BaseInput v-model="form.periodicity" type="number" min="1" max="10000" label="Repetir a cada" placeholder="Sem repetição" :error="form.errors.periodicity" />
        <BaseSelect v-model="form.periodicity_unit" label="Unidade de tempo" :disabled="!form.periodicity" :error="form.errors.periodicity_unit">
          <option value="days">Dias</option><option value="weeks">Semanas</option><option value="months">Meses</option><option value="years">Anos</option>
        </BaseSelect>
      </div>
      <BaseSelect v-model="form.supplier_id" label="Execução" :error="form.errors.supplier_id">
        <option value="">Equipa interna</option>
        <option v-for="supplier in suppliers" :key="supplier.id" :value="supplier.id">{{ supplier.name }}</option>
      </BaseSelect>
      <SupplierNotice :supplier="supplier" :scope="scope" editing />
      <BaseInput v-model="form.acceptance_criteria" label="Critério de aceitação" maxlength="255" :error="form.errors.acceptance_criteria" />
      <BaseTextarea v-model="form.description" label="Trabalhos previstos" :rows="2" :error="form.errors.description" />
    </template>
    <template v-else-if="operation === 'complete' || assessing">
      <div v-if="assessing" class="grid gap-1 text-sm">
        <strong>Executada em {{ formatDate(execution.performed_on) }}</strong>
        <a v-if="record.certificate_url" :href="record.certificate_url" class="ds-link">Certificado {{ execution.certificate || execution.calibration_certificate_no }}</a>
        <p class="whitespace-pre-line wrap-anywhere">{{ execution.result }}</p>
      </div>
      <template v-else>
        <BaseInput v-model="form.performed_on" label="Data de execução" type="date" required :max="record.today" :error="form.errors.performed_on" />
        <BaseTextarea v-model="form.result" label="Trabalhos realizados e resultado" :rows="3" required :error="form.errors.result" />
      </template>
      <template v-if="assessing || task?.calibration">
        <BaseSelect v-model="form.calibration_status" label="Decisão metrológica" required :error="form.errors.calibration_status">
          <option value="approved">Aprovada</option><option value="rejected">Reprovada</option><option v-if="!assessing" value="pending">Pendente</option>
        </BaseSelect>
        <BaseInput v-if="!assessing || !record.certificate_url" v-model="form.calibration_certificate_no" label="Número do certificado" maxlength="255" :error="form.errors.calibration_certificate_no" />
        <BaseInput v-if="form.calibration_status === 'approved'" v-model="form.valid_until" label="Válida até" type="date" :required="assessing || !task.periodicity"
          :min="afterDays(form.performed_on, 1)" :hint="!assessing && task?.periodicity ? 'Deixe em branco para usar a periodicidade da tarefa.' : ''" :error="form.errors.valid_until" />
        <label v-if="form.calibration_status !== 'rejected'" class="flex items-start gap-3 text-sm">
          <CheckboxInput v-model="form.as_found_failed" class="ds-checkbox mt-1" />
          <span><strong>Desvio antes do ajuste</strong><small class="block pl-muted">Rever os resultados anteriores, mesmo que a calibração final seja aprovada.</small></span>
        </label>
        <BaseTextarea v-if="assessing" v-model="form.reason" label="Fundamento da decisão" required :rows="3" :error="form.errors.reason" />
      </template>
      <p class="text-sm pl-muted">{{ form.calibration_status === 'pending' ? 'O equipamento ficará fora de uso até decidir esta calibração, verificar a aptidão e autorizar o uso.' : form.calibration_status === 'rejected' ? 'O equipamento ficará fora de uso. Reveja os resultados afectados e registe uma nova calibração.' : 'O equipamento ficará indisponível até verificar a aptidão e autorizar o uso.' }}</p>
    </template>
    <template v-else-if="verifying">
      <p v-if="record.procedure" class="pl-banner text-sm whitespace-pre-line wrap-anywhere">{{ record.procedure }}</p>
      <div class="grid gap-4 sm:grid-cols-2">
        <BaseInput v-model="form.verified_on" label="Data da verificação" type="date" required :max="record.today" :error="form.errors.verified_on" />
        <BaseInput v-model="form.reference" label="Método ou padrão de referência" required maxlength="500" :error="form.errors.reference" />
      </div>
      <fieldset v-for="(row, index) in form.checks" :key="index" class="pl-panel grid min-w-0 gap-4 p-4">
        <legend class="sr-only">Controlo {{ index + 1 }}</legend>
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div class="flex items-center gap-2">
            <span class="pl-k">Controlo {{ index + 1 }}</span>
            <StatusChip v-if="evaluateCheck(row).passed !== null" :tone="evaluateCheck(row).passed ? 'ok' : 'bad'">{{ evaluateCheck(row).passed ? 'Conforme' : 'Não conforme' }}</StatusChip>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <div class="pl-segmented" role="group" :aria-label="'Tipo de controlo ' + (index + 1)">
              <button type="button" :aria-pressed="row.kind === 'observation'" @click="row.kind = 'observation'">Observação</button>
              <button type="button" :aria-pressed="row.kind === 'measurement'" @click="row.kind = 'measurement'">Medição</button>
            </div>
            <button v-if="form.checks.length > 1" type="button" class="ds-icon-button" :aria-label="'Remover controlo ' + (index + 1)" @click="form.checks.splice(index, 1)"><X class="size-4" aria-hidden="true" /></button>
          </div>
        </div>
        <BaseInput v-model="row.label" required label="Critério de aceitação" maxlength="500" :error="form.errors['checks.' + index + '.label']" />
        <template v-if="row.kind === 'measurement'">
          <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
            <BaseInput v-model="row.target" label="Valor de referência" inputmode="decimal" required :error="form.errors['checks.' + index + '.target']" />
            <BaseInput v-model="row.measured" label="Valor medido" inputmode="decimal" required :error="form.errors['checks.' + index + '.measured']" />
            <BaseInput v-model="row.tolerance" label="Tolerância ±" inputmode="decimal" required :error="form.errors['checks.' + index + '.tolerance']" />
            <BaseInput v-model="row.unit" label="Unidade" maxlength="50" required :error="form.errors['checks.' + index + '.unit']" />
          </div>
          <p aria-live="polite" class="text-sm pl-muted">
            <template v-if="evaluateCheck(row).passed !== null">Desvio medido <strong class="pl-num">{{ String(evaluateCheck(row).difference).replace('.', ',') }} {{ row.unit }}</strong></template>
            <template v-else>Use até seis casas decimais. O limite de tolerância está incluído.</template>
          </p>
        </template>
        <div v-else class="grid gap-4 sm:grid-cols-[minmax(0,1fr)_13rem]">
          <BaseInput v-model="row.observation" label="Resultado observado" maxlength="1000" required :error="form.errors['checks.' + index + '.observation']" />
          <BaseSelect v-model="row.outcome" label="Conclusão" required :error="form.errors['checks.' + index + '.outcome']">
            <option value="pass">Conforme</option><option value="fail">Não conforme</option>
          </BaseSelect>
        </div>
      </fieldset>
      <div class="flex flex-wrap items-center justify-between gap-2">
        <button type="button" class="ds-button ds-button-secondary" :disabled="form.checks.length >= 50" @click="form.checks.push(newCheck())"><Plus class="size-4" aria-hidden="true" /> Adicionar controlo</button>
        <span class="text-sm pl-muted" role="status">{{ verdict === 'fail' ? 'Equipamento fora de uso' : verdict === 'pass' ? 'Conforme · Requer autorização' : 'Controlos por concluir' }}</span>
      </div>
      <BaseInput v-if="verdict !== 'fail'" v-model="form.verification_due_on" type="date" label="Próxima verificação" required
        :min="record.today" :max="deadline || undefined" :hint="deadline ? 'Prazo do plano até ' + formatDate(deadline) : ''" :error="form.errors.verification_due_on" />
      <BaseTextarea v-model="form.notes" label="Observações e medidas tomadas" :rows="2" :error="form.errors.notes" />
    </template>
    <template v-else-if="operation !== 'start'">
      <div v-if="operation === 'release' && lastVerification" class="grid gap-2 text-sm">
        <strong>{{ lastVerification.by }} · {{ formatDate(lastVerification.details.verified_on) }}</strong>
        <p>{{ lastVerification.details.reference }} · Próxima verificação em {{ formatDate(record.verification_due_on) }}</p>
        <div v-for="(check, index) in lastVerification.details.checks" :key="index" class="border-t border-[var(--pl-line)] pt-2 wrap-anywhere">
          <strong>{{ check.label }}</strong>
          <p v-if="check.kind === 'measurement'" class="pl-num">{{ check.measured }} {{ check.unit }} · Referência {{ check.target }} ± {{ check.tolerance }} {{ check.unit }}</p>
          <p v-else>{{ check.observation }}</p>
        </div>
        <p v-if="lastVerification.details.notes" class="whitespace-pre-line wrap-anywhere">{{ lastVerification.details.notes }}</p>
        <a v-for="file in lastVerification.files" :key="file.id" :href="route('vap-inventory.equipment.evidence', [item.id, file.id])" class="ds-link">{{ file.name }}</a>
      </div>
      <template v-if="decision && record.impact_required">
        <p class="pl-banner pl-banner-warn text-sm">Resultados identificados no período em avaliação · {{ record.affected_count }}. Consulte as ligações da ficha e confirme também utilizações sem registo electrónico.</p>
        <BaseTextarea v-model="form.impact_assessment" label="Impacto e medidas tomadas" required :rows="3" placeholder="Indique o período, os resultados revistos e as decisões tomadas." :error="form.errors.impact_assessment" />
      </template>
      <BaseTextarea v-model="form.reason" :label="operation === 'release' ? 'Fundamento da autorização' : 'Motivo'" required :rows="3" :error="form.errors.reason" />
    </template>
    <BaseInput v-if="showPeriod" v-model="form.affected_from" label="Avaliar resultados desde" type="date" :max="periodEnd || record.today"
      hint="Sem data, serão considerados todos os resultados associados a partir da última verificação ou calibração disponível." :error="form.errors.affected_from" />
    <AuditEvidenceFiles v-if="['hold','verify','release','retire','complete','assess'].includes(operation)" v-model="form.attachment_files" :form="form" :disabled="form.processing" />
  </FormPanel>
</template>
