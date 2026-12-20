import assert from 'node:assert/strict'
import { test } from 'node:test'
import { destinations, extensionOf, foldersToCreate, formatSize, identify, journey, nextStep, numberOf, outline, pathOf, standing, titleOf } from '../../resources/js/Support/documents.mjs'

const folders = [
  { id: 'a', name: 'Procedimentos', parent_id: null, level: 'admin' },
  { id: 'b', name: 'Química', parent_id: 'a', level: 'write' },
  { id: 'c', name: 'Metais', parent_id: 'b', level: 'write' },
  { id: 'd', name: 'Normas', parent_id: null, level: 'read' },
]

test('the number and the kind of a document are read from the name of its file', () => {
  assert.deepEqual(identify('PT-07 Determinação de chumbo.pdf'), { document_number: 'PT-07', document_type: 'Procedimento' })
  assert.deepEqual(identify('IT_012_Limpeza.docx'), { document_number: 'IT-012', document_type: 'Instrução de trabalho' })
  assert.deepEqual(identify('MOD-LAB-03.xlsx'), { document_number: 'MOD-LAB-03', document_type: 'Modelo' })
  assert.deepEqual(identify('Acta da reunião 12.pdf'), { document_number: '', document_type: '' })
  assert.deepEqual(identify('XX-9 outro.pdf'), { document_number: 'XX-9', document_type: '' })
  assert.deepEqual([titleOf('a.b.pdf'), extensionOf('a.b.pdf'), titleOf('Sem extensão'), extensionOf('v1.0 final do texto')], ['a.b', 'PDF', 'Sem extensão', ''])
  assert.deepEqual([numberOf({ name: 'PT-07 Chumbo.pdf', document_number: 'PT-07' }), numberOf({ name: 'Chumbo.pdf', document_number: 'PT-07' })], [null, 'PT-07'])
  assert.deepEqual([formatSize(0), formatSize(1500), formatSize(25_400_000), formatSize(null)], ['0 B', '1,5 KB', '25 MB', ''])
})

test('folders are read in order, closed ones hide what they hold', () => {
  assert.deepEqual(outline(folders).map(line => [line.id, line.depth]), [['a', 0], ['b', 1], ['c', 2], ['d', 0]])
  assert.deepEqual(outline(folders, new Set(['a'])).map(line => line.id), ['a', 'd'])
  assert.equal(pathOf(folders, 'c'), 'Procedimentos / Química / Metais')
})

test('a folder is never offered itself, what it holds, or a place this person cannot write to', () => {
  assert.deepEqual(destinations(folders).map(folder => folder.id), ['a', 'b', 'c'])
  assert.deepEqual(destinations(folders, 'b').map(folder => folder.id), ['a'])
})

test('folders brought with files are created parents first, once each', () => {
  assert.deepEqual(foldersToCreate([['x', 'y'], ['x'], ['x', 'y'], ['a', 'b', 'c'], []]), ['a', 'x', 'a/b', 'x/y', 'a/b/c'])
})

test('each person sees the next step that is theirs', () => {
  const draft = { state: 'draft', revision: 'R02', in_force: { revision_code: 'R01' } }
  const step = (document, can, extra = {}) => nextStep({ document, can, ...extra })
  assert.deepEqual(step(draft, { write: true, approve: true }).actions, ['submit', 'approve'])
  assert.deepEqual(step(draft, { write: true }).actions, ['submit'])
  assert.match(step(draft, { write: true }).text, /A R01 continua em vigor/)
  assert.equal(step(draft, {}), null)

  const review = { ...draft, state: 'in_review' }
  const tasks = [{ status: 'pending', mine: true, assignee: 'Ana' }]
  assert.deepEqual(step(review, {}, { tasks }).actions, ['sendBack', 'agree'])
  assert.deepEqual(step(review, { approve: true }, { tasks }).actions, ['sendBack', 'approve'])
  assert.deepEqual(step(review, { write: true }, { tasks: [{ status: 'pending', mine: false, assignee: 'Ana' }] }), { text: 'À espera da opinião de Ana. A R01 continua em vigor até lá.', actions: [] })

  const inForce = { state: 'effective', revision: 'R01', in_force: { revision_code: 'R01' }, review_due_at: '2020-01-01' }
  assert.deepEqual(step(inForce, {}, { reading: { asked: true, mine: null } }).actions, ['acknowledge'])
  assert.equal(step(inForce, {}, { reading: { asked: true, mine: '2026-01-01' } }), null)
  assert.deepEqual(step(inForce, { approve: true }).actions, ['revise', 'reviewed'])
  assert.deepEqual(step({ ...inForce, state: 'archived' }, { write: true }).actions, ['restore'])
})

test('the journey of a revision stops where the document is', () => {
  const versions = [{ working: true, creator: 'Ana', created_at: '2026-01-10' }]
  const states = state => journey({ state }, versions).map(step => step.state)
  assert.deepEqual(states('draft'), ['current', 'todo', 'todo', 'todo'])
  assert.deepEqual(states('approved'), ['done', 'done', 'current', 'todo'])
  assert.deepEqual(states('effective'), ['done', 'done', 'done', 'done'])
  assert.equal(journey({ state: 'obsolete' }, versions)[3].label, 'Obsoleto')
})

test('a revision says whether it may be used', () => {
  const approved = { approved_at: '2026-01-01', effective_at: '2026-02-01' }
  assert.equal(standing({ ...approved, in_force: true, working: true }, 'effective').text, 'em vigor')
  assert.equal(standing({ working: true }, 'draft').text, 'em preparação, ainda não pode ser usada')
  assert.equal(standing({ ...approved, working: true }, 'approved').text, 'aprovada, entra em vigor a 01/02/2026')
  assert.equal(standing({ ...approved, working: true }, 'obsolete').text, 'deixou de ser usada')
  assert.equal(standing(approved, 'effective').text, 'já substituída')
  assert.equal(standing({}, 'effective').text, 'nunca aprovada')
})
