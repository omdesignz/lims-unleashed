import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { uncertaintyText, deliveryStates, failing, historyText, limitsText, openRequirements, trendOf, unusual, verificationState } from '../../resources/js/Support/certificates.mjs'

const read = path => readFileSync(new URL(`../../resources/js/${path}`, import.meta.url), 'utf8')

test('limits read the way a person says them', () => {
  assert.equal(limitsText({ minimum: '6.5', maximum: '8.5' }), '6.5 a 8.5')
  assert.equal(limitsText({ minimum: null, maximum: '5' }), '≤ 5')
  assert.equal(limitsText({ minimum: '0', maximum: '' }), '≥ 0')
  assert.equal(limitsText({}), '')
})

test('earlier results say what is usual only when there are enough', () => {
  const before = ['1.0', '1.1', '<0.5'].map(value => ({ value, number: value.startsWith('<') ? null : Number(value) }))
  assert.equal(historyText(null), 'Sem anteriores')
  assert.equal(historyText({ previous: before.slice(0, 1) }), 'Anterior: 1.0')
  assert.equal(historyText({ previous: before }), 'Anteriores: 1.0; 1.1; <0.5')
  assert.equal(historyText({ previous: before, usual: { low: 0.55512, high: 1.4448 } }), 'Habitual: 0,555 a 1,44')
  assert.equal(historyText({ previous: before, usual: { low: 0, high: 0 } }), 'Sempre 0')
  assert.deepEqual(trendOf({ value: '1,2', history: { previous: before } }), [1, 1.1, 1.2])
  assert.deepEqual(trendOf({ value: 'Ausente', history: { previous: before } }), [])
  assert.deepEqual(trendOf({ value: null, history: { previous: before } }), [])
})

test('what needs a look is counted from the results and the missing points come first', () => {
  const results = [{ id: 1, conforms: false, history: { unusual: true } }, { id: 2, conforms: null, history: null }]
  assert.deepEqual([unusual(results).length, failing(results).length, unusual(null).length], [1, 1, 0])
  const points = [{ label: 'a', state: 'advice', place: 'sample' }, { label: 'b', state: 'ok', place: null }, { label: 'c', state: 'missing', place: 'results' }, { label: 'signature', state: 'advice', place: null }]
  assert.deepEqual(openRequirements(points).map(one => one.label), ['c', 'a'])
})

test('whoever scans a report learns whether their copy still counts', () => {
  assert.equal(verificationState(null).tone, 'bad')
  assert.equal(verificationState({ withdrawn: true, revision: 2 }).chip, 'Retirado')
  assert.match(verificationState({ revision: 2, revised_at: '2026-11-03' }).text, /revisão 2/)
  assert.equal(verificationState({ revision: 0 }).tone, 'ok')
  for (const status of ['queued', 'sending', 'sent', 'failed', 'uncertain']) assert.ok(deliveryStates[status], status)
})

test('both public pages share one layout and the validator sees what stands out before signing', () => {
  for (const page of ['QualityCertificate', 'CalibrationCertificate']) assert.match(read(`Pages/Public/${page}.vue`), /<VerificationPage/)
  const modal = read('Pages/QualityCertificates/validation-modal.vue')
  assert.ok(modal.indexOf('Veja antes de assinar') < modal.indexOf('DocumentValidationSignature title'))
})

test('certificate review and signing show the stored edition and full coverage factor with each result', () => {
  const result = { uncertainty: '0.50', uncertainty_reference: 'OI-0211', uncertainty_version: 3, coverage_factor: '2.0254' }
  assert.deepEqual(uncertaintyText(result), { amount: '± 0.50', detail: 'OI-0211 · v3 · k = 2,0254' })
  assert.equal(uncertaintyText({ ...result, value: '10,1' }).amount, '± 0,50')
  assert.deepEqual(uncertaintyText({ ...result, uncertainty: null }), { amount: '', detail: '' })
  assert.deepEqual(uncertaintyText({ uncertainty: 0, coverage_factor: '2.00' }), { amount: '± 0', detail: 'k = 2' })
  assert.deepEqual(uncertaintyText({ uncertainty: '± 0,1' }), { amount: '± 0,1', detail: '' })
  for (const screen of ['Components/certificates/CertificateResults.vue', 'Pages/QualityCertificates/validation-modal.vue']) {
    assert.match(read(screen), /<CertificateResultValue :result="result"/)
  }
})
