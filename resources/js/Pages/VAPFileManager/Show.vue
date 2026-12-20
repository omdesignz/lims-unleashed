<script setup>
import { computed, ref } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import axios from 'axios'
import { Menu, MenuButton, MenuItem, MenuItems } from '@headlessui/vue'
import { Archive, Ban, Check, ChevronDown, FolderInput, Pencil, Plus, TextCursorInput, Trash2, Upload, X } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import Journey from '@/Components/plano/Journey.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import DocumentAction from './partials/DocumentAction.vue'
import DocumentForm from './partials/DocumentForm.vue'
import RevisionList from './partials/RevisionList.vue'
import RevisionViewer from './partials/RevisionViewer.vue'
import { confidentiality, journey, levels, nextStep, numberOf, reviewDue, states, taskStates, titleOf } from '@/Support/documents.mjs'
import { stageOf, stages } from '@/Support/nonConformity.mjs'
import { formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  document: { type: Object, required: true },
  trail: { type: Array, default: () => [] },
  versions: { type: Array, required: true },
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

const picked = ref(null)
// Whoever decides about a revision opens on that one; everybody else on the one in force.
const shown = computed(() => props.versions.find(version => version.id === picked.value)
  ?? props.versions.find(version => (step.value?.actions.some(action => ['approve', 'agree'].includes(action)) ? version.working : version.in_force)) ?? props.versions[0])
const step = computed(() => nextStep(props))
const acting = ref(null)
const editing = ref(false)
const buttons = {
  submit: 'Enviar para revisão', approve: 'Aprovar', sendBack: 'Devolver', reviewed: 'Rever sem alterações', revise: 'Nova revisão', agree: 'Sem objecções', acknowledge: 'Li e compreendi', restore: 'Repor na biblioteca',
}
const request = useForm({})
const mine = computed(() => props.tasks.find(task => task.mine && ['pending', 'in_progress'].includes(task.status)))
async function act(action) {
  if (action === 'acknowledge') request.transform(() => ({ version_id: props.reading.version_id })).post(route('files.acknowledge', props.document.id), { preserveScroll: true })
  else if (action === 'restore') request.post(route('files.restore', props.document.id), { preserveScroll: true })
  else if (action === 'agree') { await axios.put(route('workflow.tasks.update-status', mine.value.id), { status: 'completed' }); router.reload() } else acting.value = action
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
  if (kind === 'archive') request.post(route('files.archive', id), done)
  if (kind === 'destroy') request.delete(route('files.destroy', id), done)
  if (kind === 'restoreVersion') request.transform(() => ({ change_reason: `Reposição da ${record.revision_code}` })).post(route('files.versions.restore', { file: id, version: record.id }), done)
  if (kind === 'revoke') request.delete(route('files.access.revoke', { file: id, user: record.id }), done)
}

const comment = ref('')
const sending = ref(false)
const commentError = ref('')
const discussed = computed(() => mine.value ?? (props.can.write ? props.tasks.find(task => ['pending', 'in_progress'].includes(task.status)) : null))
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
const share = computed(() => (props.reading?.expected ? (props.reading.confirmed / props.reading.expected) * 100 : 0))
const state = computed(() => (props.document.state === 'effective' && reviewDue(props.document.review_due_at, -1) ? { label: 'Revisão em atraso', tone: 'bad' } : states[props.document.state]))
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <PageHeader :title="titleOf(document.name)" :trail="[{ title: 'Documentos', url: route('file-manager') }, ...trail.map(folder => ({ title: folder.name, url: route('file-manager', { folder: folder.id }) })), { title: document.document_number || titleOf(document.name) }]" :lede="[numberOf(document), document.document_type, document.category].filter(Boolean).join(' · ')">
      <template #badges><StatusChip :tone="state.tone">{{ state.label }}</StatusChip></template>
      <template v-if="can.write" #actions>
        <Menu as="div" class="relative"><MenuButton class="ds-button ds-button-secondary">Mais <ChevronDown aria-hidden="true" class="size-4" /></MenuButton>
          <MenuItems class="ds-floating-panel absolute right-0 z-30 mt-1 w-56 focus:outline-none">
            <MenuItem v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="acting = 'rename'"><TextCursorInput aria-hidden="true" /> Mudar o nome</button></MenuItem>
            <MenuItem v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="acting = 'move'"><FolderInput aria-hidden="true" /> Mover</button></MenuItem>
            <MenuItem v-if="can.approve && document.state === 'effective'" v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="acting = 'obsolete'"><Ban aria-hidden="true" /> Tornar obsoleto</button></MenuItem>
            <MenuItem v-if="!document.archived" v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="ask('archive')"><Archive aria-hidden="true" /> Arquivar</button></MenuItem>
            <MenuItem v-if="can.approve && document.archived" v-slot="{ active }"><button type="button" class="pl-menu-item pl-menu-item-danger" :data-active="active" @click="ask('destroy')"><Trash2 aria-hidden="true" /> Eliminar</button></MenuItem>
          </MenuItems>
        </Menu>
        <button v-if="!document.archived && !step?.actions.includes('revise')" type="button" class="ds-button ds-button-secondary" @click="acting = 'revise'"><Upload aria-hidden="true" class="size-4" /> Nova revisão</button>
        <button type="button" class="ds-button ds-button-secondary" @click="editing = true"><Pencil aria-hidden="true" class="size-4" /> Editar</button>
      </template>
    </PageHeader>

    <NextStepBar v-if="step" label="A seguir">{{ step.text }}
      <template v-if="step.actions.length" #actions><button v-for="(action, index) in step.actions" :key="action" type="button" class="ds-button" :class="index === step.actions.length - 1 ? 'ds-button-primary' : 'ds-button-secondary'" :disabled="request.processing" @click="act(action)"><Check v-if="['acknowledge', 'agree'].includes(action)" aria-hidden="true" class="size-4" /> {{ buttons[action] }}</button></template>
    </NextStepBar>
    <p v-if="request.hasErrors && !confirming" role="alert" class="pl-banner pl-banner-bad text-sm">{{ Object.values(request.errors).join(' ') }}</p>
    <p v-if="document.superseded_by" class="text-sm">Substituído por <Link :href="route('file-manager.show', document.superseded_by.id)" class="ds-link">{{ [numberOf(document.superseded_by), titleOf(document.superseded_by.name)].filter(Boolean).join(' · ') }}</Link>.</p>
    <Journey v-if="can.read" :steps="journey(document, versions, tasks)" label="Percurso da revisão" />

    <div class="pl-dossier-grid">
      <div class="grid min-w-0 content-start gap-8">
        <RevisionViewer :document="document" :versions="versions" :version="shown" :can-read="can.read" @show="picked = $event" />
        <RevisionList v-if="can.read" :file-id="document.id" :versions="versions" :shown="shown.id" :state="document.state" :can-restore="can.write && !document.archived" @show="picked = $event" @restore="ask('restoreVersion', $event)" />
        <section v-if="tasks.length" class="pl-panel" aria-labelledby="opinions-title">
          <header class="pl-panel-head"><h2 id="opinions-title" class="pl-k">Pareceres</h2></header>
          <ol class="op">
            <li v-for="task in tasks" :key="task.id">
              <div class="flex flex-wrap items-center gap-x-3 gap-y-1"><strong>{{ task.assignee || 'Pessoa removida' }}</strong><StatusChip :tone="taskStates[task.status][1]">{{ taskStates[task.status][0] }}</StatusChip><small>{{ task.completed_at ? formatDate(task.completed_at) : task.due_date ? `até ${formatDate(task.due_date)}` : `pedido a ${formatDate(task.created_at)}` }}</small></div>
              <blockquote v-for="item in task.comments" :key="item.id"><p>{{ item.comment }}</p><footer>{{ item.by || 'Pessoa removida' }}, {{ formatDate(item.at, true) }}</footer></blockquote>
            </li>
          </ol>
          <form v-if="discussed" class="grid gap-3 border-t border-[var(--pl-line)] p-5" @submit.prevent="say"><BaseTextarea v-model="comment" label="Comentar" :rows="2" maxlength="1000" :error="commentError" /><button type="submit" class="ds-button ds-button-secondary justify-self-start" :disabled="sending || !comment.trim()">{{ sending ? 'A guardar…' : 'Comentar' }}</button></form>
        </section>
      </div>

      <aside class="grid min-w-0 content-start gap-6">
        <dl class="pl-facts"><div v-for="[label, value] in facts" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd>{{ value || 'Não registado' }}</dd></div></dl>
        <section v-if="reading" class="pl-panel" aria-labelledby="reading-title">
          <header class="pl-panel-head"><h2 id="reading-title" class="pl-k">Leitura da {{ document.in_force.revision_code }}</h2></header>
          <div class="grid gap-3 p-5 text-sm">
            <p v-if="reading.mine" class="flex items-center gap-2"><Check aria-hidden="true" class="size-4 text-[var(--pl-ok)]" /> Confirmou a {{ formatDate(reading.mine) }}</p>
            <template v-if="reading.expected"><p><strong>{{ reading.confirmed }} de {{ reading.expected }}</strong> já confirmaram</p><span class="rd-bar" aria-hidden="true"><i :style="{ width: `${share}%` }" /></span></template>
            <p v-else class="text-[var(--pl-muted)]">Ninguém mais tem acesso a esta revisão.</p>
            <details v-if="reading.people?.length"><summary class="ds-link">Ver quem</summary><ul class="rd"><li v-for="person in reading.people" :key="person.name"><span>{{ person.name }}</span><small>{{ person.at ? formatDate(person.at) : 'Por ler' }}</small></li></ul></details>
          </div>
        </section>
        <section v-if="can.read" class="pl-panel" aria-labelledby="access-title">
          <header class="pl-panel-head"><h2 id="access-title" class="pl-k">Quem tem acesso</h2><button v-if="can.approve" type="button" class="ds-table-action" @click="acting = 'share'"><Plus aria-hidden="true" /> Dar acesso</button></header>
          <ul class="ac">
            <li v-if="document.lab_access"><span>Todo o laboratório<small>{{ document.in_force ? `Só a ${document.in_force.revision_code}, em vigor` : 'Quando houver revisão em vigor' }}</small></span><small>{{ levels.consult }}</small></li>
            <li v-for="person in access" :key="person.id"><span>{{ person.name }}</span><small>{{ person.owner ? 'Criou' : levels[person.level] }}</small><button v-if="can.approve && !person.owner" type="button" class="ds-icon-button" :aria-label="`Retirar o acesso a ${person.name}`" @click="ask('revoke', person)"><X aria-hidden="true" class="size-4" /></button></li>
          </ul>
        </section>
        <section v-if="can.read && (can.write || document.tags.length)" aria-labelledby="tags-title">
          <h2 id="tags-title" class="pl-k pl-muted mb-2">Etiquetas</h2>
          <div class="flex flex-wrap items-center gap-2"><span v-for="name in document.tags" :key="name" class="ds-chip">{{ name }}<button v-if="can.write" type="button" :aria-label="`Tirar a etiqueta ${name}`" @click="saveTags(document.tags.filter(other => other !== name))"><X aria-hidden="true" class="size-3.5" /></button></span>
            <form v-if="can.write" class="flex gap-2" @submit.prevent="addTag"><BaseInput v-model="tag" aria-label="Nova etiqueta" placeholder="Nova etiqueta" class="w-36" maxlength="100" /><button type="submit" class="ds-icon-button" aria-label="Acrescentar etiqueta" :disabled="!tag.trim()"><Plus aria-hidden="true" class="size-4" /></button></form></div>
        </section>
        <section v-if="nonConformities.length" class="pl-panel" aria-labelledby="nc-title"><header class="pl-panel-head"><h2 id="nc-title" class="pl-k">Não conformidades</h2></header><ul class="ac"><li v-for="record in nonConformities" :key="record.id"><span><Link :href="route('vap_non_conformities.show', record.id)" class="ds-link">{{ record.title }}</Link><small class="pl-num">{{ record.nc_number }}</small></span><small>{{ stages[stageOf(record)]?.label }}</small></li></ul></section>
        <section v-if="history.length" class="pl-panel" aria-labelledby="history-title"><header class="pl-panel-head"><h2 id="history-title" class="pl-k">Histórico</h2></header><ol class="pl-history"><li v-for="entry in history" :key="entry.id"><h3>{{ entry.description }}</h3><p v-if="entry.reason" class="text-sm">{{ entry.reason }}</p><p class="text-xs text-[var(--pl-muted)]">{{ entry.by || 'Sistema' }} · <time class="pl-num" :datetime="entry.at">{{ formatDate(entry.at, true) }}</time></p></li></ol></section>
      </aside>
    </div>

    <DocumentForm v-if="editing" :document="document" :people="people" :types="types" :categories="categories" :can-open="can.approve" @closed="editing = false" />
    <DocumentAction v-if="acting" :key="acting" :kind="acting" :document="document" :people="people" :folders="folders" :others="others" :in-use="access" @closed="acting = null" />
    <ConfirmDialog v-if="confirming" :title="questions[confirming.kind][0]" :description="questions[confirming.kind][1]" :confirm="request.processing ? 'Um momento…' : questions[confirming.kind][2]" :disabled="request.processing" keep-open-on-confirm @confirmed="confirmed" @canceled="confirming = null"><p v-if="request.hasErrors" class="ds-field-error" role="alert">{{ Object.values(request.errors).join(' ') }}</p></ConfirmDialog>
  </div>
</template>

<style scoped>
.op > li { display: grid; gap: 10px; padding: 14px 20px; font-size: var(--type-body); }
.op > li + li { border-top: 1px solid var(--pl-line); }
.op strong { font-weight: 600; }
.op small, .op footer { color: var(--pl-muted); font-size: var(--type-caption); }
.op blockquote { border-left: 2px solid var(--pl-line-strong); padding-left: 12px; white-space: pre-line; }
.rd-bar { height: 8px; background: var(--pl-layer); }
.rd-bar > i { display: block; height: 100%; background: var(--pl-accent); }
.rd { margin-top: 10px; }
.rd > li, .ac > li { display: flex; min-height: 40px; align-items: center; gap: 12px; font-size: var(--type-body); }
.rd > li { justify-content: space-between; border-top: 1px solid var(--pl-line); }
.ac > li { padding: 6px 12px 6px 20px; }
.ac > li + li { border-top: 1px solid var(--pl-line); }
.ac > li > :first-child { min-width: 0; flex: 1; }
.ac small, .rd small { color: var(--pl-muted); font-size: var(--type-caption); }
.ac > li > :first-child > small { display: block; }
</style>
