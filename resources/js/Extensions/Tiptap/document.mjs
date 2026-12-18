import { Extension, getMarkRange } from '@tiptap/core'
import CharacterCount from '@tiptap/extension-character-count'
import Highlight from '@tiptap/extension-highlight'
import Image from '@tiptap/extension-image'
import Placeholder from '@tiptap/extension-placeholder'
import Subscript from '@tiptap/extension-subscript'
import Superscript from '@tiptap/extension-superscript'
import { TableKit } from '@tiptap/extension-table'
import TextAlign from '@tiptap/extension-text-align'
import { Color, FontFamily, TextStyle } from '@tiptap/extension-text-style'
import { closeHistory } from '@tiptap/pm/history'
import StarterKit from '@tiptap/starter-kit'

export const spacingOptions = {
  'leading-none': 'Simples',
  'leading-tight': 'Compacto',
  'leading-snug': 'Reduzido',
  'leading-normal': 'Normal',
  'leading-relaxed': 'Amplo',
  'leading-loose': 'Duplo',
}

// Preserve the paragraph classes used by previously saved reports.
const LineHeight = Extension.create({
  name: 'lineHeight',
  addGlobalAttributes() {
    return [{
      types: ['paragraph', 'heading', 'orderedList', 'bulletList'],
      attributes: {
        lineHeight: {
          default: null,
          renderHTML: attrs => attrs.lineHeight ? { class: attrs.lineHeight } : {},
          parseHTML: element => [...element.classList].find(key => Object.hasOwn(spacingOptions, key)) ?? null,
        },
      },
    }]
  },
})

export function documentExtensions(renderImage) {
  return [
    StarterKit.configure({
      trailingNode: false,
      link: {
        openOnClick: false,
        protocols: ['ftp', 'mailto'],
        HTMLAttributes: { class: 'underline' },
      },
    }),
    Image.extend({
      addAttributes() {
        return { ...this.parent(), id: { default: null }, fileName: { default: null } }
      },
      addNodeView: () => renderImage,
    }).configure({ inline: true, allowBase64: true }),
    TextAlign.configure({ types: ['heading', 'paragraph'] }),
    TableKit.configure({ table: { resizable: true, HTMLAttributes: { class: 'table-auto border-collapse' } } }),
    Highlight.configure({ multicolor: true }),
    Subscript, Superscript, Color, TextStyle, FontFamily, LineHeight,
    Placeholder.configure({ placeholder: 'Escreva o conteúdo do documento…' }),
    CharacterCount,
  ]
}

// Toolbar edits and image batches must not merge with preceding typing in the undo stack.
export function documentChange(editor) {
  return editor.chain().command(({ tr }) => {
    closeHistory(tr)
    return true
  })
}

// A tap inside a visible URL should not leave two broken fragments around the image.
export function imageInsertionPoint({ doc, selection, schema }, dropPosition) {
  if (dropPosition == null && !selection.empty) return { from: selection.from, to: selection.to }

  const point = dropPosition ?? selection.from
  const cursor = doc.resolve(point)
  const link = schema.marks.link.isInSet(cursor.marks())
  if (!link) return point

  const range = getMarkRange(cursor, link.type, link.attrs)
  if (!range || point === range.from || point === range.to) return point
  return doc.textBetween(range.from, range.to) === link.attrs.href ? range.to : point
}

// The same ordered batch is used for file selection, paste and drop.
export function readDocumentImages(files) {
  const batch = Array.from(files)
  if (batch.some(file => !['image/png', 'image/jpeg'].includes(file.type) || !file.size || file.size > 5 * 1024 * 1024)) {
    return Promise.reject(new Error('Escolha imagens PNG ou JPEG até 5 MB cada.'))
  }

  return Promise.all(batch.map(file => new Promise((resolve, reject) => {
    const reader = new FileReader()
    reader.onerror = reader.onabort = () => reject(new Error('Não foi possível ler a imagem.'))
    reader.onload = () => resolve({ type: 'image', attrs: { src: reader.result, fileName: file.name, alt: file.name } })
    reader.readAsDataURL(file)
  })))
}
