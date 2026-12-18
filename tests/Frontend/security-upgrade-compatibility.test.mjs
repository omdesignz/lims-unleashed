import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { spawnSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { test } from 'node:test';
import { Editor } from '@tiptap/core';
import { history, undoDepth } from '@tiptap/pm/history';
import { compileStyle, parse } from '@vue/compiler-sfc';
import { documentChange, documentExtensions, imageInsertionPoint, readDocumentImages } from '../../resources/js/Extensions/Tiptap/document.mjs';
import { diffLines } from 'diff';
import katex from 'katex';

test('upgraded Vue type checker accepts typed templates and detects invalid property usage', () => {
  const require = createRequire(import.meta.url);
  const directory = mkdtempSync(join(tmpdir(), 'lims-vue-types-'));
  try {
    writeFileSync(join(directory, 'tsconfig.json'), JSON.stringify({
      compilerOptions: {
        strict: true, noEmit: true, skipLibCheck: true, target: 'ES2022',
        module: 'ESNext', moduleResolution: 'Bundler', types: [],
        paths: { vue: [join(dirname(require.resolve('vue/package.json')), 'dist/vue.d.ts')] },
      },
      include: ['Fixture.vue'],
    }));
    const check = () => spawnSync(process.execPath, [require.resolve('vue-tsc/bin/vue-tsc.js'), '--project', join(directory, 'tsconfig.json')], { encoding: 'utf8', timeout: 30000 });
    const component = (expression) => `<script setup lang="ts">defineProps<{ count: number }>();</script><template><p>{{ ${expression} }}</p></template>`;
    writeFileSync(join(directory, 'Fixture.vue'), component('count.toFixed(1)'));
    const valid = check();
    assert.equal(valid.status, 0, valid.stdout + valid.stderr);
    writeFileSync(join(directory, 'Fixture.vue'), component('count.toUpperCase()'));
    const invalid = check();
    assert.equal(invalid.status, 2, invalid.stdout + invalid.stderr);
    assert.match(invalid.stdout, /toUpperCase.*number/);
  } finally {
    rmSync(directory, { recursive: true, force: true });
  }
});

const readComponent = (name) => readFileSync(new URL(`../../resources/js/Components/${name}.vue`, import.meta.url), 'utf8');
const extensions = documentExtensions();

test('migrated editor preserves saved table, link and text formatting content', () => {
  const content = { type: 'doc', content: [
    { type: 'paragraph', content: [{ type: 'text', text: 'Resultado', marks: [
      { type: 'bold' }, { type: 'underline' }, { type: 'link', attrs: { href: 'https://example.org/results' } },
      { type: 'textStyle', attrs: { color: '#123456', fontFamily: 'Arial' } },
    ] }] },
    { type: 'table', content: [{ type: 'tableRow', content: [
      { type: 'tableHeader', content: [{ type: 'paragraph', content: [{ type: 'text', text: 'pH' }] }] },
      { type: 'tableCell', content: [{ type: 'paragraph', content: [{ type: 'text', text: '7.2' }] }] },
    ] }] },
  ] };
  const editor = new Editor({ element: null, extensions, content });
  const saved = editor.getJSON();
  const restored = new Editor({ element: null, extensions, content: saved });
  assert.deepEqual(restored.getJSON(), saved);
  assert.equal(saved.content.length, 2);
  assert.equal(saved.content[1].content[0].content[1].content[0].content[0].text, '7.2');
  assert.ok(saved.content[0].content[0].marks.some((mark) => mark.type === 'link' && mark.attrs.href === 'https://example.org/results'));
  const names = editor.extensionManager.extensions.map((extension) => extension.name);
  assert.equal(new Set(names).size, names.length);
  editor.destroy();
  restored.destroy();
});

for (const component of ['report-studio', 'proposal-template']) {
  test(`${component} synchronizes parent content without emitting an edit`, () => {
    const workbench = readComponent(`${component}/studio-workbench`);
    assert.match(workbench, /defineAsyncComponent\(\(\) => import\('@\/Components\/tiptap-textarea.vue'\)\)/);
    assert.match(workbench, component === 'proposal-template'
      ? /<DocumentEditor [^>]*v-model="form\.content"/
      : /<DocumentEditor [^>]*v-model="props\.layoutSchema\.body_html"/);
    assert.doesNotMatch(workbench, /fancy-textarea|contentLength/);
    const source = readComponent('tiptap-textarea');
    const statement = source.match(/editor\.value\.commands\.setContent\([^;]+emitUpdate: false[^;]+;/)[0];
    const calls = [];
    const editor = { value: { commands: { setContent: (...args) => calls.push(args) } } };
    const sync = new Function('editor', 'newValue', statement);
    sync(editor, '<p>Saved result</p>');
    sync(editor, '');
    assert.deepEqual(calls, [['<p>Saved result</p>', { emitUpdate: false }], ['<p></p>', { emitUpdate: false }]]);
  });
}

test('upgraded diff preserves added, removed and unchanged file lines', () => {
  const before = 'Identificação\npH: 7.1\n';
  const after = 'Identificação\npH: 7.2\n';
  const changes = diffLines(before, after);
  assert.equal(changes.filter((part) => !part.added).map((part) => part.value).join(''), before);
  assert.equal(changes.filter((part) => !part.removed).map((part) => part.value).join(''), after);
  assert.equal(changes.find((part) => part.added).value, 'pH: 7.2\n');
  assert.equal(changes.find((part) => part.removed).value, 'pH: 7.1\n');
});

test('formula component renders equations and rejects unsafe HTML commands', () => {
  const body = readComponent('formula-display').match(/const renderFormula = \(formula\) => \{([\s\S]*?)\n\};/)[1];
  const renderedFormula = { value: '' };
  const render = new Function('formula', 'katex', 'renderedFormula', body);
  render(String.raw`\frac{a}{b} = \sqrt{4}`, katex, renderedFormula);
  assert.match(renderedFormula.value, /class="katex"/);
  assert.match(renderedFormula.value, /<math/);
  render(String.raw`\href{javascript:alert(1)}{unsafe}`, katex, renderedFormula);
  assert.doesNotMatch(renderedFormula.value, /<a\b|href="javascript:/);
  render(String.raw`\invalidcommand{`, katex, renderedFormula);
  assert.match(renderedFormula.value, /katex-error|color/);
});

test('typography parser override preserves shared pseudo-element selectors', () => {
  const require = createRequire(import.meta.url);
  const { commonTrailingPseudos } = require('@tailwindcss/typography/src/utils.js');
  assert.deepEqual(commonTrailingPseudos('p::before,a::before'), ['::before', 'p,a']);
  assert.deepEqual(commonTrailingPseudos('p::before,a::after'), [null, 'p::before,a::after']);
});

test('a crop edits only the clicked node and leaves a failed export untouched', () => {
  const node = readComponent('ImageNodeView');
  assert.match(node, /<button[\s\S]*aria-haspopup="dialog"/);
  assert.match(node, /defineAsyncComponent/);
  assert.doesNotMatch(node, /editor.commands.updateAttributes/);
  const cropping = { value: true };
  const updates = [];
  const edit = new Function('props', 'cropping', node.split('function applyCrop(src)')[1].split('</script>')[0].replace(/^\s*\{/, 'return src => {'))(
    { updateAttributes: update => updates.push(update) }, cropping,
  );
  const modal = readComponent('image-cropper-modal');
  assert.match(modal, /grid grid-cols-1 gap-4/);
  assert.match(modal, /<Cropper[\s\S]*?w-full min-w-0/);
  assert.match(modal, /__foreground\) \{ background: var\(--ink\)/);
  const failed = { value: false };
  let result;
  const apply = new Function('cropper', 'emit', 'failed', 'return function applyCrop()' + modal.split('function applyCrop()')[1].split('</script>')[0])(
    { value: { getResult: () => ({ canvas: { toDataURL: () => result } }) } },
    (name, src) => { assert.equal(name, 'crop'); edit(src); }, failed,
  );
  result = 'data:,';
  apply();
  assert.equal(failed.value, true);
  assert.deepEqual(updates, []);
  result = 'data:image/png;base64,AA==';
  apply();
  assert.deepEqual(updates, [{ src: result, height: null }]);
  assert.equal(cropping.value, false);
});

test('the shared editor retains long documents, paragraph layout and image attributes across edits', () => {
  const text = 'Resultado e incerteza. '.repeat(750);
  const content = { type: 'doc', content: [
    { type: 'heading', attrs: { level: 3, lineHeight: 'leading-tight' }, content: [{ type: 'text', text: 'Boletim' }] },
    { type: 'paragraph', content: [
      { type: 'text', text },
      { type: 'image', attrs: { id: 'selo', src: '/storage/selo.png', alt: 'Selo', width: 120, height: 100, fileName: 'selo.png' } },
    ] },
  ] };
  const editor = new Editor({ element: null, extensions, content });
  editor.commands.insertContentAt(1, { type: 'text', text: 'A ' });
  const saved = editor.getJSON();
  assert.equal(saved.content[0].attrs.lineHeight, 'leading-tight');
  assert.equal(saved.content[0].content[0].text, 'A Boletim');
  assert.equal(saved.content[1].content[0].text, text);
  for (const [key, value] of Object.entries(content.content[1].content[1].attrs)) {
    assert.equal(saved.content[1].content[1].attrs[key], value);
  }
  editor.destroy();
});

test('document text, link and image can be undone separately even when inserted in quick succession', () => {
  const editor = new Editor({ element: null, extensions: documentExtensions(), content: { type: 'doc', content: [{ type: 'paragraph' }] } });
  editor.view.updateState(editor.state.reconfigure({ plugins: [history()] }));
  const href = 'https://exemplo.ao';
  editor.commands.insertContent({ type: 'text', text: 'Documento ' });
  documentChange(editor).insertContent({ type: 'text', text: href, marks: [{ type: 'link', attrs: { href } }] }).run();
  documentChange(editor).insertContentAt(imageInsertionPoint(editor.state), { type: 'image', attrs: { src: '/marca.jpg' } }).run();
  assert.equal(undoDepth(editor.state), 3);
  editor.commands.undo();
  assert.equal(editor.state.doc.textContent, 'Documento ' + href);
  assert.equal(editor.state.doc.firstChild.lastChild.marks[0].attrs.href, href);
  editor.commands.undo();
  assert.equal(editor.state.doc.textContent, 'Documento ');
  editor.commands.redo();
  editor.commands.redo();
  assert.equal(editor.state.doc.firstChild.lastChild.type.name, 'image');
  editor.destroy();
});

test('inserting a document image keeps a displayed URL intact and respects selected text', () => {
  const href = 'https://exemplo.ao';
  const marks = [{ type: 'link', attrs: { href } }];
  const content = { type: 'doc', content: [{ type: 'paragraph', content: [
    { type: 'text', text: href, marks },
    { type: 'text', text: ' ' },
    { type: 'text', text: 'Relatório', marks },
  ] }] };
  const editor = new Editor({ element: null, extensions: documentExtensions(), content });
  const end = 1 + href.length;
  editor.commands.setTextSelection(4);
  assert.equal(imageInsertionPoint(editor.state), end);
  assert.equal(imageInsertionPoint(editor.state, 1), 1);
  assert.equal(imageInsertionPoint(editor.state, end), end);
  assert.equal(imageInsertionPoint(editor.state, end + 4), end + 4);
  editor.commands.setTextSelection({ from: 2, to: 7 });
  assert.deepEqual(imageInsertionPoint(editor.state), { from: 2, to: 7 });
  const dropAt = imageInsertionPoint(editor.state, 5);
  assert.equal(dropAt, end);
  editor.commands.insertContentAt(dropAt, { type: 'image', attrs: { src: '/storage/marca.png' } });
  const [url, image, space, caption] = editor.getJSON().content[0].content;
  assert.equal(url.text, href);
  assert.equal(url.marks[0].attrs.href, href);
  assert.equal(image.type, 'image');
  assert.equal(space.text, ' ');
  assert.equal(caption.text, 'Relatório');
  editor.destroy();
});

test('paste, file selection and drag use a single ordered, validated batch of images', async (t) => {
  const previous = globalThis.FileReader;
  t.after(() => {
    if (previous) globalThis.FileReader = previous;
    else delete globalThis.FileReader;
  });
  const readers = [];
  globalThis.FileReader = class { readAsDataURL(file) { this.result = file.name; readers.push(this); } };
  const first = { name: 'first.png', size: 48, type: 'image/png' };
  const second = { name: 'second.jpg', size: 5 * 1024 * 1024, type: 'image/jpeg' };
  for (const invalid of [{ size: 0 }, { size: second.size + 1 }, { type: 'text/plain' }]) {
    await assert.rejects(readDocumentImages([first, { ...second, ...invalid }]), /PNG ou JPEG/);
  }
  assert.equal(readers.length, 0);
  const batch = readDocumentImages([first, second]);
  readers[1].onload();
  readers[0].onload();
  assert.deepEqual((await batch).map(node => node.attrs.src), [first.name, second.name]);
  const aborted = readDocumentImages([second]);
  readers[2].onabort();
  await assert.rejects(aborted, /ler a imagem/);
  const source = readComponent('tiptap-textarea');
  assert.match(source, /if \(!event.clipboardData\?\.files.length\) return false/);
  assert.match(source, /if \(!event.dataTransfer\?\.files.length\) return false/);
  assert.match(source, /if \(target.state.doc !== doc\)/);
});

test('dialog text stays opaque, image cropping has a name and table headers are intentional', () => {
  for (const component of ['modal', 'confirm-dialog']) {
    const panel = readComponent(component).split('<TransitionChild').at(-1).split('<DialogPanel')[0]
    assert.doesNotMatch(panel, /opacity-0|scale-/)
    assert.match(panel, /motion-safe:translate-y-1/)
  }
  assert.match(readComponent('ImageNodeView'), /:image-label="props\.node\.attrs\.alt \|\| props\.node\.attrs\.title/)
  assert.match(readComponent('image-cropper-modal'), /role="img" :aria-label="`Pré-visualização do recorte · \$\{imageLabel\}`"[^>]*>\s*<Cropper[^>]*aria-hidden="true"/)
  const editor = readComponent('tiptap-textarea')
  assert.match(editor, /withHeaderRow = ref\(false\)/)
  assert.match(editor, /v-model="withHeaderRow"[\s\S]+insertTable\(\{ rows: 3, cols: 3, withHeaderRow \}/)
})

test('document tools fit the editor width and reserve room for links and crop controls', () => {
  const { descriptor } = parse(readComponent('tiptap-textarea'));
  const style = descriptor.styles.find(block => block.scoped);
  const { code, errors } = compileStyle({ filename: 'tiptap-textarea.vue', source: style.content, id: 'data-v-body', scoped: true });
  assert.deepEqual(errors, []);
  assert.match(code, /\.document-editor\[data-v-body\]\s*\{[^}]*container-type: inline-size/);
  assert.match(code, /\.document-editor > \.editor-tools\[data-v-body\]\s*\{[^}]*grid-template-columns: repeat\(12,/);
  assert.match(code, /@container[^{]+\{\s*\.document-editor > \.editor-tools\[data-v-body\]\s*\{[^}]*repeat\(6,/);
  assert.match(code, /@container[^{]+\{\s*\.document-editor > \.editor-tools\[data-v-body\]\s*\{[^}]*repeat\(4,/);
  assert.match(code, /\.tiptap a\s*\{[^}]*display: inline-block;[^}]*min-width: 24px;[^}]*min-height: 24px;[^}]*max-width: 100%/);
  assert.match(code, /\.tiptap :is\(a, button\)\s*\{[^}]*scroll-margin-top: var\(--tools-space\)/);
});

test('editor dialogs retain their title and content until the modal has left', () => {
  const editor = readComponent('tiptap-textarea');
  assert.match(editor, /:show="toolsOpen".*@close="toolsOpen = false"/);
  assert.match(editor, /<template #title>{{ dialog }}<\/template>/);
  assert.doesNotMatch(editor, /dialog(\.value)? = ''/);
  const [backdrop, panel] = readComponent('modal').split('<TransitionChild').slice(1);
  const leaveDuration = transition => Number(transition.match(/leave="[^"]*motion-safe:duration-(\d+)/)?.[1]);
  assert.ok(leaveDuration(backdrop) <= leaveDuration(panel), 'The panel must outlast the backdrop to keep its accessible name');
});

test('invalid links and chosen files stay in their dialog, while paste errors reach the editor', async () => {
  const source = readComponent('tiptap-textarea');
  const [canvas, modal] = source.split('<DialogModal');
  assert.match(canvas, /role="alert"[^>]*>{{ editorError }}<\/span>/);
  assert.doesNotMatch(canvas.split('<template>')[1], /dialogError/);
  assert.match(modal, /v-model="link"[^>]*:error="dialogError"/);
  assert.match(modal, /:aria-describedby="[^"]*fileErrorId[^"]*"/);
  assert.match(modal, /:id="fileErrorId"[^>]*role="alert"/);

  const dialogError = { value: '' };
  const editorError = { value: '' };
  const toolsOpen = { value: true };
  const script = source.match(/async function insertFiles[\s\S]*?\n}/)[0];
  const insert = new Function('editor', 'toolsOpen', 'dialogError', 'editorError', 'reading', 'readDocumentImages', 'imageInsertionPoint',
    script + '\nreturn insertFiles;')({ value: { state: {} } }, toolsOpen, dialogError, editorError, { value: false }, readDocumentImages, () => 0);
  await insert([{ type: 'text/plain', size: 4 }]);
  assert.match(dialogError.value, /PNG ou JPEG/);
  assert.equal(editorError.value, '');
  toolsOpen.value = false;
  await insert([{ type: 'text/plain', size: 4 }]);
  assert.match(editorError.value, /PNG ou JPEG/);
});

test('a plain link click sets the caret before the next key without intercepting modified clicks', () => {
  const body = readComponent('tiptap-textarea').match(/handleClick\([\s\S]*?\n    }/)?.[0];
  assert.ok(body);
  const selection = [];
  const editor = { value: { commands: { setTextSelection: pos => selection.push(pos) > 0 } } };
  const click = new Function('editor', 'return ({ ' + body + ' }).handleClick')(editor);
  const event = { button: 0, target: { closest: name => name === 'a' } };
  for (const changes of [{ button: 2 }, { shiftKey: true }, { ctrlKey: true }, { metaKey: true }, { altKey: true }, { target: { closest: () => null } }]) {
    assert.equal(click({}, 9, { ...event, ...changes }), false);
  }
  assert.equal(click({}, 9, event), true);
  assert.deepEqual(selection, [9]);
});
