import { test } from 'node:test'
import assert from 'node:assert/strict'
import { certificateDraft, chainRows, decisionLabel, decisionTone, equipmentIdentity, focusCertificate, matchesStandard, pastedPoints, publishedSeries, priority, queues, referenceOptions, usageFor } from '../../resources/js/Support/calibrationTrace.mjs'

test('a standard can reuse inventory identification without erasing a manual code', () => {
  const before = { name: 'Balança', code: 'EQ-03', serial_number: 'A01', model: 'S7', brand: 'Alfa' }
  const fields = equipmentIdentity({}, before)
  assert.deepEqual(fields, { name: 'Balança', code: 'EQ-03', serial_number: 'A01', model: 'S7', manufacturer: 'Alfa' })
  const updated = equipmentIdentity({ ...fields, code: 'PAD-01' }, { ...before, name: 'Balança B', serial_number: 'A02' }, before)
  assert.equal(updated.name, 'Balança B')
  assert.equal(updated.serial_number, 'A02')
  assert.equal(Object.hasOwn(updated, 'code'), false)
})

test('renewal copies only physical marks and nominals, correction keeps the actual measurements', () => {
  const original = { coverage_factor: 2, drift: 0.0001, issuer: 'Emissor', calibrated_at: '2026-04-04', number: '34', values: [{ nominal: 0, mark: '*', value: -0.02, uncertainty: 0.025 }] }
  const fresh = certificateDraft(null, original)
  assert.deepEqual(fresh.values, [{ nominal: '0', mark: '*', value: '', uncertainty: '' }])
  for (const key of ['coverage_factor', 'number', 'issuer', 'drift', 'calibrated_at', 'due_at']) assert.equal(fresh[key], '')
  const edit = certificateDraft(original)
  assert.equal(edit.values[0].value, '-0,02')
  assert.equal(edit.values[0].uncertainty, '0,025')
  assert.equal(edit.drift, '0,0001')
  edit.values[0].mark = ''
  assert.equal(original.values[0].mark, '*')
})

test('an internal series transfers the published values, never the drift, and can be reset without sharing rows', () => {
  const group = { coverage_factor: 2.01, values: [{ nominal: 22.01, value: 22, uncertainty: 0.02 }] }
  const fields = publishedSeries(group)
  assert.deepEqual(fields, { coverage_factor: '2,01', values: [{ nominal: '22,01', value: '22', uncertainty: '0,02', mark: '' }] })
  fields.values.pop()
  assert.equal(publishedSeries(group).values.length, 1)
  assert.deepEqual(publishedSeries(null), { coverage_factor: '', values: [{ nominal: '', mark: '', value: '', uncertainty: '' }] })
})

test('paste retains marks, negative values and decimal commas and refuses partially invalid blocks', () => {
  assert.deepEqual(pastedPoints('0\tA\t-0,4\t0,1\r\n50\t49.5\t1e-5\n', true), [
    { nominal: '0', mark: 'A', value: '-0,4', uncertainty: '0,1' },
    { nominal: '50', mark: '', value: '49.5', uncertainty: '1e-5' },
  ])
  assert.throws(() => pastedPoints('1\t2\t0,1\n2\t\t0,2', false), /linha 2/)
  assert.throws(() => pastedPoints('1\tA\t2\t0,1', false))
  assert.throws(() => pastedPoints('1\t2\t0', true))
  assert.equal(pastedPoints('14,013', false), null)
})

test('a shared upstream reference is listed once with both paths and cycles cannot be selected', () => {
  const chain = [{ id: 4, code: 'D', parent_ids: [2, 3] }, { id: 2, code: 'B', parent_ids: [1] }, { id: 3, code: 'C', parent_ids: [1] }, { id: 1, code: 'A', standard_id: 51, parent_ids: [] }]
  const rows = chainRows(chain)
  assert.deepEqual(rows[3].usedBy, ['B', 'C'])
  assert.deepEqual(rows[0].parents.map(item => item.code), ['B', 'C'])
  const reference = { id: 2, name: 'Sonda', code: 'D', chain, certificate: { id: 4, number: 'LAB-4' } }
  assert.equal(referenceOptions([reference], 51).length, 0)
  assert.equal(referenceOptions([{ ...reference, discipline: 'mass' }], 80, 'temperature').length, 0)
  assert.equal(referenceOptions([{ ...reference, discipline: 'mass' }], 80, 'mass').length, 1)
  assert.equal(referenceOptions([{ ...reference, discipline: 'other' }], 80, 'mass').length, 1)
  assert.equal(referenceOptions([reference, { ...reference, problem: 'Suspenso' }])[0].value, 4)
})

test('queue prioritises open investigations and lets the reviewer open an older certificate', () => {
  const item = { name: 'Padrão térmico', code: 'T-1', discipline: 'temperature', days_left: 0, certificate: { id: 3 }, search_terms: { 7: 'EXT-91' }, alerts: [2], pending: [3], returned: [] }
  assert.equal(matchesStandard(item, 'termico ext-91', 'temperature'), true)
  assert.equal(matchesStandard(item, '', 'mass'), false)
  assert.equal(priority(item), 0)
  assert.equal(focusCertificate(item, 'all'), 2)
  assert.equal(focusCertificate(item, 'all', 'térmico EXT-91'), 7)
  assert.equal(focusCertificate(item, 'review'), 3)
  assert.equal(queues.due(item), true)
  assert.equal(queues.due({ ...item, days_left: null }), false)
})

test('exact usage includes past issues after the bench was reworked and excludes unrelated lots', () => {
  const usage = { children: [{ id: 2, roots: [1] }], jobs: [{ reference_id: 3, job_id: 10 }], issued: [{ id: 45, job_id: 10, reference_id: 2 }, { id: 45, job_id: 10, reference_id: 1 }], lots: [{ reference_id: 3 }], equipment: [{ reference_id: 2 }] }
  const rows = usageFor(usage, [{ id: 10 }, { id: 11 }], 1)
  assert.equal(rows.jobs[0].versions.length, 1)
  assert.equal(rows.jobs.length, 1)
  assert.equal(rows.equipment.length, 1)
  assert.equal(rows.lots.length, 0)
})

test('a suspended chain takes priority over an old approval without changing the technical decision', () => {
  const decisions = { approved: 'Aprovado', withdrawn: 'Retirado', returned: 'A corrigir' }
  const certificate = { decision: 'approved', blocked: true }
  assert.equal(decisionLabel(certificate, decisions), 'Cadeia suspensa')
  assert.equal(decisionTone(certificate), 'bad')
  assert.equal(decisionLabel({ ...certificate, issues: [{ verified_at: null }] }, decisions), 'Em investigação')
  assert.equal(decisionLabel({ ...certificate, decision: 'withdrawn' }, decisions), 'Retirado')
  assert.equal(decisionLabel({ ...certificate, decision: 'returned' }, decisions), 'A corrigir')
  certificate.blocked = false
  assert.equal(decisionLabel(certificate, decisions), 'Aprovado')
  assert.equal(decisionTone(certificate), 'ok')
})
