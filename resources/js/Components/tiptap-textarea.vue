<script setup>
import { computed, ref, useId, watch } from 'vue'
import { EditorContent, useEditor, VueNodeViewRenderer } from '@tiptap/vue-3'
import {
  AlignCenter, AlignJustify, AlignLeft, AlignRight, Bold, Code, Ellipsis, Heading, ImagePlus,
  Italic, Link as LinkIcon, List, ListOrdered, Quote, Redo2, Strikethrough, Subscript, Superscript,
  Table as TableIcon, Underline, Undo2,
} from '@lucide/vue'
import DialogModal from '@/Components/dialog-modal.vue'
import ImageNodeView from '@/Components/ImageNodeView.vue'
import { documentChange, documentExtensions, imageInsertionPoint, readDocumentImages, spacingOptions } from '@/Extensions/Tiptap/document.mjs'
import { safePreviewMediaUrl } from '@/Support/report-studio-preview-safety.mjs'

const props = defineProps({ modelValue: { type: String, default: '' } })
const emit = defineEmits(['update:modelValue'])
const dialog = ref('')
const toolsOpen = ref(false)
const link = ref('')
const image = ref({ title: '', src: '', alt: '' })
const imageFiles = ref([])
const withHeaderRow = ref(false)
const editorError = ref('')
const dialogError = ref('')
const fileErrorId = useId()
const reading = ref(false)
const editor = useEditor({
  extensions: documentExtensions(VueNodeViewRenderer(ImageNodeView)),
  content: props.modelValue || '<p></p>',
  editorProps: {
    attributes: {
      role: 'textbox',
      'aria-label': 'Conteúdo do documento',
      'aria-multiline': 'true',
      lang: 'pt-AO',
    },
    handleClick(_view, position, event) {
      if (event.button !== 0 || event.shiftKey || event.ctrlKey || event.metaKey || event.altKey || !event.target.closest('a')) return false
      // An immediate ArrowRight otherwise exits the previous link before selectionchange arrives.
      return editor.value.commands.setTextSelection(position)
    },
    handlePaste(view, event) {
      if (!event.clipboardData?.files.length) return false
      insertFiles(event.clipboardData.files)
      return true
    },
    handleDrop(view, event) {
      if (!event.dataTransfer?.files.length) return false
      const position = view.posAtCoords({ left: event.clientX, top: event.clientY })
      insertFiles(event.dataTransfer.files, position?.pos)
      return true
    },
  },
  onUpdate: ({ editor }) => emit('update:modelValue', editor.getHTML()),
})

watch(() => props.modelValue, newValue => {
  if (editor.value && newValue !== editor.value.getHTML()) {
    editor.value.commands.setContent(newValue || '<p></p>', { emitUpdate: false });
  }
})

const marks = [
  ['bold', 'Negrito', Bold, 'toggleBold'],
  ['italic', 'Itálico', Italic, 'toggleItalic'],
  ['underline', 'Sublinhado', Underline, 'toggleUnderline'],
  ['bulletList', 'Lista com marcas', List, 'toggleBulletList'],
  ['orderedList', 'Lista numerada', ListOrdered, 'toggleOrderedList'],
]
const moreMarks = [
  ['strike', 'Rasurado', Strikethrough, 'toggleStrike'],
  ['superscript', 'Superior à linha', Superscript, 'toggleSuperscript'],
  ['subscript', 'Inferior à linha', Subscript, 'toggleSubscript'],
  ['blockquote', 'Citação', Quote, 'toggleBlockquote'],
  ['codeBlock', 'Código', Code, 'toggleCodeBlock'],
]
const alignment = [
  ['left', 'Alinhar à esquerda', AlignLeft], ['center', 'Centrar', AlignCenter],
  ['right', 'Alinhar à direita', AlignRight], ['justify', 'Justificar', AlignJustify],
]
const tableActions = {
  addColumnBefore: 'Coluna antes', addColumnAfter: 'Coluna depois',
  addRowBefore: 'Linha antes', addRowAfter: 'Linha depois',
  toggleHeaderRow: 'Cabeçalho de linha', toggleHeaderColumn: 'Cabeçalho de coluna',
  toggleHeaderCell: 'Célula de cabeçalho', mergeOrSplit: 'Unir ou dividir',
  mergeCells: 'Unir células', splitCell: 'Separar células',
  goToPreviousCell: 'Célula anterior', goToNextCell: 'Célula seguinte',
  deleteRow: 'Apagar linha', deleteColumn: 'Apagar coluna',
  fixTables: 'Corrigir estrutura', deleteTable: 'Apagar tabela',
}
const blockType = computed(() => editor.value?.isActive('heading') ? 'heading' : 'paragraph')

function showTools(name) {
  dialogError.value = ''
  editorError.value = ''
  if (name === 'Ligação') link.value = editor.value.getAttributes('link').href || ''
  if (name === 'Inserir imagem') {
    image.value = { title: '', src: '', alt: '' }
    imageFiles.value = []
  }
  dialog.value = name
  toolsOpen.value = true
}

function changeLink(remove = false) {
  const href = link.value.trim()
  if (!remove && (!/^(https?:\/\/|ftp:\/\/|mailto:|tel:)\S+$/i.test(href) || !URL.canParse(href))) {
    dialogError.value = 'Indique um endereço completo, por exemplo https://exemplo.ao.'
    return
  }
  const chain = documentChange(editor.value).extendMarkRange('link')
  if (remove) chain.unsetLink()
  else if (editor.value.state.selection.empty && !editor.value.isActive('link')) {
    chain.insertContent({ type: 'text', text: href, marks: [{ type: 'link', attrs: { href } }] })
  } else chain.setLink({ href })
  chain.run()
  toolsOpen.value = false
}

async function insertFiles(files, position) {
  if (reading.value) return
  const target = editor.value
  const { doc } = target.state
  const location = imageInsertionPoint(target.state, position)
  const feedback = toolsOpen.value ? dialogError : editorError
  feedback.value = ''
  reading.value = true
  const nodes = await readDocumentImages(files).catch(reason => { feedback.value = reason.message })
  reading.value = false
  if (!nodes || target.isDestroyed) return
  if (target.state.doc !== doc) {
    feedback.value = 'O documento mudou durante a leitura. Escolha novamente o local da imagem.'
    return
  }
  if (toolsOpen.value && dialog.value === 'Inserir imagem' && nodes.length === 1) {
    nodes[0].attrs.alt = image.value.alt || nodes[0].attrs.alt
    nodes[0].attrs.title = image.value.title
  }
  documentChange(target).insertContentAt(location, nodes).run()
  toolsOpen.value = false
}

function insertImage() {
  if (imageFiles.value.length) return insertFiles(imageFiles.value)
  const src = safePreviewMediaUrl(image.value.src)
  if (!/^(https?:\/\/|\/(?!\/))/i.test(src)) {
    dialogError.value = 'Indique o endereço completo da imagem ou um caminho iniciado por /.'
    return
  }
  documentChange(editor.value).insertContentAt(imageInsertionPoint(editor.value.state), {
    type: 'image', attrs: { ...image.value, src },
  }).run()
  toolsOpen.value = false
}
</script>

<template>
  <div class="document-editor">
    <template v-if="editor">
      <div class="editor-tools" role="group" aria-label="Formatação do documento">
        <button type="button" title="Anular" aria-label="Anular" :disabled="!editor.can().undo()" @click="editor.chain().focus().undo().run()"><Undo2 /></button>
        <button type="button" title="Refazer" aria-label="Refazer" :disabled="!editor.can().redo()" @click="editor.chain().focus().redo().run()"><Redo2 /></button>
        <button type="button" title="Estilo do parágrafo" aria-label="Estilo do parágrafo" aria-haspopup="dialog" @click="showTools('Parágrafo')"><Heading /></button>
        <button
          v-for="[mark, label, icon, action] in marks"
          :key="mark"
          type="button"
          :title="label"
          :aria-label="label"
          :aria-pressed="editor.isActive(mark)"
          @click="editor.chain().focus()[action]().run()"
        ><component :is="icon" /></button>
        <button type="button" title="Ligação" aria-label="Ligação" aria-haspopup="dialog" @click="showTools('Ligação')"><LinkIcon /></button>
        <button type="button" title="Tabela" aria-label="Tabela" aria-haspopup="dialog" @click="showTools('Tabela')"><TableIcon /></button>
        <button type="button" title="Inserir imagem" aria-label="Inserir imagem" aria-haspopup="dialog" :disabled="reading" @click="showTools('Inserir imagem')"><ImagePlus /></button>
        <button type="button" title="Mais formatos" aria-label="Mais formatos" aria-haspopup="dialog" @click="showTools('Mais formatos')"><Ellipsis /></button>
      </div>
      <EditorContent :editor="editor" />
      <div class="editor-count">
        <span v-if="reading" role="status">A ler imagens…</span>
        <span v-if="editorError" role="alert" class="text-[var(--pl-bad)]">{{ editorError }}</span>
        <span>{{ editor.storage.characterCount.characters() }} caracteres</span>
        <span>{{ editor.storage.characterCount.words() }} palavras</span>
      </div>

      <DialogModal :show="toolsOpen" :closeable="!reading" max-width="lg" @close="toolsOpen = false">
        <template #title>{{ dialog }}</template>
        <template #content>
          <div v-if="dialog === 'Parágrafo'" class="grid gap-4">
            <div class="grid grid-cols-2 gap-2">
              <button type="button" class="ds-button ds-button-secondary col-span-2" :aria-pressed="editor.isActive('paragraph')" @click="editor.commands.setParagraph()">Texto normal</button>
              <button v-for="level in 6" :key="level" type="button" class="ds-button ds-button-secondary" :aria-pressed="editor.isActive('heading', { level })" @click="editor.commands.setHeading({ level })">
                Título {{ level }}
              </button>
            </div>
            <div class="editor-tools" role="group" aria-label="Alinhamento">
              <button v-for="[value, label, icon] in alignment" :key="value" type="button" :title="label" :aria-label="label" :aria-pressed="editor.isActive({ textAlign: value })" @click="editor.commands.setTextAlign(value)">
                <component :is="icon" />
              </button>
            </div>
            <BaseSelect
              label="Espaçamento entre linhas"
              :model-value="editor.getAttributes(blockType).lineHeight || 'leading-normal'"
              @update:model-value="editor.commands.updateAttributes(blockType, { lineHeight: $event })"
            >
              <option v-for="(label, key) in spacingOptions" :key="key" :value="key">{{ label }}</option>
            </BaseSelect>
          </div>

          <div v-else-if="dialog === 'Mais formatos'" class="grid gap-3">
            <div class="editor-tools" role="group" aria-label="Estilos de texto">
              <button v-for="[mark, label, icon, action] in moreMarks" :key="mark" type="button" :title="label" :aria-label="label" :aria-pressed="editor.isActive(mark)" @click="editor.commands[action]()"><component :is="icon" /></button>
            </div>
            <div class="grid grid-cols-2 gap-2">
              <BaseInput label="Cor do texto" type="color" :value="editor.getAttributes('textStyle').color || '#061f46'" @change="editor.commands.setColor($event.target.value)" />
              <BaseInput label="Marcador" type="color" :value="editor.getAttributes('highlight').color || '#0757b5'" @change="editor.commands.setHighlight({ color: $event.target.value })" />
              <button type="button" class="ds-button ds-button-secondary" @click="editor.commands.unsetColor()">Cor original</button>
              <button type="button" class="ds-button ds-button-secondary" @click="editor.commands.unsetHighlight()">Sem marcador</button>
            </div>
            <button type="button" class="ds-button ds-button-secondary" @click="editor.commands.setFontFamily('cursive')">Letra cursiva</button>
            <button type="button" class="ds-button ds-button-secondary" @click="editor.commands.setHardBreak()">Quebra de linha</button>
            <button type="button" class="ds-button ds-button-secondary" @click="editor.commands.setHorizontalRule()">Linha horizontal</button>
            <button type="button" class="ds-button ds-button-secondary" @click="editor.commands.unsetAllMarks()">Limpar formatação de texto</button>
            <button type="button" class="ds-button ds-button-secondary" @click="editor.commands.clearNodes()">Limpar estilos de bloco</button>
          </div>

          <div v-else-if="dialog === 'Tabela'" class="grid gap-2 sm:grid-cols-2">
            <template v-if="!editor.isActive('table')">
              <label class="flex items-center gap-2 sm:col-span-2">
                <CheckboxInput v-model="withHeaderRow" />Usar a primeira linha para títulos de coluna
              </label>
              <button type="button" class="ds-button ds-button-primary sm:col-span-2" @click="editor.commands.insertTable({ rows: 3, cols: 3, withHeaderRow }); toolsOpen = false">
                Inserir tabela 3 × 3
              </button>
            </template>
            <template v-else>
              <button
                v-for="(label, action) in tableActions"
                :key="action"
                type="button"
                :class="['ds-button', action === 'deleteTable' ? 'ds-button-danger' : 'ds-button-secondary']"
                :disabled="!editor.can()[action]()"
                @click="editor.commands[action](); toolsOpen = false"
              >{{ label }}</button>
            </template>
          </div>

          <form v-else-if="dialog === 'Ligação'" class="grid gap-3" @submit.prevent="changeLink()">
            <BaseInput v-model="link" type="text" label="Endereço" placeholder="https://exemplo.ao" required :error="dialogError" @update:model-value="dialogError = ''" />
            <button type="submit" class="ds-button ds-button-primary">Aplicar ligação</button>
            <button v-if="editor.isActive('link')" type="button" class="ds-button ds-button-secondary" @click="changeLink(true)">Remover ligação</button>
          </form>

          <form v-else-if="dialog === 'Inserir imagem'" class="grid gap-3" @submit.prevent="insertImage">
            <label class="grid gap-1">
              <span class="ds-field-label">Ficheiro PNG ou JPEG até 5 MB</span>
              <FileInput
                accept="image/png,image/jpeg"
                :disabled="reading"
                :aria-invalid="!!imageFiles.length && !!dialogError"
                :aria-describedby="imageFiles.length && dialogError ? fileErrorId : undefined"
                @change="imageFiles = $event.target.files; dialogError = ''"
              />
            </label>
            <p v-if="imageFiles.length && dialogError" :id="fileErrorId" role="alert" class="ds-field-error">{{ dialogError }}</p>
            <BaseInput
              v-model="image.src" type="text" label="Ou endereço da imagem" placeholder="https://… ou /storage/…"
              :disabled="!!imageFiles.length" :error="imageFiles.length ? '' : dialogError" @update:model-value="dialogError = ''"
            />
            <BaseInput v-model="image.title" type="text" label="Título" />
            <BaseInput v-model="image.alt" type="text" label="Descrição acessível" placeholder="O que mostra a imagem?" />
            <button type="submit" class="ds-button ds-button-primary" :disabled="reading || (!image.src.trim() && !imageFiles.length)">{{ reading ? 'A ler imagem…' : 'Adicionar imagem' }}</button>
          </form>
        </template>
        <template #footer>
          <button type="button" class="ds-button ds-button-secondary" :disabled="reading" @click="toolsOpen = false">Fechar</button>
        </template>
      </DialogModal>
    </template>
  </div>
</template>

<style scoped>
.document-editor {
  container-type: inline-size;
  border: 1px solid var(--pl-line);
  overflow-wrap: anywhere;
  min-width: 0;
}
.editor-tools,
.editor-count {
  align-items: center;
  background: var(--pl-layer);
  color: var(--pl-fg);
  padding: .25rem;
}
.document-editor > .editor-tools {
  display: grid;
  grid-template-columns: repeat(12, 44px);
  border-bottom: 1px solid var(--pl-line);
}
.editor-tools button {
  scroll-margin-block: 24px;
  display: grid;
  place-items: center;
  min-width: 0;
  min-height: 44px;
}
.document-editor :deep(.tiptap) { --tools-space: 64px; }
@container (max-width: 536px) {
  .document-editor > .editor-tools { grid-template-columns: repeat(6, minmax(0, 1fr)); }
  .document-editor :deep(.tiptap) { --tools-space: 108px; }
}
@container (max-width: 272px) {
  .document-editor > .editor-tools { grid-template-columns: repeat(4, minmax(0, 1fr)); }
  .document-editor :deep(.tiptap) { --tools-space: 152px; }
}
:deep(.tiptap), :deep(.tiptap :is(a, button)) { scroll-margin-top: var(--tools-space); }
.editor-tools svg { width: 1.25rem; height: 1.25rem; }
.editor-tools button:disabled { opacity: .4; }
.editor-tools button:hover:not(:disabled),
button[aria-pressed=true] {
  color: var(--pl-accent);
  background: var(--pl-bg);
  box-shadow: inset 0 -2px var(--pl-accent);
}
.editor-count {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: .5rem 1rem;
  padding: .5rem .75rem;
  font-size: var(--type-caption);
  color: var(--pl-muted);
  font-variant-numeric: tabular-nums;
}
:deep(.tiptap) {
  min-height: 16rem;
  padding: 1rem;
  font-size: var(--type-body);
  line-height: 1.5;
}
:deep(.tiptap:focus-visible) { outline: 2px solid var(--pl-accent); outline-offset: -2px; }
:deep(.tiptap p.is-editor-empty:first-child::before) {
  content: attr(data-placeholder);
  float: left;
  height: 0;
  color: var(--pl-muted);
  pointer-events: none;
}
:deep(.tiptap :is(p, blockquote, pre, hr, table)) { margin-block: .5rem; }
:deep(.tiptap :is(h1, h2, h3, h4, h5, h6)) { font-weight: 700; margin-block: .75rem; line-height: 1.25; }
:deep(.tiptap h1) { font-size: var(--type-title); }
:deep(.tiptap h2) { font-size: var(--type-lead); }
:deep(.tiptap blockquote) { border-inline-start: .25rem solid var(--pl-line); padding-inline-start: 1rem; }
:deep(.tiptap ul) { list-style: disc; padding-inline-start: 1.5rem; }
:deep(.tiptap ol) { list-style: decimal; padding-inline-start: 1.5rem; }
:deep(.tiptap a) {
  display: inline-block;
  min-width: 24px;
  min-height: 24px;
  max-width: 100%;
  color: var(--pl-accent);
  text-decoration: underline;
  line-height: max(1.5em, 24px);
}
:deep(.tiptap :is(pre, .tableWrapper)) { max-width: 100%; overflow-x: auto; }
:deep(.tiptap table) { table-layout: fixed; width: 100%; border-collapse: collapse; }
:deep(.tiptap :is(th, td)) { border: 1px solid var(--pl-line); padding: .5rem; position: relative; }
:deep(.tiptap :is(th, .selectedCell)) { background: var(--pl-layer); }
:deep(.column-resize-handle) { position: absolute; inset: 0 0 0 auto; width: .25rem; background: var(--pl-accent); }
:deep(.resize-cursor) { cursor: col-resize; }
</style>
