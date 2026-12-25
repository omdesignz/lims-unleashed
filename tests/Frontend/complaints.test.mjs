import { test } from 'node:test'
import assert from 'node:assert/strict'
import { complaintFileError, complaintFileHint, complaintJourney, complaintNext, portalComplaintState } from '../../resources/js/Support/complaints.mjs'

test('the customer sees what to do, including after a disputed or accepted answer', () => {
  const review = { status: 'in_review', in_approval: true, reviewer: 'Gestor', response: 'Rascunho' }
  assert.equal(portalComplaintState(review).label, 'Em investigação')
  assert.equal(portalComplaintState({ ...review, awaiting_customer: true }).label, 'Aguarda a sua resposta')
  assert.equal(portalComplaintState({ ...review, feedback: 'disputed' }).label, 'Em nova análise')
  assert.equal(portalComplaintState({ status: 'resolved' }).label, 'Resposta para confirmar')
  assert.equal(portalComplaintState({ status: 'resolved', feedback: 'accepted' }).label, 'Resposta aceite')
  assert.equal(portalComplaintState({ status: 'closed', feedback: 'accepted' }).label, 'Encerrada')
})

test('the next staff step follows acknowledgement, reassignment, review and customer feedback', () => {
  const review = { status: 'in_review', assigned_to_id: 8, response_due_on: '2026-12-29' }
  const action = (item, dependencies = {}) => complaintNext(item, dependencies).action
  assert.equal(action({ status: 'open' }), 'acknowledge')
  assert.equal(action({ ...review, response_due_on: null }), 'assign')
  assert.equal(action({ ...review, awaiting_customer: true }), 'resume')
  assert.equal(action(review), 'draft')
  assert.equal(action({ ...review, in_approval: true }), 'approve')
  assert.equal(action({ status: 'resolved' }), 'follow_up')
  assert.equal(action({ status: 'resolved', feedback: 'accepted' }, { ready: false }), 'links')
  assert.equal(action({ status: 'resolved', feedback: 'accepted' }, { ready: true }), 'close')
  assert.match(complaintNext({ status: 'closed' }, { outdated: true }).title, /Rever/)
})

test('an unavailable portal account blocks publishing while preserving internal investigation and links', () => {
  for (const item of [{ status: 'open' }, { status: 'in_review', in_approval: true }, { status: 'resolved' }, { status: 'closed' }]) {
    assert.equal(complaintNext(item, {}, true).action, null)
  }
  assert.equal(complaintNext({ status: 'in_review', assigned_to_id: 7, response_due_on: '2026-12-29' }, {}, true).action, 'draft')
  assert.equal(complaintNext({ status: 'resolved', feedback: 'accepted' }, { ready: false }, true).action, 'links')
  assert.equal(complaintNext({ status: 'resolved', feedback: 'accepted' }, { ready: true }, true).action, null)
})

test('the currently published cycle owns the signature after reopening', () => {
  const entries = [{ status: 'resolved', from: 'resolved', actor: 'Contacto' }, { status: 'resolved', from: 'in_review', actor: 'Revisor' }, { status: 'resolved', from: 'in_review', actor: 'Anterior' }]
  const journey = complaintJourney({ status: 'resolved' }, entries, x => x)
  assert.equal(journey[2].title, 'Revisor')
  assert.equal(complaintJourney({ status: 'in_review' }, entries, x => x)[2].title, undefined)
})

test('attachments give immediate feedback on file format, size and count', () => {
  const valid = { name: 'Comprovativo.PDF', size: 10 * 1024 * 1024 }
  assert.equal(complaintFileError([valid]), '')
  assert.match(complaintFileError(Array(6).fill(valid)), /5 ficheiros/)
  assert.match(complaintFileError([{ ...valid, size: valid.size + 1 }]), /10 MB/)
  assert.match(complaintFileError([{ ...valid, name: 'a.pdf.exe' }]), /PDF/)
})

test('the total server request size can be smaller than five individually valid files', () => {
  const mb = 1024 * 1024
  const limits = { count: 5, bytes: 10 * mb, total: 24.75 * mb }
  const file = { name: 'relatorio.pdf', size: 9 * mb }
  assert.equal(complaintFileError([file, file], limits), '')
  assert.match(complaintFileHint(limits), /24,75 MB no total/)
  assert.match(complaintFileError([file, file, file], limits), /limite total de 24,75 MB/)
  assert.match(complaintFileError([file], { ...limits, bytes: 2 * mb }), /2 MB/)
  assert.equal(complaintFileHint({ ...limits, total: 50 * mb }), 'Até 5 ficheiros de 10 MB cada')
})
