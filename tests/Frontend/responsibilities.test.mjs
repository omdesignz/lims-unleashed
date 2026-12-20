import assert from 'node:assert/strict'
import test from 'node:test'
import { byArea, compareClauses, payload, rolesOf, shortName, toggleRole, workload } from '../../resources/js/Support/responsibilities.mjs'

const entry = { state: 'live', process_area: 'Ensaios', activity: 'Executar', clause: '7.5', responsible_user_id: 1, accountable_user_id: 2, deputy_user_id: 3, consulted_user_ids: [4], informed_user_ids: null }

test('a person can hold several roles in one activity', () => {
  assert.deepEqual(rolesOf({ ...entry, accountable_user_id: 1 }, 1), ['R', 'A'])
  assert.deepEqual(rolesOf(entry, 4), ['C'])
  assert.deepEqual(rolesOf(entry, 9), [])
})

test('giving a role moves it, taking it leaves it empty, and nobody is their own deputy', () => {
  assert.deepEqual(toggleRole(entry, 5, 'R'), { responsible_user_id: 5 })
  assert.deepEqual(toggleRole(entry, 1, 'R'), { responsible_user_id: null })
  assert.deepEqual(toggleRole(entry, 3, 'R'), { responsible_user_id: 3, deputy_user_id: null })
  assert.deepEqual(toggleRole(entry, 1, 'S'), { deputy_user_id: 1, responsible_user_id: null })
  assert.deepEqual(toggleRole(entry, 5, 'C'), { consulted_user_ids: [4, 5] })
  assert.deepEqual(toggleRole(entry, 4, 'C'), { consulted_user_ids: [] })
  assert.deepEqual(toggleRole(entry, 5, 'I'), { informed_user_ids: [5] })
})

test('the whole entry is sent, with empty lists where nothing was written', () => {
  assert.equal(payload(entry).activity, 'Executar')
  assert.deepEqual(payload(entry).informed_user_ids, [])
  assert.equal(payload({}).is_active, true)
  assert.equal(payload({ is_active: false }).is_active, false)
})

test('the load counts activities in force and shows who has no deputy', () => {
  const people = [{ id: 1, name: 'Ana' }, { id: 2, name: 'Rui' }]
  const [first, second] = workload([entry, { ...entry, deputy_user_id: null }, { ...entry, state: 'expired' }], people)
  assert.equal(first.name, 'Ana')
  assert.deepEqual([first.counts.R, first.alone.length, second.counts.A], [2, 1, 2])
})

test('areas are alphabetical and clauses follow the standard, not the alphabet', () => {
  const areas = byArea([{ ...entry, clause: '7.10', activity: 'B' }, { ...entry, clause: '7.9', activity: 'C' }, { ...entry, clause: null, activity: 'A' }, { ...entry, process_area: 'Compras' }])
  assert.deepEqual(areas.map(area => area.area), ['Compras', 'Ensaios'])
  assert.deepEqual(areas[1].rows.map(row => row.clause), ['7.9', '7.10', null])
  assert.ok(compareClauses('7.10', '7.9') > 0)
  assert.equal(shortName('Maria João Ferreira da Silva'), 'Maria Silva')
})
