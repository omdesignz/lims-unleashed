import assert from 'node:assert/strict'
import { test } from 'node:test'
import { describeMovement, followUpNote, lineSummary, proposalDeadline, proposalState } from '../../resources/js/Support/proposals.mjs'

const now = new Date('2026-12-16T09:00:00+01:00')
const plain = text => text.replace(/[\u00a0\u202f]/g, ' ')

test('a proposal past its validity reads as expired whatever its record says', () => {
  const proposal = { status: 'SENT', status_badge: { text: 'Enviada' } }
  assert.deepEqual(proposalState(proposal), { label: 'Enviada', tone: 'run' })
  assert.deepEqual(proposalState({ ...proposal, is_expired: true }), { label: 'Expirada', tone: 'bad' })
  assert.deepEqual(proposalState({ status: 'UNKNOWN' }), { label: 'UNKNOWN', tone: 'neutral' })
})

test('the follow-up note counts whole calendar days since the proposal last moved', () => {
  const note = (signal, stage_at, days_until_expiry) => followUpNote({ signal, stage_at, days_until_expiry }, now)
  assert.equal(note('unsent', '2026-12-13T23:30:00+01:00'), 'Por enviar há 3 dias')
  assert.equal(note('unopened', '2026-12-11T08:00:00+01:00'), 'Sem resposta nem consulta há 5 dias')
  assert.equal(note('undecided', '2026-12-10T08:00:00+01:00'), 'Vista, sem decisão há 6 dias')
  assert.equal(note('expiring', null, 0), 'Expira hoje')
  assert.equal(note('expiring', null, 1), 'Expira em 1 dia')
  assert.equal(note(null), '')
  assert.equal(now.getTime(), new Date('2026-12-16T09:00:00+01:00').getTime(), 'the clock it was given is left alone')
})

test('the date shown on a proposal is the one that matters in its stage', () => {
  assert.equal(proposalDeadline({ status: 'ACCEPTED', stage_at: '2026-12-01T10:00:00+01:00', expiry_date: '2026-12-20' }), 'Aceite a 01/12/2026')
  assert.equal(proposalDeadline({ status: 'REJECTED', stage_at: '2026-12-02T10:00:00+01:00' }), 'Rejeitada a 02/12/2026')
  assert.equal(proposalDeadline({ status: 'SENT', expiry_date: '2026-12-20' }), 'Válida até 20/12/2026')
  assert.equal(proposalDeadline({ status: 'SENT', is_expired: true, expiry_date: '2026-12-10' }), 'Expirou a 10/12/2026')
  assert.equal(proposalDeadline({ status: 'PENDING' }), 'Sem validade definida')
})

test('the history names who acted: the customer, a member of staff or the system', () => {
  const viewed = describeMovement({ id: 1, event: 'viewed_by_client', properties: { client_ip: '192.0.2.1' } }, 'Refinaria')
  assert.equal(viewed.title, 'Aberta pelo cliente')
  assert.equal(viewed.actor, 'Refinaria · IP 192.0.2.1')
  assert.equal(describeMovement({ id: 2, event: 'accepted', properties: {} }).actor, 'Cliente')
  assert.equal(describeMovement({ id: 3, event: 'sent', causer: { name: 'Marta' } }, 'Refinaria').actor, 'Marta')
  assert.equal(describeMovement({ id: 4, event: 'unknown', description: 'Outro registo' }).title, 'Outro registo')
})

test('a revision shows only the values that changed', () => {
  const { changes, reason } = describeMovement({ id: 1, event: 'revised', properties: {
    reason: 'Menos amostras', old_values: { total: '1000.00', items_count: 3 }, new_values: { total: 800, items_count: 3 },
  } })
  assert.equal(reason, 'Menos amostras')
  assert.deepEqual(changes.map(({ label, from, to }) => [label, plain(from), plain(to)]), [['Total', '1 000,00 Kz', '800,00 Kz']])
})

test('a collapsed line says quantity, unit and price', () => {
  assert.equal(plain(lineSummary({ qty: 4, unit_price: 265000 }, 'amostra')), '4 amostra × 265 000,00 Kz')
  assert.equal(plain(lineSummary({ qty: '', unit_price: '' })), '0 × —')
})
