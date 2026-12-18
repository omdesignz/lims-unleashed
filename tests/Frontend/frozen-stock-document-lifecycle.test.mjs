import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc'
import { computed, ref } from 'vue'

const read = path => readFileSync(new URL('../../resources/js/' + path, import.meta.url), 'utf8')
const stock = read('Pages/Inventory/Index.vue')
const body = name => stock.match(new RegExp('function ' + name + '\\([^)]*\\) \\{([\\s\\S]*?)\\n\\}'))[1]

test('stock confirmation freezes selection, prevents replacement and submits only that intent', () => {
  const calls = []
  const state = { archiveProcessing: ref(false), form: { processing: false }, rows: ref([{ id: 7, selected: true }, { id: 8, selected: false }]),
    bulkRecordIds: ref([]), selectedAction: ref(null), showActionConfirmation: ref(false),
    submitArchive: (...args) => calls.push(args), closeActionConfirmation: () => {} }
  const invoke = (name, ...args) => new Function(...Object.keys(state), ...(name === 'requestBulkAction' ? ['action'] : []), body(name))(...Object.values(state), ...args)
  invoke('requestBulkAction', 'delete')
  state.rows.value[0].selected = false
  state.rows.value[1].selected = true
  invoke('requestBulkAction', 'restore')
  invoke('executeBulkAction')
  assert.deepEqual(calls, [['delete', [7]]])
  assert.equal(state.showActionConfirmation.value, true)
  state.archiveProcessing.value = true
  invoke('executeBulkAction')
  assert.equal(calls.length, 1)
  assert.match(stock, /:archive-handler="submitArchive"/)
  assert.match(stock, /destroyUrl: \(\) => route\('inventory.destroy'\)/)
  assert.match(stock, /restoreUrl: \(\) => route\('inventory.restore'\)/)
  assert.doesNotMatch(stock, /router\.get\(route\(`inventory/)
})

test('document actions are capability gated, reversible, and share persistent failure/pending protection', () => {
  const show = read('Pages/VAPInventory/Items/Show.vue')
  assert.match(show, /v-if="canEdit && !document.archived"/)
  assert.match(show, /v-if="canEdit && document.archived"/)
  assert.match(show, /:disabled="documentProcessing"/)
  assert.match(show, /restoreUrl: ids => route\('vap-inventory.items.attachments.restore'/)
  assert.match(show, /documentFailed \? 'alert' : 'status'/)
  assert.doesNotMatch(show, /<TrashIcon/)
  const media = read('Pages/Media/Index.vue')
  assert.doesNotMatch(media, /media\.destroy|media\.restore|select-action/)
})

test('a second selection appends to the current upload and each file keeps its own outcome', async () => {
  const source = parse(read('Pages/Media/Create.vue')).descriptor.scriptSetup.content
  const script = source.slice(source.indexOf('const dragging ='))
  let dispose
  const requests = []
  const upload = {
    clearErrors() { this.errors = {} },
    post() {
      this.processing = true
      return new Promise((resolve, reject) => requests.push({ name: this.file.name, resolve, reject }))
        .finally(() => { this.processing = false })
    },
    defaults(data) { Object.assign(this, data); return this },
    reset() {},
    cancel() { requests.at(-1).reject() },
  }
  const state = new Function('ref', 'computed', 'useHttp', 'onScopeDispose', 'route', script + '\nreturn {addFiles, entries, completed}')
    (ref, computed, () => upload, handler => { dispose = handler }, value => value)
  const batch = state.addFiles([{ name: 'primeira.png' }, { name: 'inválida.txt' }])
  await state.addFiles([{ name: 'rede.png' }, { name: 'última.webp' }])
  assert.equal(requests.length, 1)
  requests[0].resolve({ id: 1, preview_url: 'a' })
  await new Promise(resolve => setImmediate(resolve))
  upload.errors.file = 'Formato inválido'
  requests[1].reject()
  await new Promise(resolve => setImmediate(resolve))
  requests[2].reject()
  await new Promise(resolve => setImmediate(resolve))
  requests[3].resolve({ id: 4, preview_url: 'b' })
  await batch
  assert.deepEqual(requests.map(item => item.name), ['primeira.png', 'inválida.txt', 'rede.png', 'última.webp'])
  assert.equal(state.completed.value, 2)
  assert.equal(state.entries.value[1].error, 'Formato inválido')
  assert.match(state.entries.value[2].error, /confirmar o envio/)
  assert.equal(state.entries.value[3].preview, 'b')
  assert.ok(state.entries.value.every(item => item.file === null))
  const abandoned = state.addFiles([{ name: 'em curso.png' }, { name: 'em espera.jpg' }])
  dispose()
  await abandoned
  assert.equal(requests.length, 5)
})

test('changed private-file and stock surfaces compile with single roots', () => {
  for (const path of ['Pages/Inventory/Index.vue', 'Pages/VAPInventory/Items/Show.vue', 'Pages/VAPInventory/Items/Edit.vue', 'Components/vap-inventory/InventoryItemFormSurface.vue', 'Pages/Media/Index.vue', 'Pages/Media/Create.vue']) {
    const source = read(path)
    const { descriptor, errors } = parse(source)
    assert.deepEqual(errors, [], path)
    assert.equal(descriptor.template.ast.children.filter(node => node.type === 1).length, 1, path)
    const script = compileScript(descriptor, { id: path })
    const template = compileTemplate({ source: descriptor.template.content, filename: path, id: path,
      compilerOptions: { bindingMetadata: script.bindings } })
    assert.deepEqual(template.errors, [], path)
  }
})
