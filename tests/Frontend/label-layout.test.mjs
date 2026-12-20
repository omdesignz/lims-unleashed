import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { labelPaper, labelParts, labelTextBox, placeLabels } from '../../resources/js/Support/label-layout.mjs'
import { code128Symbols, labelIssues } from '../../resources/js/Support/label-codes.mjs'

const cases = name => JSON.parse(readFileSync(new URL(name, import.meta.url), 'utf8'))

// LabelStudioWorkflowTest solves the same cases in PHP, so the screen and the printer agree.
test('the text of a label never sits on its codes', () => {
  for (const { name, label, text } of cases('label-layout.json')) {
    assert.deepEqual(labelTextBox(label), text, name)
  }
})

test('labels fill the sheet after the positions already used', () => {
  for (const { name, sizes, settings, places } of cases('label-sheets.json')) {
    assert.deepEqual(placeLabels(sizes, labelPaper(sizes, settings)), places, name)
  }
})

test('a part moved by hand keeps its place and a cleared one returns to its corner', () => {
  const label = { width: 70, height: 40, has_qr_code: true, qr_code_size: 20 }
  assert.deepEqual(labelParts({ ...label, qr_code_position: { top: '0', left: '0' } }).qr, { left: 0, top: 0, width: 20, height: 20 })
  assert.deepEqual(labelParts({ ...label, qr_code_position: { top: '', left: null } }).qr, { left: 2, top: 2, width: 20, height: 20 })
})

test('a label warns about what would fail on paper', () => {
  const sound = { width: 70, height: 40, has_qr_code: true, qr_code_size: 20, qr_code_content: 'AM-0042' }
  assert.deepEqual(labelIssues(sound), [])
  assert.match(labelIssues({ ...sound, qr_code_size: 5 })[0], /^O código QR é pequeno de mais .* 7,5 mm\.$/)
  assert.match(labelIssues({ ...sound, qr_code_position: { top: 30, left: 60 } })[0], /sai para fora da etiqueta/)

  const barcode = { width: 70, height: 40, has_barcode: true, barcode_width: 40, barcode_height: 10, barcode_content: '{code}' }
  assert.deepEqual(labelIssues(barcode, { code: '26/12/0041' }), [])
  assert.match(labelIssues({ ...barcode, barcode_width: 20 }, { code: '26/12/0041' })[0], /estreito de mais/)
  assert.match(labelIssues(barcode, { code: 'Água' })[0], /não aceita acentos/)
  assert.deepEqual(labelIssues(barcode, {}), [], 'an unfilled placeholder is not a fault of the label')

  assert.match(labelIssues({ ...sound, ...barcode, barcode_position: { top: 5, left: 5 } }, { code: 'A1' })[0], /sobrepostos/)
  assert.deepEqual(code128Symbols('A1'), [104, 33, 17, 68, 106])
})
