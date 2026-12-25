<script setup>
import { computed, onBeforeUnmount, reactive, ref } from 'vue'
import axios from 'axios'
import { FolderUp, Upload, X } from '@lucide/vue'
import SlideOver from '@/Components/slide-over.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import FileInput from '@/Components/base/FileInput.vue'
import { confidentiality, destinations, foldersToCreate, formatSize, identify } from '@/Support/documents.mjs'
import { counted } from '@/Utils/presentation.mjs'

/**
 * Brings files in, one request each, so one that fails does not stop the others. A file that
 * is already in the library is offered as the next revision of its document.
 */
const props = defineProps({
  labId: { type: Number, required: true },
  folder: { type: String, default: null },
  folders: { type: Array, required: true },
  files: { type: Array, default: () => [] },
  types: { type: Array, default: () => [] },
  categories: { type: Array, default: () => [] },
})
const emit = defineEmits(['closed', 'changed'])

const shared = reactive({ parent_id: props.folder, category: '', confidentiality_level: 'internal', lab_access: false, requires_review: true, change_reason: '' })
const places = computed(() => destinations(props.folders))
let next = 0
const items = ref([])
function add(chosen) {
  for (const { file, path = [] } of chosen) {
    if (file.name.startsWith('.')) continue
    items.value.push({ key: next++, file, path, ...identify(file.name), state: 'waiting', progress: 0, message: '' })
  }
}
add(props.files)
const picked = event => {
  add([...event.target.files].map(file => ({ file, path: (file.webkitRelativePath || '').split('/').slice(0, -1) })))
  event.target.value = ''
}
const files = ref(null)
const directory = ref(null)

const busy = ref(false)
const done = computed(() => items.value.filter(item => item.state === 'done').length)
const left = computed(() => items.value.filter(item => !['done', 'exists'].includes(item.state)))
const created = new Map()
let stopped = false
onBeforeUnmount(() => { stopped = true })
const reason = error => {
  const errors = error.response?.data?.errors
  if (errors) return Object.values(errors).flat()[0]
  if (error.response?.status === 413) return 'O ficheiro é maior do que o servidor aceita.'
  if (error.response?.status === 403) return 'Não pode carregar ficheiros nesta pasta.'
  return error.response?.data?.message || 'Não foi possível carregar. Verifique a ligação e tente de novo.'
}

async function folderFor(path) {
  for (const place of foldersToCreate([path])) {
    if (created.has(place)) continue
    const parts = place.split('/')
    const parent_id = created.get(parts.slice(0, -1).join('/')) ?? shared.parent_id
    try {
      const { data } = await axios.post(route('files.upload-folder'), { name: parts.at(-1), parent_id })
      created.set(place, data.data.id)
    } catch (error) {
      const existing = error.response?.data?.existing_folder?.id
      if (!existing) throw error
      created.set(place, existing)
    }
  }
  return created.get(path.join('/')) ?? shared.parent_id
}
async function send(item, override = false) {
  item.state = 'sending'
  item.progress = 0
  item.message = ''
  const body = new FormData()
  body.append('file', item.file)
  body.append('context_lab_id', props.labId)
  const values = override ? { override: 1, version_id: item.version, control_revision: item.control, change_reason: item.reason } : { document_number: item.document_number, document_type: item.document_type, requires_review: shared.requires_review ? 1 : 0, category: shared.category, confidentiality_level: shared.confidentiality_level, lab_access: shared.lab_access ? 1 : 0, change_reason: shared.change_reason }
  try {
    const parent_id = await folderFor(item.path)
    for (const [key, value] of Object.entries({ parent_id, ...values })) if (value !== null && value !== undefined && value !== '') body.append(key, value)
    const { data } = await axios.post(route('files.upload'), body, { onUploadProgress: event => { item.progress = event.total ? Math.round((event.loaded / event.total) * 100) : 0 } })
    item.state = 'done'
    item.message = override ? `Guardado como ${data.data.revision_code}, em rascunho` : 'Carregado'
  } catch (error) {
    item.state = error.response?.status === 409 ? 'exists' : 'failed'
    item.message = item.state === 'exists' ? '' : reason(error)
    item.version = error.response?.data?.existing_file?.current_version_id
    item.control = error.response?.data?.existing_file?.control_revision
    item.current = error.response?.data?.existing_file?.revision_code
  }
}
async function start() {
  if (busy.value || !left.value.length) return
  busy.value = true
  for (const item of left.value) {
    if (stopped) break
    await send(item)
  }
  busy.value = false
  emit('changed')
}
async function replace(item) {
  if (busy.value || !item.reason?.trim()) return
  busy.value = true
  await send(item, true)
  busy.value = false
  emit('changed')
}
</script>

<template>
  <SlideOver title="Carregar documentos" size="wide" :disabled="busy" :before-close="() => !busy" @closed="emit('closed')">
    <template #content>
      <div class="grid gap-6 px-6 py-5">
        <div class="up-drop" @dragover.prevent @drop.prevent="add([...$event.dataTransfer.files].map(file => ({ file })))">
          <Upload aria-hidden="true" />
          <p>Largue aqui os ficheiros ou escolha-os.</p>
          <div class="flex flex-wrap gap-2">
            <button type="button" class="ds-button ds-button-secondary" :disabled="busy" @click="files.click()">Escolher ficheiros</button>
            <button type="button" class="ds-button ds-button-ghost" :disabled="busy" @click="directory.click()"><FolderUp aria-hidden="true" class="size-4" /> Escolher pasta</button>
          </div>
          <FileInput ref="files" class="sr-only" multiple tabindex="-1" aria-label="Ficheiros" @change="picked" />
          <FileInput ref="directory" class="sr-only" multiple webkitdirectory tabindex="-1" aria-label="Pasta" @change="picked" />
        </div>

        <ul v-if="items.length" class="up-list" aria-label="Ficheiros a carregar">
          <li v-for="item in items" :key="item.key">
            <div class="up-name"><strong>{{ item.file.name }}</strong><small>{{ [item.path.join(' / '), formatSize(item.file.size)].filter(Boolean).join(' · ') }}</small></div>
            <template v-if="['waiting', 'failed'].includes(item.state)">
              <BaseInput v-model="item.document_number" label="Número" :disabled="busy" maxlength="255" />
              <BaseInput v-model="item.document_type" label="Tipo" :disabled="busy" maxlength="255" list="document-types" />
              <button type="button" class="ds-icon-button self-end" :aria-label="`Tirar ${item.file.name} da lista`" :disabled="busy" @click="items = items.filter(other => other !== item)"><X aria-hidden="true" class="size-4" /></button>
            </template>
            <div v-else-if="item.state === 'sending'" class="up-state"><span class="up-bar"><i :style="{ width: `${item.progress}%` }" /></span><span class="pl-num">{{ item.progress }} %</span></div>
            <div v-else-if="item.state === 'exists'" class="up-exists">
              <p>Já existe nesta pasta<template v-if="item.current">, na revisão {{ item.current }}</template>. Para guardar como nova revisão, diga o que mudou.</p>
              <div class="flex flex-wrap items-end gap-2"><BaseInput v-model="item.reason" label="O que mudou" class="min-w-56 flex-1" maxlength="1000" @keydown.enter.prevent="replace(item)" /><button type="button" class="ds-button ds-button-secondary" :disabled="busy || !item.reason?.trim()" @click="replace(item)">Guardar nova revisão</button></div>
            </div>
            <p v-else class="up-state text-[var(--pl-ok)]">{{ item.message }}</p>
            <p v-if="item.state === 'failed'" role="alert" class="up-error">{{ item.message }}</p>
          </li>
        </ul>
        <datalist id="document-types"><option v-for="type in types" :key="type" :value="type" /></datalist>
        <datalist id="document-categories"><option v-for="category in categories" :key="category" :value="category" /></datalist>

        <section v-if="items.length" class="pl-form-section">
          <header><h3>Para todos</h3></header>
          <div class="pl-form-grid">
            <RecordSelect v-model="shared.parent_id" :records="places" label="Pasta" placeholder="Biblioteca, sem pasta" :disabled="busy" />
            <BaseInput v-model="shared.category" label="Categoria" list="document-categories" maxlength="255" :disabled="busy" />
            <BaseSelect v-model="shared.confidentiality_level" label="Classificação" :disabled="busy"><option v-for="(label, key) in confidentiality" :key="key" :value="key">{{ label }}</option></BaseSelect>
            <BaseInput v-model="shared.change_reason" label="Motivo da emissão" placeholder="Primeira emissão" maxlength="1000" :disabled="busy" />
            <label class="pl-choice pl-span-2"><CheckboxInput v-model="shared.requires_review" class="ds-checkbox" :disabled="busy" /><span><strong>Parecer independente</strong><small>Para novos documentos, peça um parecer antes de aprovar. As novas revisões conservam as regras do documento.</small></span></label>
            <label class="pl-choice pl-span-2"><CheckboxInput v-model="shared.lab_access" class="ds-checkbox" :disabled="busy" /><span><strong>Aberto a todo o laboratório</strong><small>Depois de aprovado, qualquer pessoa do laboratório consulta a revisão em vigor.</small></span></label>
          </div>
        </section>
      </div>
    </template>
    <template #action_buttons>
      <div class="flex flex-wrap items-center justify-end gap-2">
        <span v-if="done" class="mr-auto text-sm" role="status">{{ counted(done, 'documento carregado', 'documentos carregados') }}</span>
        <button type="button" class="ds-button" :class="left.length ? 'ds-button-secondary' : 'ds-button-primary'" :disabled="busy" @click="emit('closed')">{{ done ? 'Fechar' : 'Cancelar' }}</button>
        <button v-if="left.length" type="button" class="ds-button ds-button-primary" :disabled="busy" @click="start">{{ busy ? 'A carregar…' : `Carregar ${counted(left.length, 'documento', 'documentos')}` }}</button>
      </div>
    </template>
  </SlideOver>
</template>

<style scoped>
.up-drop { position: relative; display: grid; justify-items: center; gap: 12px; border: 1px dashed var(--pl-line-strong); padding: 28px 20px; font-size: var(--type-body); text-align: center; }
.up-drop > svg { width: 22px; color: var(--pl-muted); }
.up-list > li { display: grid; grid-template-columns: minmax(0, 1fr) 150px 190px 36px; align-items: center; gap: 8px 12px; border-bottom: 1px solid var(--pl-line); padding: 12px 0; }
.up-name { min-width: 0; font-size: var(--type-body); }
.up-name strong { display: block; overflow-wrap: anywhere; font-weight: 600; }
.up-name small { color: var(--pl-muted); font-size: var(--type-caption); }
.up-state { display: flex; grid-column: 2 / -1; align-items: center; justify-content: flex-end; gap: 12px; font-size: var(--type-body); }
.up-bar { width: 160px; height: 8px; background: var(--pl-layer); }
.up-bar > i { display: block; height: 100%; background: var(--pl-accent); }
.up-exists { display: grid; grid-column: 1 / -1; gap: 10px; border-left: 2px solid var(--pl-accent); padding-left: 12px; font-size: var(--type-body); }
.up-error { grid-column: 1 / -1; color: var(--pl-bad); font-size: var(--type-caption); }
@media (max-width: 767px) { .up-list > li { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) 36px; } .up-name { grid-column: 1 / -1; } }
</style>
