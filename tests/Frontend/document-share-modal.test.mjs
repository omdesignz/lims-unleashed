import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'

const source = readFileSync(new URL('../../resources/js/Components/documents/DocumentShareModal.vue', import.meta.url), 'utf8')

test('a refused address is reported wherever it sits in the list', () => {
  const addressError = new Function('form', `${source.match(/function addressError\(field\) \{[\s\S]*?\n\}/)[0]}\nreturn addressError`)

  assert.equal(addressError({ errors: { 'cc.1': 'Endereço inválido.' } })('cc'), 'Endereço inválido.')
  assert.equal(addressError({ errors: { 'recipients.3': 'Endereço inválido.' } })('recipients'), 'Endereço inválido.')
  assert.equal(addressError({ errors: { recipients: 'Indique um destinatário.' } })('recipients'), 'Indique um destinatário.')
  assert.equal(addressError({ errors: { 'cc.1': 'Endereço inválido.' } })('recipients'), undefined)
  for (const field of ['recipients', 'cc']) {
    assert.match(source, new RegExp(`:error="addressError\\('${field}'\\)"`))
  }
})
