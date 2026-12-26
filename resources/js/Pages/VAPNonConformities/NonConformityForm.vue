<script setup>
import { computed, nextTick, ref } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { ChevronDown, Paperclip, Plus, Trash2 } from '@lucide/vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import DraftGuard from '@/Components/DraftGuard.vue'
import Combobox from '@/Components/combobox.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import { categories, severities, severityGuidance, textToWhys, whysToText } from '@/Support/nonConformity.mjs'
import { sampleTimestampInput } from '@/Utils/sampleEntryForm'

/**
 * Reporting asks for what was seen and who deals with it; the investigation can wait.
 * Editing shows the whole dossier.
 */
const props = defineProps({
  nonConformity: { type: Object, default: null },
  source: { type: Object, default: null },
  labs: { type: Array, default: () => [] },
  departments: { type: Array, default: () => [] },
  team: { type: Array, default: () => [] },
  isEditing: { type: Boolean, default: false },
})

const managedPlan = props.isEditing && props.nonConformity?.tracks_actions
const form = useForm({
  ...(props.isEditing ? { workflow_revision: props.nonConformity.workflow_revision } : {}),
  ...(props.source?.kind ? { source: { kind: props.source.kind, id: props.source.id, revision: props.source.revision, ...(props.source.kind === 'quality_objective' && { period_start: props.source.period_start }) } } : {}),
  department_id: props.nonConformity?.department_id || '',
  nc_number: props.nonConformity?.nc_number || '',
  title: props.nonConformity?.title || '',
  description: props.nonConformity?.description || '',
  status: props.nonConformity?.status || 'opened',
  severity: props.nonConformity?.severity || 'medium',
  category: props.nonConformity?.category || 'quality',
  sample_id: props.nonConformity?.sample_id || '',
  test_method: props.nonConformity?.test_method || '',
  equipment_id: props.nonConformity?.equipment_id || '',
  batch_number: props.nonConformity?.batch_number || '',
  reported_by: props.nonConformity?.reported_by || '',
  assigned_to: props.nonConformity?.assigned_to || '',
  assigned_to_id: props.nonConformity?.assigned_to_id || '',
  reported_at: formatDateForInput(props.nonConformity?.reported_at) || formatDateForInput(new Date()),
  due_date: formatDateForInput(props.nonConformity?.due_date) || '',
  occurrence_area: props.nonConformity?.occurrence_area || '',
  root_cause: props.nonConformity?.root_cause || '',
  corrective_actions: props.nonConformity?.corrective_actions || '',
  preventive_actions: props.nonConformity?.preventive_actions || '',
  comments: props.nonConformity?.comments || '',
  attachment_files: [],
  ...(!managedPlan ? { actions_present: true, actions: cloneInitialActions() } : {}),
})

const root = ref(null)
const selectedAttachmentFiles = ref([])
const actions = computed(() => form.actions ?? [])
const investigating = ref(props.isEditing || (['supplier', 'supplier_order', 'supplier_task', 'environmental_condition', 'calibration_trace', 'proficiency_test'].includes(props.source?.kind)
  && Boolean(form.comments || form.root_cause || form.corrective_actions)))
const attachmentError = computed(() => Object.entries(form.errors).find(([field]) => field.startsWith('attachment_files'))?.[1])
const existingAttachments = computed(() => props.nonConformity?.media_attachments || [])
const statusOptions = props.nonConformity?.status === 'resolved' ? [{ value: 'resolved', label: 'Resolvida: alterações exigem nova verificação' }] : [
  { value: 'opened', label: 'Aberta' },
  { value: 'in_progress', label: 'Em curso' },
]

// --- Owner: a member of the laboratory, or the name of somebody outside it ----
const people = computed(() => {
  const options = props.team.map(person => ({ value: person.id, label: person.name }))
  const current = props.nonConformity?.assigned_to_id
  // Somebody who has left the laboratory keeps the records they already had.
  return current && !options.some(person => person.value === current)
    ? [{ value: current, label: props.nonConformity.assigned_to || 'Responsável actual' }, ...options]
    : options
})
const owner = computed({
  get: () => people.value.find(person => person.value === form.assigned_to_id) ?? null,
  set: person => {
    form.assigned_to_id = person?.value ?? ''
    form.assigned_to = person?.label ?? ''
  },
})

// --- Five whys ---------------------------------------------------------------
const whys = ref(textToWhys(props.nonConformity?.root_cause))
function startWhys() {
  whys.value = [form.root_cause.trim(), '']
}
function answerWhy(index, value) {
  whys.value[index] = value
  if (index === whys.value.length - 1 && value.trim() && whys.value.length < 5) whys.value.push('')
  form.root_cause = whysToText(whys.value)
}

function cloneInitialActions() {
  return (props.nonConformity?.actions || []).filter(action => !action.deleted_at).map(action => ({
    id: action.id,
    correction: action.correction || '',
    corrective_action: action.corrective_action || '',
    due_at: formatDateForInput(action.due_at),
  }))
}

function addAction() {
  if (form.processing) return
  actions.value.push({ correction: '', corrective_action: '', due_at: '' })
}

function removeAction(index) {
  if (form.processing) return
  actions.value.splice(index, 1)
}

function selectAttachmentFiles(event) {
  if (form.processing) return
  selectedAttachmentFiles.value = Array.from(event.target.files || [])
  form.attachment_files = selectedAttachmentFiles.value
}

function removeAttachmentFile(index) {
  if (form.processing) return
  selectedAttachmentFiles.value.splice(index, 1)
  form.attachment_files = selectedAttachmentFiles.value
}

function submit() {
  if (form.processing) return
  form.clearErrors()
  form.attachment_files = selectedAttachmentFiles.value
  const options = {
    forceFormData: true,
    onError: focusFirstErrorSection,
    onHttpException: response => {
      form.setError('request', response.status === 409
        ? 'O dossier mudou ou não foi possível guardar os anexos. Reveja o registo antes de repetir. Os dados foram mantidos.'
        : 'O registo ou a autorização já não está disponível. Actualize a página antes de tentar novamente.')
      return false
    },
    onNetworkError: () => {
      form.setError('request', 'Falha de ligação. Confirme o estado do dossier antes de repetir; os dados foram mantidos.')
      return false
    },
    onCancel: () => form.setError('request', 'Operação interrompida. Confirme o estado do dossier antes de repetir.'),
  }

  if (props.isEditing) {
    form
      .transform(data => ({
        ...data,
        _method: 'put',
      }))
      .post(route('vap_non_conformities.update', props.nonConformity.id), {
        ...options,
        onFinish: () => form.transform(data => data),
      })

    return
  }

  form.post(route('vap_non_conformities.store'), options)
}

/** Takes the person to the first field to correct, opening the investigation if it is there. */
async function focusFirstErrorSection(errors) {
  if (Object.keys(errors || {}).some(field => /^(actions|attachment_files|root_cause|corrective_actions|preventive_actions|comments)/.test(field))) investigating.value = true
  await nextTick()
  const field = root.value?.querySelector('[aria-invalid="true"], .ds-field-error')
  field?.scrollIntoView({ block: 'center' })
  field?.focus?.()
}

function cancel() {
  if (form.processing) return
  router.visit(props.isEditing && props.nonConformity?.id
    ? route('vap_non_conformities.show', props.nonConformity.id)
    : ['audit_check', 'risk', 'quality_objective', 'complaint', 'equipment', 'supplier', 'supplier_order', 'supplier_task', 'environmental_condition', 'calibration_trace', 'proficiency_test'].includes(props.source?.kind) ? props.source.url : route('vap_non_conformities.index'))
}

function formatDateForInput(value) {
  return sampleTimestampInput(value)
}
</script>

<template>
  <form ref="root" class="min-w-0" :aria-busy="form.processing" @submit.prevent="submit">
    <DraftGuard :dirty="form.isDirty && !form.processing && !form.wasSuccessful" preserved-partial="linkable" />
    <p v-if="form.errors.request" role="alert" class="ds-alert ds-alert-danger mb-6">{{ form.errors.request }}</p>
    <p v-else-if="form.errors.source || form.errors.workflow_revision" role="alert" class="ds-alert ds-alert-danger mb-6">{{ form.errors.source || form.errors.workflow_revision }}</p>
    <p v-else-if="form.hasErrors" role="alert" class="ds-alert ds-alert-danger mb-6">Reveja os campos assinalados. Nada foi guardado.</p>
    <p v-if="source" class="pl-banner mb-6 text-sm">
      <span>Preenchido a partir de <Link :href="source.url" class="ds-link">{{ source.label }}</Link>. Confirme os dados antes de registar.<span v-if="source.kind?.startsWith('supplier')"> O desvio ficará associado ao fornecedor e contará na avaliação de desempenho.</span><span v-if="source.kind === 'equipment'"> A ficha ficará ligada a este dossier. As intervenções pendentes têm de ser avaliadas antes de confirmar a eficácia.</span><span v-else-if="source.kind === 'calibration_trace'"> O certificado ficará ligado a este dossier. Verifique o tratamento do problema de rastreabilidade antes de confirmar a eficácia das acções.</span><span v-else-if="source.kind === 'environmental_condition'"> A leitura ficará ligada ao dossier. Confirme a recuperação do ponto antes de verificar a eficácia das acções.</span><span v-else-if="source.kind === 'proficiency_test'"> Os resultados da ronda ainda sem dossier ficarão ligados a este. A ronda fecha depois de confirmada a eficácia das acções.</span><span v-else-if="source.kind === 'audit_check'"> A constatação ficará ligada a este dossier e às suas acções correctivas.</span><span v-else-if="source.kind === 'complaint'"> A reclamação ficará ligada ao dossier. O cliente pode receber a resposta enquanto as acções decorrem. O encerramento aguarda a verificação de eficácia.</span><span v-else-if="source.kind === 'quality_objective'"> Este dossier ficará ligado ao período do desvio. A confirmação de eficácia no objectivo aguarda a conclusão deste dossier.</span><span v-else-if="source.kind === 'risk'"> A verificação do registo de origem ficará dependente da conclusão deste dossier.</span><span v-else-if="source.kind"> A ligação ao CQ fica guardada. Se houver um lote de CQ associado, a libertação aguarda a verificação de eficácia.</span></span>
    </p>

    <section class="pl-form-section">
      <header>
        <h2 class="pl-d3">O que aconteceu</h2>
        <p>Factos observados: o quê, em que condições e como foi detectado. A causa investiga-se depois.</p>
      </header>
      <div class="pl-form-grid">
        <div class="pl-span-2"><BaseInput v-model="form.title" label="Título" placeholder="Temperatura da câmara fria acima do limite" :error="form.errors.title" maxlength="255" required /></div>
        <div class="pl-span-2"><BaseTextarea v-model="form.description" label="Descrição" :error="form.errors.description" :rows="5" maxlength="20000" required /></div>
        <fieldset class="pl-span-2 min-w-0">
          <legend class="ds-field-label">Severidade <span class="ds-field-required" aria-hidden="true">*</span></legend>
          <div class="pl-choices mt-2">
            <label v-for="(item, key) in severities" :key="key" class="pl-choice">
              <RadioInput v-model="form.severity" name="severity" :value="key" />
              <span><strong>{{ item.label }}</strong><small>{{ severityGuidance[key] }}</small></span>
            </label>
          </div>
          <p v-if="form.errors.severity" class="ds-field-error" role="alert">{{ form.errors.severity }}</p>
        </fieldset>
        <BaseSelect v-model="form.category" label="Categoria" :error="form.errors.category" required>
          <option v-for="(label, key) in categories" :key="key" :value="key">{{ label }}</option>
        </BaseSelect>
        <BaseInput v-model="form.nc_number" label="Número" hint="Sugerido pela sequência do laboratório." :error="form.errors.nc_number" maxlength="255" required />
        <BaseInput v-model="form.reported_by" label="Reportada por" :error="form.errors.reported_by" maxlength="255" required />
        <BaseInput v-model="form.reported_at" type="datetime-local" label="Data e hora do relato" :error="form.errors.reported_at" required />
      </div>
    </section>

    <section class="pl-form-section">
      <header>
        <h2 class="pl-d3">Onde</h2>
        <p>O equipamento, lote, método e área ligam este registo a outros iguais e mostram o que se repete.</p>
      </header>
      <div class="pl-form-grid">
        <BaseInput v-model="form.occurrence_area" label="Área ou bancada" :error="form.errors.occurrence_area" maxlength="255" />
        <BaseSelect v-model="form.department_id" label="Departamento" :error="form.errors.department_id">
          <option value="">Sem departamento associado</option>
          <option v-for="department in departments" :key="department.id" :value="department.id">{{ department.name }}</option>
        </BaseSelect>
        <BaseInput v-model="form.equipment_id" label="Equipamento" placeholder="Código ou nome" :error="form.errors.equipment_id" maxlength="255" />
        <BaseInput v-model="form.batch_number" label="Lote" :error="form.errors.batch_number" maxlength="255" />
        <BaseInput v-model="form.test_method" label="Método de ensaio" :error="form.errors.test_method" maxlength="255" />
        <BaseInput v-model="form.sample_id" label="Amostra" placeholder="Referência da amostra" :error="form.errors.sample_id" maxlength="255" />
      </div>
    </section>

    <section class="pl-form-section">
      <header>
        <h2 class="pl-d3">Quem trata e até quando</h2>
        <p>O responsável recebe um aviso. Sem responsável, o registo fica na lista “Sem responsável”.</p>
      </header>
      <div class="pl-form-grid">
        <div class="ds-field-group">
          <Combobox v-model="owner" title-label="Responsável" :options="people" :has-error="Boolean(form.errors.assigned_to_id)" placeholder="Pesquisar no laboratório" />
          <p v-if="form.errors.assigned_to_id" class="ds-field-error" role="alert">{{ form.errors.assigned_to_id }}</p>
        </div>
        <BaseInput v-model="form.due_date" type="datetime-local" label="Prazo de resolução" :error="form.errors.due_date" />
        <BaseInput v-if="!owner" v-model="form.assigned_to" label="Ou pessoa fora do laboratório" :error="form.errors.assigned_to" maxlength="255" />
        <BaseSelect v-model="form.status" label="Estado" :error="form.errors.status" required>
          <option v-for="option in statusOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
        </BaseSelect>
      </div>
    </section>

    <section class="pl-form-section">
      <header>
        <h2 class="pl-d3">Evidências</h2>
        <p>Fotografias, registos ou relatórios. Até 10 ficheiros de 10 MB.</p>
      </header>
      <div class="min-w-0 space-y-4">
        <label class="ds-field-group">
          <span class="ds-field-label">Anexar ficheiros</span>
          <FileInput type="file" multiple :disabled="form.processing" class="ds-field" @change="selectAttachmentFiles" />
          <span class="ds-field-hint">PDF, imagens, Word, Excel, CSV ou texto.</span>
          <span v-if="attachmentError" class="ds-field-error" role="alert">{{ attachmentError }}</span>
        </label>
        <ul v-if="selectedAttachmentFiles.length || existingAttachments.length" class="divide-y divide-[var(--pl-line)] border border-[var(--pl-line)]">
          <li v-for="(file, index) in selectedAttachmentFiles" :key="`${file.name}-${file.size}-${index}`" class="flex min-h-12 items-center gap-3 px-3 text-sm">
            <Paperclip class="size-4 shrink-0 text-[var(--pl-muted)]" aria-hidden="true" />
            <span class="min-w-0 flex-1 break-words">{{ file.name }} <span class="text-[var(--pl-muted)]">(por guardar)</span></span>
            <button type="button" class="ds-table-action ds-table-action-danger" :aria-label="`Remover ${file.name}`" @click="removeAttachmentFile(index)"><Trash2 class="h-4 w-4" aria-hidden="true" /></button>
          </li>
          <li v-for="file in existingAttachments" :key="file.id">
            <a :href="file.url" target="_blank" rel="noreferrer" class="flex min-h-12 items-center gap-3 px-3 text-sm hover:bg-[var(--pl-layer)]">
              <Paperclip class="size-4 shrink-0 text-[var(--pl-muted)]" aria-hidden="true" />
              <span class="min-w-0 flex-1 break-words">{{ file.file_name || file.name }}</span>
              <span class="pl-num text-xs text-[var(--pl-muted)]">{{ file.human_readable_size }}</span>
            </a>
          </li>
        </ul>
      </div>
    </section>

    <button v-if="!investigating" type="button" class="flex min-h-14 w-full items-center justify-between gap-3 border-y border-[var(--pl-line)] text-left text-sm font-semibold hover:text-[var(--pl-accent-text)]" aria-expanded="false" @click="investigating = true">
      Já conhece a causa? Acrescente a investigação agora
      <ChevronDown class="size-4 shrink-0" aria-hidden="true" />
    </button>

    <template v-else>
      <section class="pl-form-section">
        <header>
          <h2 class="pl-d3">Causa raiz</h2>
          <p>Pergunte porquê até chegar a algo que o laboratório pode mudar. Cinco respostas costumam bastar.</p>
        </header>
        <div class="min-w-0 space-y-3">
          <template v-if="whys">
            <BaseInput v-for="(answer, index) in whys" :key="index" :model-value="answer" :label="index ? `Porquê ${index + 1}` : 'Porque aconteceu?'" maxlength="2000" @update:model-value="answerWhy(index, $event)" />
            <button type="button" class="ds-button ds-button-quiet" @click="whys = null">Escrever em texto livre</button>
          </template>
          <template v-else>
            <BaseTextarea v-model="form.root_cause" label="Causa determinada" :error="form.errors.root_cause" :rows="4" maxlength="20000" />
            <button type="button" class="ds-button ds-button-secondary" @click="startWhys">Usar os cinco porquês</button>
          </template>
        </div>
      </section>

      <section class="pl-form-section">
        <header>
          <h2 class="pl-d3">Plano de acções</h2>
          <p>A correcção resolve o caso. A acção correctiva elimina a causa. Acções retiradas ficam arquivadas no histórico.</p>
        </header>
        <div class="min-w-0 space-y-4">
          <p v-if="managedPlan" class="text-sm">Gira as acções, os prazos e as evidências de execução no <Link class="ds-link" :href="route('vap_non_conformities.show', nonConformity.id)">plano do dossier</Link>.</p>
          <div v-else class="space-y-4">
          <p v-if="!isEditing" class="text-sm text-[var(--pl-muted)]">As propostas ficam em rascunho até definir o responsável e o critério de eficácia no dossier.</p>
          <article v-for="(action, index) in actions" :key="action.id || `new-${index}`" class="border border-[var(--pl-line)]">
            <div class="flex items-center justify-between gap-3 border-b border-[var(--pl-line)] bg-[var(--pl-layer)] py-1 pl-4 pr-2">
              <h3 class="text-sm font-semibold">Acção {{ index + 1 }}</h3>
              <button type="button" class="ds-table-action ds-table-action-danger" :aria-label="`Retirar a acção ${index + 1}`" title="Retirar" @click="removeAction(index)"><Trash2 class="h-4 w-4" aria-hidden="true" /></button>
            </div>
            <div class="pl-form-grid p-4">
              <BaseTextarea v-model="action.correction" label="Correcção imediata" :rows="3" :error="form.errors[`actions.${index}.correction`]" />
              <BaseTextarea v-model="action.corrective_action" label="Acção correctiva" :rows="3" :error="form.errors[`actions.${index}.corrective_action`]" />
              <BaseInput v-model="action.due_at" type="datetime-local" label="Prazo" :error="form.errors[`actions.${index}.due_at`]" />
            </div>
          </article>
          <button type="button" class="ds-button ds-button-secondary" @click="addAction"><Plus aria-hidden="true" /> Acrescentar acção</button>
          </div>
          <BaseTextarea v-model="form.corrective_actions" label="Resumo das acções correctivas" hint="Opcional. Acompanhe cada intervenção no plano do dossier." :error="form.errors.corrective_actions" :rows="3" maxlength="20000" />
          <BaseTextarea v-model="form.preventive_actions" label="Prevenção da repetição" placeholder="O que muda no método, na formação ou no equipamento" :error="form.errors.preventive_actions" :rows="3" maxlength="20000" />
          <BaseTextarea v-model="form.comments" label="Observações" :error="form.errors.comments" :rows="2" maxlength="20000" />
        </div>
      </section>
    </template>

    <NextStepBar :label="isEditing ? 'Dossier' : 'Registo'">
      {{ isEditing && nonConformity.status === 'resolved' ? 'Alterar dados de um dossier resolvido exige nova verificação.' : form.isDirty || selectedAttachmentFiles.length ? 'Há alterações por guardar.' : isEditing ? 'Sem alterações por guardar.' : 'Título, descrição e severidade bastam para registar.' }}
      <template #actions>
        <button type="button" class="ds-button ds-button-ghost" :disabled="form.processing" @click="cancel">Cancelar</button>
        <button type="submit" class="ds-button ds-button-primary" :disabled="form.processing">{{ form.processing ? 'A guardar…' : isEditing ? 'Guardar dossier' : 'Registar' }}</button>
      </template>
    </NextStepBar>
  </form>
</template>
