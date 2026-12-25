<script setup>
import { computed, ref, watch } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import axios from 'axios'
import { Menu, MenuButton, MenuItem, MenuItems } from '@headlessui/vue'
import { Archive, Ban, Check, ChevronDown, FileText, FolderInput, Pencil, Plus, TextCursorInput, Trash2, Upload, X } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import Journey from '@/Components/plano/Journey.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import DocumentAction from './partials/DocumentAction.vue'
import DistributionList from './partials/DistributionList.vue'
import DocumentDraft from '@/Components/DocumentDraft.vue'
import LinkedDocuments from '@/Components/LinkedDocuments.vue'
import LinkedTraining from '@/Components/LinkedTraining.vue'
import DocumentForm from './partials/DocumentForm.vue'
import RevisionList from './partials/RevisionList.vue'
import RevisionViewer from './partials/RevisionViewer.vue'
import { confidentiality, journey, levels, nextStep, numberOf, previewStep, previousRecipients, recipients, revisionGuard, reviewDue, states, taskStates, titleOf } from '@/Support/documents.mjs'
import { stageOf, stages } from '@/Support/nonConformity.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  document: { type: Object, required: true },
  trail: { type: Array, default: () => [] },
  versions: { type: Array, required: true },
  today: { type: String, required: true },
  readOnly: Boolean,
  selectedVersion: { type: String, default: null },
  distributions: { type: Array, default: () => [] },
  qualityDocuments: { type: Object, default: null },
  competence: { type: Object, default: null },
  reading: { type: Object, default: null },
  can: { type: Object, required: true },
  tasks: { type: Array, default: () => [] },
  access: { type: Array, default: () => [] },
  history: { type: Array, default: () => [] },
  nonConformities: { type: Array, default: () => [] },
  people: { type: Array, default: () => [] },
  folders: { type: Array, default: () => [] },
  types: { type: Array, default: () => [] },
  categories: { type: Array, default: () => [] },
  others: { type: Array, default: () => [] },
})

const picked = ref(props.selectedVersion)
const next = computed(() => nextStep(props))
const working = computed(() => props.versions.find(version => version.working))
const shown = computed(() => props.versions.find(version => version.id === picked.value)
  ?? (next.value?.actions.some(action => ['submit', 'approve', 'sendBack', 'agree'].includes(action)) ? working.value : props.versions.find(version => version.in_force)) ?? props.versions[0])
const step = computed(() => previewStep(next.value, props.document, shown.value, props.readOnly))
const canRevise = computed(() => !props.readOnly && props.can.write && ['draft', 'effective'].includes(props.document.state))
const canCompose = computed(() => canRevise.value && working.value?.preview === 'text' && working.value.size <= 1_000_000 && /\.txt$/i.test(props.document.name))
const acting = ref(null)
const editing = ref(false)
const drafting = ref(false)
const selectedCopy = ref(null)
const available = computed(() => recipients(props.document, props.people, props.distributions, props.reading))
const previous = computed(() => previousRecipients(props.document, props.distributions, available.value))
const changes = computed(() => props.qualityDocuments?.entries.filter(row => row.pending) ?? [])
const hasDistribution = computed(() => Boolean(props.reading || props.distributions.length || (props.can.approve && props.document.in_force && !props.readOnly)))
const reminders = computed(() => props.distributions.filter(copy => copy.remind).length)
const buttons = {
  submit: 'Enviar para revisão', approve: 'Aprovar', sendBack: 'Devolver', reviewed: 'Rever sem alterações', revise: 'Nova revisão', agree: 'Dar parecer', acknowledge: 'Li e compreendi', restore: 'Repor na biblioteca',
}
const request = useForm({})
const pending = computed(() => props.tasks.filter(task => task.current && ['pending', 'in_progress'].includes(task.status)))
const mine = computed(() => pending.value.find(task => task.mine))
watch(() => props.selectedVersion, id => { picked.value = id })
watch(() => props.document.version_id, () => { picked.value = null })
function act(action, copy = null) {
  if (props.readOnly || request.processing) return
  request.clearErrors()
  if (action === 'show') picked.value = step.value.version
  else if (action === 'acknowledge' && props.reading.version_id === shown.value?.id) {
    request.transform(() => ({ version_id: props.reading.version_id })).post(route('files.acknowledge', props.document.id), { preserveScroll: true })
  } else if (action === 'restore') {
    request.transform(() => revisionGuard(props.document)).post(route('files.restore', props.document.id), { preserveScroll: true })
  } else if (action !== 'acknowledge') {
    selectedCopy.value = copy
    acting.value = action
  }
}

const confirming = ref(null)
const questions = {
  archive: ['Arquivar documento?', 'Deixa de poder ser usado. Pode repô-lo a partir do arquivo, com todas as revisões.', 'Arquivar'],
  destroy: ['Eliminar em definitivo?', 'O documento e todas as suas revisões são apagados. Não é possível recuperá-los.', 'Eliminar'],
  restoreVersion: ['Repor esta revisão?', 'O conteúdo volta como uma nova revisão, em rascunho. Nada do que existe se perde.', 'Repor'],
  revoke: ['Retirar o acesso?', 'A pessoa deixa de ver este documento, a não ser que esteja aberto a todo o laboratório.', 'Retirar acesso'],
}
const ask = (kind, record = null) => { request.clearErrors(); confirming.value = { kind, record } }
function confirmed() {
  if (request.processing) return
  const { kind, record } = confirming.value
  const done = { preserveScroll: true, onSuccess: () => { confirming.value = null; picked.value = null } }
  const id = props.document.id
  request.transform(() => revisionGuard(props.document))
  if (kind === 'archive') request.post(route('files.archive', id), done)
  if (kind === 'destroy') request.delete(route('files.destroy', id), done)
  if (kind === 'restoreVersion') request.transform(() => ({ ...revisionGuard(props.document), change_reason: `Reposição da ${record.revision_code}` })).post(route('files.versions.restore', { file: id, version: record.id }), done)
  if (kind === 'revoke') request.delete(route('files.access.revoke', { file: id, user: record.id }), done)
}

const comment = ref('')
const sending = ref(false)
const commentError = ref('')
const selectedTask = ref(null)
const discussed = computed(() => mine.value ?? (props.can.write ? pending.value.find(task => task.id === selectedTask.value) ?? pending.value[0] : null))
async function say() {
  if (sending.value || !comment.value.trim()) return
  sending.value = true
  commentError.value = ''
  try {
    await axios.post(route('workflow.tasks.add-comment', discussed.value.id), { comment: comment.value })
    comment.value = ''
    router.reload({ only: ['tasks'] })
  } catch (error) { commentError.value = Object.values(error.response?.data?.errors ?? {}).flat()[0] ?? 'Não foi possível guardar o comentário.' }
  sending.value = false
}
const tag = ref('')
async function saveTags(tags) {
  await axios.put(route('files.tags.update', props.document.id), { tags })
  tag.value = ''
  router.reload({ only: ['document', 'flash'] })
}
const addTag = () => { const name = tag.value.trim(); if (name && !props.document.tags.includes(name)) saveTags([...props.document.tags, name]) }

const facts = computed(() => [
  ['Número', props.document.document_number], ['Tipo', props.document.document_type], ['Categoria', props.document.category], ['Responsável', props.document.owner],
  ['Classificação', confidentiality[props.document.confidentiality_level]],
  ['Próxima revisão', props.document.review_due_at ? formatDate(props.document.review_due_at) : props.can.write && !props.document.requires_periodic_review ? 'Não tem' : null],
  ...(props.document.last_reviewed_at ? [['Revisto pela última vez', `${formatDate(props.document.last_reviewed_at)}${props.document.last_reviewer ? `, ${props.document.last_reviewer}` : ''}`]] : []),
  ...(props.document.retained_until ? [['Conservar até', formatDate(props.document.retained_until)]] : []),
])
const mentions = computed(() => props.nonConformities.filter(record => !props.qualityDocuments?.entries.some(entry => entry.source.type === 'non_conformity' && entry.source.id === record.id)))
const state = computed(() => (props.document.state === 'effective' && reviewDue(props.document.review_due_at, -1) ? { label: 'Revisão em atraso', tone: 'bad' } : states[props.document.state]))
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <PageHeader :title="titleOf(document.name)" :trail="[{ title: 'Documentos', url: route('file-manager') }, ...trail.map(folder => ({ title: folder.name, url: route('file-manager', { folder: folder.id }) })), { title: document.document_number || titleOf(document.name) }]" :lede="[numberOf(document), document.document_type, document.category].filter(Boolean).join(' · ')">
      <template #badges><StatusChip :tone="state.tone">{{ state.label }}</StatusChip></template>
      <template v-if="can.write && !readOnly" #actions>
        <Menu as="div" class="relative"><MenuButton class="ds-button ds-button-secondary">Mais <ChevronDown aria-hidden="true" class="size-4" /></MenuButton>
          <MenuItems class="ds-floating-panel absolute right-0 z-30 mt-1 w-56 focus:outline-none">
            <MenuItem v-if="canRevise" v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="editing = true"><Pencil aria-hidden="true" /> Dados do documento</button></MenuItem>
            <MenuItem v-if="can.approve && document.state === 'in_review'" v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="act('submit')">Reiniciar revisão</button></MenuItem>
            <MenuItem v-if="can.approve && document.in_force && (document.requires_periodic_review || changes.length) && !step?.actions.includes('reviewed')" v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="shown.in_force ? act('reviewed') : picked = document.in_force.id">{{ shown.in_force ? 'Rever sem alterações' : 'Ver ' + document.in_force.revision_code + ' em vigor' }}</button></MenuItem>
            <MenuItem v-if="canRevise && document.state === 'draft'" v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="acting = 'rename'"><TextCursorInput aria-hidden="true" /> Mudar o nome</button></MenuItem>
            <MenuItem v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="acting = 'move'"><FolderInput aria-hidden="true" /> Mover</button></MenuItem>
            <MenuItem v-if="can.approve && document.state === 'effective'" v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="acting = 'obsolete'"><Ban aria-hidden="true" /> Tornar obsoleto</button></MenuItem>
            <MenuItem v-if="!['approved', 'in_review', 'archived'].includes(document.state) && (can.approve || !document.requires_review || !document.in_force)" v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="ask('archive')"><Archive aria-hidden="true" /> Arquivar</button></MenuItem>
            <MenuItem v-if="can.approve && document.archived && !document.deletion_hold" v-slot="{ active }"><button type="button" class="pl-menu-item pl-menu-item-danger" :data-active="active" @click="ask('destroy')"><Trash2 aria-hidden="true" /> Eliminar</button></MenuItem>
          </MenuItems>
        </Menu>
        <button v-if="canCompose && shown.working" type="button" class="ds-button ds-button-secondary" @click="drafting = true"><FileText aria-hidden="true" class="size-4" /> {{ document.state === 'draft' ? 'Editar texto' : 'Redigir revisão' }}</button>
        <button v-if="canRevise && !step?.actions.includes('revise')" type="button" class="ds-button ds-button-secondary" @click="acting = 'revise'"><Upload aria-hidden="true" class="size-4" /> Nova revisão</button>
      </template>
    </PageHeader>

    <NextStepBar v-if="step" label="A seguir">{{ step.text }}
      <template v-if="step.actions.length" #actions><button v-for="(action, index) in step.actions" :key="action" type="button" class="ds-button" :class="index === step.actions.length - 1 ? 'ds-button-primary' : 'ds-button-secondary'" :disabled="request.processing" @click="act(action)"><Check v-if="['acknowledge', 'agree'].includes(action)" aria-hidden="true" class="size-4" /> {{ action === 'show' ? 'Abrir ' + step.revision : buttons[action] }}</button></template>
    </NextStepBar>
    <p v-if="readOnly" class="pl-banner text-sm">Consulta em modo de representação. As decisões e confirmações estão desactivadas.</p>
    <p v-if="request.hasErrors && !confirming" role="alert" class="pl-banner pl-banner-bad text-sm">{{ Object.values(request.errors).join(' ') }}</p>
    <p v-if="document.deletion_hold" class="text-sm text-[var(--pl-muted)]">{{ document.deletion_hold }}</p>
    <p v-if="document.superseded_by" class="text-sm">Substituído por <Link :href="route('file-manager.show', document.superseded_by.id)" class="ds-link">{{ [numberOf(document.superseded_by), titleOf(document.superseded_by.name)].filter(Boolean).join(' · ') }}</Link>.</p>
    <Journey v-if="can.read" :steps="journey(document, versions, tasks)" label="Percurso da revisão" />

    <nav v-if="can.read" aria-label="Secções do documento" class="flex flex-wrap items-center gap-x-5 gap-y-2 text-sm">
      <a href="#revisions-title" class="ds-link">Revisões ({{ versions.length }})</a>
      <a v-if="tasks.length" href="#opinions-title" class="ds-link">Pareceres ({{ tasks.length }})</a>
      <a v-if="hasDistribution" href="#delivery-title" class="ds-link">Distribuição<template v-if="reading?.expected"> · {{ reading.confirmed }}/{{ reading.expected }}</template></a>
      <a v-if="competence?.new_url || competence?.entries.length" href="#document-training" class="ds-link">Formação ({{ competence.entries.length }})</a>
      <a v-if="qualityDocuments?.can_link || qualityDocuments?.entries.length" href="#document-quality" class="ds-link">Qualidade ({{ qualityDocuments.entries.length }})</a>
      <a v-if="history.length" href="#history-title" class="ds-link">Histórico</a>
    </nav>
    <div v-if="changes.length" class="pl-banner flex flex-wrap items-center gap-3 text-sm">
      <p class="min-w-0 flex-1 basis-64"><strong>{{ changes.length === 1 ? 'Pedido de revisão' : changes.length + ' pedidos de revisão' }}</strong> · {{ changes[0].source.reference }}<template v-if="changes[0].due_on"> · Até {{ formatDate(changes[0].due_on) }}</template>
        <span class="mt-1 line-clamp-2 wrap-anywhere">{{ changes[0].reason }}</span>
      </p>
      <a href="#document-quality" class="ds-link">{{ changes.some(row => row.can_respond && row.evidence) ? 'Ver e responder' : 'Ver pedido' }}</a>
    </div>

    <div class="pl-dossier-grid">
      <div class="grid min-w-0 content-start gap-8">
        <RevisionViewer :document="document" :versions="versions" :version="shown" :can-read="can.read" :can-report="can.approve && !readOnly" @show="picked = $event" />
        <RevisionList v-if="can.read" :file-id="document.id" :versions="versions" :shown="shown.id" :state="document.state" :can-restore="canRevise" @show="picked = $event" @restore="ask('restoreVersion', $event)" />
        <section v-if="tasks.length" class="pl-panel" aria-labelledby="opinions-title">
          <header class="pl-panel-head"><h2 id="opinions-title" class="pl-k">Pareceres</h2><p v-if="document.designated_approver" class="pl-muted text-xs">Aprovação · {{ document.designated_approver }}</p></header>
          <p v-if="document.state === 'in_review' && document.change_reason" class="border-b border-[var(--pl-line)] px-5 py-3 text-sm whitespace-pre-line wrap-anywhere">{{ document.change_reason }}</p>
          <ol class="op">
            <li v-for="task in tasks" class="wrap-anywhere" :key="task.id">
              <div class="flex flex-wrap items-center gap-x-3 gap-y-1"><small v-if="task.revision">{{ task.revision }} · Ronda {{ task.round || 1 }}</small><strong>{{ task.assignee || 'Pessoa removida' }}</strong><StatusChip :tone="taskStates[task.status][1]">{{ taskStates[task.status][0] }}</StatusChip><small>{{ task.completed_at ? formatDate(task.completed_at) : task.due_date ? `até ${formatDate(task.due_date)}` : `pedido a ${formatDate(task.created_at)}` }}</small></div>
              <blockquote v-for="item in task.comments" :key="item.id"><p>{{ item.comment }}</p><footer>{{ item.by || 'Pessoa removida' }}, {{ formatDate(item.at, true) }}</footer></blockquote>
            </li>
          </ol>
          <form v-if="discussed && !readOnly" class="grid gap-3 border-t border-[var(--pl-line)] p-5" @submit.prevent="say">
            <BaseSelect v-if="pending.length > 1 && !mine" :model-value="discussed.id" label="Comentar o pedido de" @update:model-value="selectedTask = $event"><option v-for="task in pending" :key="task.id" :value="task.id">{{ task.assignee }}</option></BaseSelect>
            <BaseTextarea v-model="comment" label="Comentar" :rows="2" maxlength="1000" :error="commentError" /><button type="submit" class="ds-button ds-button-secondary justify-self-start" :disabled="sending || !comment.trim()">{{ sending ? 'A guardar…' : 'Comentar' }}</button></form>
        </section>
        <DistributionList v-if="hasDistribution" :revision="document.in_force?.revision_code" :deliveries="distributions" :reading="reading"
          :manage="can.approve && !readOnly && Boolean(document.in_force)" :available="available.length > 0" :selected="shown.in_force" :show-receipt="!readOnly && !step?.actions.includes('acknowledge')" :can-confirm="!request.processing" @action="act" @preview="picked = document.in_force.id" />
        <LinkedDocuments id="document-quality" :panel="qualityDocuments" />
        <LinkedTraining id="document-training" :panel="competence" document />
      </div>

      <aside class="grid min-w-0 content-start gap-6">
        <dl class="pl-facts"><div v-for="[label, value] in facts" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd>{{ value || 'Não registado' }}</dd></div></dl>
        <section v-if="can.read && document.level !== 'review'" class="pl-panel" aria-labelledby="access-title">
          <header class="pl-panel-head"><h2 id="access-title" class="pl-k">Quem tem acesso</h2><button v-if="can.approve && !readOnly" type="button" class="ds-table-action" @click="acting = 'share'"><Plus aria-hidden="true" /> Dar acesso</button></header>
          <ul class="ac">
            <li v-if="document.lab_access"><span>Todo o laboratório<small>{{ document.in_force ? `Só a ${document.in_force.revision_code}, em vigor` : 'Quando houver revisão em vigor' }}</small></span><small>{{ levels.consult }}</small></li>
            <li v-for="person in access" :key="person.id"><span>{{ person.name }}</span><small>{{ person.owner ? 'Criou' : levels[person.level] }}</small><button v-if="can.approve && !readOnly && !person.owner" type="button" class="ds-icon-button" :aria-label="`Retirar o acesso a ${person.name}`" @click="ask('revoke', person)"><X aria-hidden="true" class="size-4" /></button></li>
          </ul>
        </section>
        <section v-if="can.read && (can.write || document.tags.length)" aria-labelledby="tags-title">
          <h2 id="tags-title" class="pl-k pl-muted mb-2">Etiquetas</h2>
          <div class="flex flex-wrap items-center gap-2"><span v-for="name in document.tags" :key="name" class="ds-chip">{{ name }}<button v-if="can.write && !readOnly" type="button" :aria-label="`Tirar a etiqueta ${name}`" @click="saveTags(document.tags.filter(other => other !== name))"><X aria-hidden="true" class="size-3.5" /></button></span>
            <form v-if="can.write && !readOnly" class="flex gap-2" @submit.prevent="addTag"><BaseInput v-model="tag" aria-label="Nova etiqueta" placeholder="Nova etiqueta" class="w-36" maxlength="100" /><button type="submit" class="ds-icon-button" aria-label="Acrescentar etiqueta" :disabled="!tag.trim()"><Plus aria-hidden="true" class="size-4" /></button></form></div>
        </section>
        <section v-if="mentions.length" class="pl-panel" aria-labelledby="nc-title"><header class="pl-panel-head"><h2 id="nc-title" class="pl-k">Menções em não conformidades</h2></header><ul class="ac"><li v-for="record in mentions" :key="record.id"><span><Link :href="route('vap_non_conformities.show', record.id)" class="ds-link">{{ record.title }}</Link><small class="pl-num">{{ record.nc_number }}</small></span><small>{{ stages[stageOf(record)]?.label }}</small></li></ul></section>
        <section v-if="history.length" class="pl-panel" aria-labelledby="history-title"><header class="pl-panel-head"><h2 id="history-title" class="pl-k">Histórico</h2></header><ol class="pl-history"><li v-for="entry in history" :key="entry.id"><h3>{{ entry.description }}</h3><p v-if="entry.reason" class="text-sm">{{ entry.reason }}</p><p class="text-xs text-[var(--pl-muted)]">{{ entry.by || 'Sistema' }} · <time class="pl-num" :datetime="entry.at">{{ formatDate(entry.at, true) }}</time></p></li></ol></section>
      </aside>
    </div>

    <DocumentDraft v-if="drafting" :document="document" :version="working" @closed="drafting = false" />
    <DocumentForm v-if="editing" :document="document" :people="people" :types="types" :categories="categories" :can-open="can.approve" @closed="editing = false" />
    <DocumentAction v-if="acting" :task="mine" :copy="selectedCopy" :reminders="reminders" :recipients="available" :previous="previous" :today="today" :key="acting" :kind="acting" :document="document" :people="people" :folders="folders" :others="others" :in-use="access" @closed="acting = null" />
    <ConfirmDialog v-if="confirming" :title="questions[confirming.kind][0]" :description="questions[confirming.kind][1]" :confirm="request.processing ? 'Um momento…' : questions[confirming.kind][2]" :disabled="request.processing" keep-open-on-confirm @confirmed="confirmed" @canceled="confirming = null"><p v-if="request.hasErrors" class="ds-field-error" role="alert">{{ Object.values(request.errors).join(' ') }}</p></ConfirmDialog>
  </div>
</template>

<style scoped>
:deep(#revisions-title), #opinions-title, :deep(#delivery-title), :deep(#document-quality), #history-title { scroll-margin-top: 6rem; }
.op > li { display: grid; gap: 10px; padding: 14px 20px; font-size: var(--type-body); }
.op > li + li { border-top: 1px solid var(--pl-line); }
.op strong { font-weight: 600; }
.op small, .op footer { color: var(--pl-muted); font-size: var(--type-caption); }
.op blockquote { border-left: 2px solid var(--pl-line-strong); padding-left: 12px; white-space: pre-line; }
.ac > li { display: flex; min-height: 40px; align-items: center; gap: 12px; font-size: var(--type-body); }

.ac > li { padding: 6px 12px 6px 20px; }
.ac > li + li { border-top: 1px solid var(--pl-line); }
.ac > li > :first-child { min-width: 0; flex: 1; }
.ac small { color: var(--pl-muted); font-size: var(--type-caption); }
.ac > li > :first-child > small { display: block; }
</style>
