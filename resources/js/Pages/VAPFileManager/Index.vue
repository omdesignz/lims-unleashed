<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import axios from 'axios'
import JSZip from 'jszip'
import { saveAs } from 'file-saver'
import { Menu, MenuButton, MenuItem, MenuItems } from '@headlessui/vue'
import { Archive, BookOpenCheck, CalendarClock, CircleCheck, Download, EllipsisVertical, FileDown, FilePen, Folder, FolderInput, FolderPlus, Lock, Pencil, RotateCcw, ScanEye, Search, Send, Stamp, Share2, Trash2, Upload, Users } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StateCells from '@/Components/plano/StateCells.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import FormPanel from '@/Components/plano/FormPanel.vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import Pagination from '@/Components/pagination.vue'
import DocumentAction from './partials/DocumentAction.vue'
import FolderTree from './partials/FolderTree.vue'
import DocumentDraft from '@/Components/DocumentDraft.vue'
import UploadPanel from './partials/UploadPanel.vue'
import { extensionOf, numberOf, pathOf, reviewDue, revisionGuard, states, titleOf } from '@/Support/documents.mjs'
import { counted, formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  labId: { type: Number, required: true },
  readOnly: Boolean,
  filters: { type: Object, required: true },
  folder: { type: Object, default: null },
  folders: { type: Array, required: true },
  documents: { type: Object, required: true },
  counts: { type: Object, required: true },
  types: { type: Array, default: () => [] },
  categories: { type: Array, default: () => [] },
})

const go = changes => {
  const query = { view: props.filters.view, folder: props.folder?.id, q: search.value.trim(), state: props.filters.state, type: props.filters.type, ...changes }
  if (query.view === 'folders') delete query.view
  else delete query.folder
  router.get(route('file-manager'), Object.fromEntries(Object.entries(query).filter(([, value]) => value)), { preserveState: true, preserveScroll: true, replace: true })
}
const search = ref(props.filters.q ?? '')
let typing
watch(search, () => { clearTimeout(typing); typing = setTimeout(() => go({}), 300) })
const open = folder => { clearTimeout(typing); go({ view: 'folders', folder, q: null, state: null, type: null }) }
watch(() => props.filters.q, value => { if ((value ?? '') !== search.value.trim()) search.value = value ?? '' })

// Beside the list there is always room for the tree; above it, on a phone, it starts closed.
const screen = window.matchMedia('(min-width: 1024px)')
const wide = ref(screen.matches)
const fit = () => { wide.value = screen.matches }
screen.addEventListener('change', fit)
onBeforeUnmount(() => screen.removeEventListener('change', fit))

const views = [['folders', 'Pastas'], ['register', 'Lista mestra'], ['archived', 'Fora de uso']]
const cells = computed(() => [
  { key: 'unread', label: 'Por ler', value: props.counts.unread, icon: BookOpenCheck },
  { key: 'mine', label: 'Para eu rever', value: props.counts.mine, icon: ScanEye },
  { key: 'approval', label: 'Para eu aprovar', value: props.counts.approval, icon: Stamp },
  { key: 'draft', label: 'Rascunhos', value: props.counts.draft, icon: FilePen },
  { key: 'in_review', label: 'Em revisão', value: props.counts.in_review, icon: Share2 },
  { key: 'distribution', label: 'Leituras pendentes', value: props.counts.distribution, icon: Send },
  { key: 'review_due', label: 'A rever em 30 dias', value: props.counts.review_due, icon: CalendarClock, tone: props.counts.review_due ? 'bad' : undefined },
  { key: 'effective', label: 'Em vigor', value: props.counts.effective, icon: CircleCheck },
])
const pick = key => go({ state: props.filters.state === key ? null : key, view: props.filters.view === 'archived' ? 'folders' : props.filters.view })
const everywhere = computed(() => props.filters.view !== 'folders' || Boolean(props.filters.q || props.filters.state || props.filters.type))
const filtered = computed(() => Boolean(props.filters.q || props.filters.state || props.filters.type))
const subfolders = computed(() => (everywhere.value ? [] : props.folders.filter(folder => folder.parent_id === (props.folder?.id ?? null))))
const trail = computed(() => {
  const path = []
  for (let folder = props.folder; folder; folder = props.folders.find(item => item.id === folder.parent_id)) path.unshift({ title: folder.name, url: route('file-manager', { folder: folder.id }) })
  return [{ title: 'Documentos', url: route('file-manager') }, ...path]
})
const canWriteHere = computed(() => !props.readOnly && (!props.folder || ['write', 'admin'].includes(props.folder.level)))
const writable = record => !props.readOnly && ['write', 'admin'].includes(record.level)

const drafting = ref(false)
const uploading = ref(null)
const creating = ref(false)
const newFolder = useForm({ name: '' })
const createFolder = () => newFolder.transform(data => ({ ...data, parent_id: props.folder?.id ?? null })).post(route('files.upload-folder'), { preserveScroll: true, onSuccess: () => { creating.value = false; newFolder.reset() } })

const acting = ref(null)
const act = (kind, record, type = 'file') => { acting.value = { kind, record: { ...record, type } } }
const confirming = ref(null)
const request = useForm({})
function confirm() {
  if (request.processing) return
  const { kind, record } = confirming.value
  request.transform(() => record.version_id ? revisionGuard(record) : {})
  const done = { preserveScroll: true, onSuccess: () => { confirming.value = null } }
  if (kind === 'destroy') request.delete(route('files.destroy', record.id), done)
  else request.post(route('files.archive', record.id), done)
}
const ask = (kind, record, type = 'file') => { request.clearErrors(); confirming.value = { kind, record: { ...record, type } } }
const restore = record => request.transform(() => record.version_id ? revisionGuard(record) : {}).post(route('files.restore', record.id), { preserveScroll: true })
const question = computed(() => {
  const { kind, record } = confirming.value ?? {}
  if (!record) return {}
  if (kind === 'destroy') return { title: 'Eliminar em definitivo?', text: `«${titleOf(record.name)}» e todas as suas revisões são apagadas. Não é possível recuperá-las.`, confirm: 'Eliminar' }
  return record.type === 'folder'
    ? { title: 'Arquivar pasta?', text: `«${record.name}» e tudo o que tem dentro deixam de poder ser usados. Pode repô-los a partir do arquivo.`, confirm: 'Arquivar' }
    : { title: 'Arquivar documento?', text: `«${titleOf(record.name)}» deixa de poder ser usado. Pode repô-lo a partir do arquivo.`, confirm: 'Arquivar' }
})

const chosen = ref([])
watch(() => props.documents.data, rows => { chosen.value = chosen.value.filter(id => rows.some(row => row.id === id)) })
const rows = computed(() => props.documents.data)
const selected = computed(() => rows.value.filter(row => chosen.value.includes(row.id)))
const all = computed(() => rows.value.length > 0 && chosen.value.length === rows.value.length)
const toggleAll = () => { chosen.value = all.value ? [] : rows.value.map(row => row.id) }
const working = ref('')
const problems = ref([])
/** One request per document: what fails is named, what works is kept. */
async function forEachChosen(label, records, run) {
  if (working.value) return
  working.value = label
  problems.value = []
  for (const record of records) {
    try { await run(record) } catch (error) { problems.value.push(`${titleOf(record.name)}: ${Object.values(error.response?.data?.errors ?? {}).flat()[0] ?? error.response?.data?.message ?? 'não foi possível concluir.'}`) }
  }
  working.value = ''
}
const movingMany = ref(false)
async function moveAll(records, parent_id) {
  const moving = records.filter(record => record.parent_id !== parent_id)
  if (!moving.length) return
  await forEachChosen('A mover…', moving, record => axios.put(route('files.move', record.id), { parent_id }))
  movingMany.value = false
  if (!problems.value.length) chosen.value = []
  router.reload()
}
async function archiveAll() {
  await forEachChosen('A arquivar…', selected.value.filter(writable), record => axios.post(route('files.archive', record.id), record.version_id ? revisionGuard(record) : {}))
  if (!problems.value.length) chosen.value = []
  archivingMany.value = false
  router.reload()
}
const archivingMany = ref(false)
async function downloadAll() {
  const zip = new JSZip()
  const names = new Set()
  await forEachChosen('A preparar…', selected.value, async record => {
    const { data } = await axios.get(route('files.download', { file: record.id, version: record.in_force?.id ?? record.version_id }), { responseType: 'blob' })
    let name = record.in_force?.name ?? record.name
    for (let copy = 2; names.has(name); copy++) name = `${titleOf(record.name)} (${copy}).${extensionOf(record.name).toLowerCase()}`
    names.add(name)
    zip.file(name, data)
  })
  if (names.size) saveAs(await zip.generateAsync({ type: 'blob' }), `documentos-${new Date().toISOString().slice(0, 10)}.zip`)
}

const carried = ref([])
function carry(event, row) {
  carried.value = chosen.value.includes(row.id) ? selected.value : [row]
  event.dataTransfer.effectAllowed = 'move'
  event.dataTransfer.setData('text/plain', carried.value.map(record => record.name).join('\n'))
}
function dropOn({ event, folder }) {
  if (props.readOnly) return
  receiving.value = false
  if (event.dataTransfer.files.length) uploading.value = { folder, files: [...event.dataTransfer.files].map(file => ({ file })) }
  else if (carried.value.length) moveAll(carried.value, folder)
  carried.value = []
}
const receiving = ref(false)
const bringsFiles = event => [...event.dataTransfer.types].includes('Files')
const stateOf = row => (reviewDue(row.review_due_at, -1) === 'late' && row.state === 'effective' ? { label: 'Revisão em atraso', tone: 'bad' } : states[row.state])
</script>

<template>
  <div class="pl-page space-y-6" data-template="queue">
    <PageHeader title="Gestor documental" :trail="trail" lede="Revisões em vigor, pareceres e leituras da equipa." data-testid="document-manager-overview">
      <template #actions>
        <a :href="route('file-manager.pdf')" class="ds-button ds-button-secondary"><FileDown aria-hidden="true" class="size-4" /> Lista mestra</a>
        <template v-if="canWriteHere && filters.view !== 'archived'">
          <button type="button" class="ds-button ds-button-secondary" @click="creating = true"><FolderPlus aria-hidden="true" class="size-4" /> Nova pasta</button>
          <button type="button" class="ds-button ds-button-secondary" data-testid="upload-files-button" @click="uploading = { folder: folder?.id ?? null, files: [] }"><Upload aria-hidden="true" class="size-4" /> Carregar</button>
          <button type="button" class="ds-button ds-button-primary" @click="drafting = true"><FilePen aria-hidden="true" class="size-4" /> Redigir</button>
        </template>
      </template>
    </PageHeader>

    <StateCells :items="cells" :model-value="filters.state ?? null" label="Estado documental" @update:model-value="pick" />

    <div class="pl-tabs" role="group" aria-label="Como ver os documentos">
      <button v-for="[key, label] in views" :key="key" type="button" class="pl-tab" :aria-pressed="filters.view === key" @click="go({ view: key, state: null })">{{ label }} <span v-if="key === 'archived'" class="pl-num">{{ counts.archived }}</span></button>
    </div>

    <div class="lib" :data-tree="filters.view === 'folders' || undefined">
      <details v-if="filters.view === 'folders'" class="lib-tree" :open="wide"><summary>Pastas</summary><FolderTree :folders="folders" :current="everywhere ? undefined : folder?.id ?? null" @open="open" @drop="dropOn" /></details>

      <div class="lib-main" :data-receiving="receiving || undefined" @dragover="event => { if (bringsFiles(event) && canWriteHere) { event.preventDefault(); receiving = true } }" @dragleave.self="receiving = false" @drop.prevent="dropOn({ event: $event, folder: folder?.id ?? null })">
        <div class="flex flex-wrap items-center gap-3" data-testid="document-library-toolbar">
          <label class="pl-filter min-w-[240px] flex-1 border-b border-[var(--pl-line)]"><Search aria-hidden="true" class="size-4" /><span class="sr-only">Procurar em toda a biblioteca</span><BaseInput v-model="search" data-bare type="search" class="pl-filter-input" placeholder="Número, título, responsável ou etiqueta" data-testid="document-search" /></label>
          <BaseSelect v-if="types.length" :model-value="filters.type ?? ''" aria-label="Tipo de documento" class="w-auto min-w-44" @update:model-value="go({ type: $event })"><option value="">Todos os tipos</option><option v-for="type in types" :key="type" :value="type">{{ type }}</option></BaseSelect>
        </div>

        <div v-if="chosen.length" class="lib-chosen" role="region" aria-label="Documentos escolhidos">
          <strong>{{ working || counted(chosen.length, 'documento escolhido', 'documentos escolhidos') }}</strong>
          <button v-if="selected.every(writable)" type="button" class="ds-button ds-button-ghost" :disabled="Boolean(working)" @click="movingMany = true"><FolderInput aria-hidden="true" class="size-4" /> Mover</button>
          <button type="button" class="ds-button ds-button-ghost" :disabled="Boolean(working)" @click="downloadAll"><Download aria-hidden="true" class="size-4" /> Descarregar</button>
          <button v-if="filters.view !== 'archived' && selected.every(writable)" type="button" class="ds-button ds-button-ghost" :disabled="Boolean(working)" @click="archivingMany = true"><Archive aria-hidden="true" class="size-4" /> Arquivar</button>
          <button type="button" class="ds-button ds-button-ghost ml-auto" :disabled="Boolean(working)" @click="chosen = []">Limpar</button>
        </div>
        <div v-if="problems.length" role="alert" class="pl-banner pl-banner-bad text-sm"><ul><li v-for="problem in problems" :key="problem">{{ problem }}</li></ul></div>

        <ul v-if="subfolders.length" class="lib-folders" aria-label="Subpastas">
          <li v-for="item in subfolders" :key="item.id">
            <button type="button" class="lib-folder" @click="open(item.id)" @dragover="event => writable(item) && event.preventDefault()" @drop.stop.prevent="dropOn({ event: $event, folder: item.id })"><Folder aria-hidden="true" /><span class="min-w-0"><strong>{{ item.name }}</strong><small>{{ counted(item.documents, 'documento', 'documentos') }}</small></span></button>
            <Menu v-if="writable(item)" as="div" class="relative"><MenuButton class="ds-icon-button" :aria-label="`Acções para a pasta ${item.name}`"><EllipsisVertical aria-hidden="true" class="size-4" /></MenuButton>
              <MenuItems class="ds-floating-panel absolute right-0 z-30 mt-1 w-48 focus:outline-none">
                <MenuItem v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="act('rename', item, 'folder')"><Pencil aria-hidden="true" /> Mudar o nome</button></MenuItem>
                <MenuItem v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="act('move', item, 'folder')"><FolderInput aria-hidden="true" /> Mover</button></MenuItem>
                <MenuItem v-if="item.level === 'admin'" v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="router.put(route('files.metadata.update', item.id), { lab_access: !item.lab_access }, { preserveScroll: true })"><component :is="item.lab_access ? Lock : Users" aria-hidden="true" /> {{ item.lab_access ? 'Fechar ao laboratório' : 'Abrir ao laboratório' }}</button></MenuItem>
                <MenuItem v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="ask('archive', item, 'folder')"><Archive aria-hidden="true" /> Arquivar</button></MenuItem>
                <MenuItem v-if="item.level === 'admin' && !item.documents" v-slot="{ active }"><button type="button" class="pl-menu-item pl-menu-item-danger" :data-active="active" @click="ask('destroy', item, 'folder')"><Trash2 aria-hidden="true" /> Eliminar</button></MenuItem>
              </MenuItems>
            </Menu>
          </li>
        </ul>

        <section aria-labelledby="register-title" data-testid="document-register">
          <header class="lib-head">
            <span class="flex items-center gap-3"><CheckboxInput v-if="rows.length" :checked="all" class="ds-checkbox" aria-label="Escolher todos desta página" @change="toggleAll" /><h2 id="register-title" class="text-[length:var(--type-lead)] font-semibold">{{ everywhere ? (filters.state ? cells.find(cell => cell.key === filters.state)?.label ?? states[filters.state]?.label : filters.view === 'archived' ? 'Fora de uso' : filters.q ? 'Encontrados' : 'Todos os documentos') : folder?.name ?? 'Biblioteca' }}</h2></span>
            <span class="text-sm text-[var(--pl-muted)]">{{ counted(documents.total, 'documento', 'documentos') }}</span>
          </header>
          <ul v-if="rows.length" class="lib-rows">
            <li v-for="row in rows" :key="row.id" :data-chosen="chosen.includes(row.id) || undefined" :draggable="writable(row) && filters.view !== 'archived'" @dragstart="carry($event, row)" @dragend="carried = []">
              <CheckboxInput v-model="chosen" :value="row.id" class="ds-checkbox" :aria-label="`Escolher ${titleOf(row.name)}`" />
              <span class="lib-kind" aria-hidden="true">{{ extensionOf(row.name) || 'DOC' }}</span>
              <div class="lib-title">
                <Link :href="route('file-manager.show', row.id)" class="lib-link">{{ titleOf(row.name) }}</Link>
                <p>{{ [numberOf(row), row.document_type, everywhere ? pathOf(folders, row.parent_id) : row.category].filter(Boolean).join(' · ') }}</p>
                <p v-if="row.deletion_hold">{{ row.deletion_hold }}</p>
                <p v-if="row.unread" class="text-[var(--pl-accent-text)]">Por ler: {{ row.in_force?.revision_code }}</p>
              </div>
              <p class="lib-revision"><template v-if="row.in_force"><b class="pl-num">{{ row.in_force.revision_code }}</b><small>desde {{ formatDate(row.in_force.effective_at) }}</small></template><small v-else>Nenhuma em vigor</small></p>
              <div class="lib-state"><StatusChip :tone="stateOf(row).tone">{{ stateOf(row).label }}</StatusChip><small v-if="row.in_force && row.revision !== row.in_force.revision_code">{{ row.revision }} em preparação</small><small v-else-if="row.state === 'approved'">a partir de {{ formatDate(row.effective_at) }}</small><small v-else-if="reviewDue(row.review_due_at)">Rever até {{ formatDate(row.review_due_at) }}</small></div>
              <p class="lib-owner">{{ row.owner }}</p>
              <Menu as="div" class="relative"><MenuButton class="ds-icon-button" :aria-label="`Acções para ${titleOf(row.name)}`"><EllipsisVertical aria-hidden="true" class="size-4" /></MenuButton>
                <MenuItems class="ds-floating-panel absolute right-0 z-30 mt-1 w-52 focus:outline-none">
                  <MenuItem v-slot="{ active }"><a class="pl-menu-item" :data-active="active" :href="route('files.download', { file: row.id, version: row.in_force?.id ?? row.version_id })"><Download aria-hidden="true" /> Descarregar {{ row.in_force?.revision_code ?? row.revision }}</a></MenuItem>
                  <template v-if="writable(row) && !row.archived">
                    <MenuItem v-if="['draft', 'effective'].includes(row.state)" v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="act('revise', row)"><Upload aria-hidden="true" /> Nova revisão</button></MenuItem>
                    <MenuItem v-if="row.state === 'draft'" v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="act('rename', row)"><Pencil aria-hidden="true" /> Mudar o nome</button></MenuItem>
                    <MenuItem v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="act('move', row)"><FolderInput aria-hidden="true" /> Mover</button></MenuItem>
                    <MenuItem v-if="!['approved', 'in_review'].includes(row.state) && (row.level === 'admin' || !row.requires_review || !row.in_force)" v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="ask('archive', row)"><Archive aria-hidden="true" /> Arquivar</button></MenuItem>
                  </template>
                  <MenuItem v-if="row.archived && writable(row) && row.can_restore" v-slot="{ active }"><button type="button" class="pl-menu-item" :data-active="active" @click="restore(row)"><RotateCcw aria-hidden="true" /> Repor</button></MenuItem>
                  <MenuItem v-if="!readOnly && row.archived && row.level === 'admin' && !row.deletion_hold" v-slot="{ active }"><button type="button" class="pl-menu-item pl-menu-item-danger" :data-active="active" @click="ask('destroy', row)"><Trash2 aria-hidden="true" /> Eliminar</button></MenuItem>
                </MenuItems>
              </Menu>
            </li>
          </ul>
          <div v-else class="lib-empty">
            <template v-if="filtered"><p class="font-semibold">Nenhum documento corresponde.</p><button type="button" class="ds-link" @click="open(null)">Ver toda a biblioteca</button></template>
            <template v-else-if="filters.view === 'archived'"><p class="font-semibold">Nenhum documento fora de uso.</p><p>Os obsoletos e os arquivados ficam aqui, com as suas revisões.</p></template>
            <template v-else><p class="font-semibold">{{ folder ? 'Esta pasta ainda não tem documentos.' : 'Ainda não há documentos fora das pastas.' }}</p><p v-if="canWriteHere">Largue ficheiros aqui, ou <button type="button" class="ds-link" @click="uploading = { folder: folder?.id ?? null, files: [] }">escolha-os</button>.</p></template>
          </div>
        </section>
        <Pagination v-if="documents.last_page > 1" v-bind="documents" preserve-state />
      </div>
    </div>

    <DocumentDraft v-if="drafting" :lab-id="labId" :folder="folder?.id" :folders="folders" :types="types" :categories="categories" @closed="drafting = false" />
    <UploadPanel v-if="uploading" :lab-id="labId" :folder="uploading.folder" :files="uploading.files" :folders="folders" :types="types" :categories="categories" @changed="router.reload()" @closed="uploading = null" />
    <FormPanel v-if="creating" :form="newFolder" title="Nova pasta" save="Criar" :general="['parent_id']" @submit="createFolder" @closed="creating = false; newFolder.reset(); newFolder.clearErrors()">
      <BaseInput v-model="newFolder.name" label="Nome" required maxlength="255" :error="newFolder.errors.name" />
      <p class="text-sm text-[var(--pl-muted)]">Fica em {{ folder ? pathOf(folders, folder.id) : 'Biblioteca' }}.<template v-if="folder"> Quem trabalha nesta pasta terá o mesmo acesso à nova.</template></p>
    </FormPanel>
    <DocumentAction v-if="acting" :key="`${acting.kind}-${acting.record.id}`" :kind="acting.kind" :document="acting.record" :folders="folders" @closed="acting = null" />
    <DocumentAction v-if="movingMany" kind="move" :document="{ id: null, parent_id: folder?.id ?? null }" :folders="folders" :handler="parent => moveAll(selected, parent)" @closed="movingMany = false" />
    <ConfirmDialog v-if="confirming" :title="question.title" :description="question.text" :confirm="request.processing ? 'Um momento…' : question.confirm" :disabled="request.processing" keep-open-on-confirm @confirmed="confirm" @canceled="confirming = null"><p v-if="request.hasErrors" class="ds-field-error" role="alert">{{ Object.values(request.errors).join(' ') }}</p></ConfirmDialog>
    <ConfirmDialog v-if="archivingMany" title="Arquivar documentos?" :description="`${counted(selected.length, 'documento deixa', 'documentos deixam')} de poder ser usados. Pode repô-los a partir do arquivo.`" :confirm="working || 'Arquivar'" :disabled="Boolean(working)" keep-open-on-confirm @confirmed="archiveAll" @canceled="archivingMany = false" />
  </div>
</template>

<style scoped>
@media (max-width: 640px) {
  :deep(.pl-page-actions) { display: grid; width: 100%; grid-template-columns: repeat(2, minmax(0, 1fr)); }
  :deep(.pl-page-actions .ds-button) { width: 100%; }
}
.lib { display: grid; gap: 24px 32px; }
.lib-tree > summary { cursor: pointer; padding: 8px 0; font-size: var(--type-body); font-weight: 600; }
.lib-main { display: grid; min-width: 0; align-content: start; gap: 20px; }
.lib-main[data-receiving] { outline: 2px dashed var(--pl-accent); outline-offset: 8px; }
.lib-chosen { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; background: color-mix(in srgb, var(--pl-accent) 10%, transparent); padding: 6px 12px; font-size: var(--type-body); }
.lib-chosen > strong { margin-right: 8px; }
.lib-folders { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); padding: 1px 0 0 1px; }
.lib-folders > li { display: flex; align-items: center; border: 1px solid var(--pl-line); margin: -1px 0 0 -1px; padding-right: 6px; }
.lib-folder { display: flex; min-width: 0; flex: 1; align-items: center; gap: 12px; padding: 14px 8px 14px 16px; text-align: left; }
.lib-folder > svg { width: 18px; flex: none; color: var(--pl-accent-text); }
.lib-folder strong { display: block; overflow: hidden; font-size: var(--type-body); font-weight: 600; text-overflow: ellipsis; white-space: nowrap; }
.lib-folder:hover strong { text-decoration: underline; }
.lib-folder small { color: var(--pl-muted); font-size: var(--type-caption); }
.lib-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 16px; border-bottom: 1px solid var(--pl-line-strong); padding: 0 8px 12px; }
.lib-rows > li { display: grid; grid-template-columns: 20px 44px minmax(0, 1.6fr) 110px minmax(150px, 0.8fr) minmax(0, 0.6fr) 36px; align-items: center; gap: 4px 16px; border-bottom: 1px solid var(--pl-line); padding: 14px 0 14px 8px; font-size: var(--type-body); }
.lib-rows > li:hover { background: var(--pl-layer); }
.lib-rows > li[data-chosen] { background: color-mix(in srgb, var(--pl-accent) 8%, transparent); }
.lib-kind { border: 1px solid var(--pl-line-strong); padding: 3px 0; color: var(--pl-muted); font: 500 var(--type-caption)/1.2 var(--pl-mono); text-align: center; }
.lib-title { min-width: 0; }
.lib-link { overflow-wrap: anywhere; font-weight: 600; }
.lib-link:hover { text-decoration: underline; }
.lib-title > p, .lib-rows small, .lib-owner { color: var(--pl-muted); font-size: var(--type-caption); }
.lib-rows small { display: block; margin-top: 2px; }
.lib-revision b { font-weight: 500; }
.lib-empty { display: grid; justify-items: start; gap: 4px; border-bottom: 1px solid var(--pl-line); padding: 28px 8px; color: var(--pl-muted); font-size: var(--type-body); }
.lib-empty > :first-child { color: var(--pl-fg); }
@media (min-width: 1024px) {
  .lib[data-tree] { grid-template-columns: 236px minmax(0, 1fr); }
  .lib-tree { border-right: 1px solid var(--pl-line); padding-right: 16px; }
  .lib-tree > summary { display: none; }
}
@media (max-width: 1023px) {
  .lib-rows > li { grid-template-columns: 20px minmax(0, 1fr) auto 36px; }
  .lib-kind, .lib-owner { display: none; }
  .lib-revision { text-align: right; }
  .lib-state { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; grid-column: 2 / -1; }
  .lib-rows > li > .relative { grid-column: 4; grid-row: 1; }
}
</style>
