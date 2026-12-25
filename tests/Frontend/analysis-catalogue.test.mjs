import { test } from 'node:test'
import assert from 'node:assert/strict'
import { catalogueFilters, countedPrice, fillMissingClassifications, matrixSelectionIssue, missingFields, parameterOption, profileWindow, rangeInvalid } from '../../resources/js/Support/catalogue.mjs'
import { createProfileParameterFromRecord } from '../../resources/js/Components/profiles/profileFormData.js'
import { createParameterDataFromRecord } from '../../resources/js/Components/parameters/parameterFormData.js'

const parameter = { id: 9, name: 'Turvação', code: 'TU', price: '42.50', active: true }
const row = { parameter_id: parameterOption(parameter), price: parameter.price, unit_id: { value: 1 }, category_id: { value: 2 }, min_ref_value: 0 }

test('the live sum excludes missing, inactive and explicitly unpriced parameters including persisted zero flags', () => {
  const rows = [
    row, { ...row, parameter_id: null }, { ...row, parameter_id: { value: 23, active: false } },
    ...[false, 0, '0', 1, null].map(count => createProfileParameterFromRecord({ ...row, count })),
  ]
  assert.equal(countedPrice(rows), 127.5)
  assert.equal(row.parameter_id.label, 'TU · Turvação')
  assert.deepEqual(missingFields(row), [])
  assert.deepEqual(missingFields({}), ['parâmetro activo', 'unidade', 'categoria', 'limite mínimo'])
})

test('reuse fills only missing units and categories without copying methods, limits or accreditation', () => {
  const first = { ...row, accredited: true, protocol_id: { value: 4 } }
  const second = { unit_id: { value: 8 }, min_ref_value: -2, accredited: false }
  const third = { category_id: { value: 5 }, unit_id: null }
  fillMissingClassifications([first, second, third])
  assert.deepEqual(second, { unit_id: { value: 8 }, category_id: { value: 2 }, min_ref_value: -2, accredited: false })
  assert.deepEqual(third, { category_id: { value: 5 }, unit_id: { value: 1 } })
  assert.notEqual(third.unit_id, first.unit_id)
  assert.notEqual(second.category_id, first.category_id)
  const blank = {}
  fillMissingClassifications([{ unit_id: { value: 7 } }, blank])
  assert.deepEqual(blank, {})
})

test('matrix selection needs live profiles, active parameters and one common department', () => {
  const profile = { active_parameters_count: 2, category_id: { department_id: 3, department: 'Química' } }
  assert.equal(matrixSelectionIssue([profile, { ...profile }]), '')
  for (const change of [{ active_parameters_count: 0 }, { deleted: true }, { category_id: null }]) {
    assert.match(matrixSelectionIssue([{ ...profile, ...change }]), /activos/)
  }
  assert.match(matrixSelectionIssue([profile, { ...profile, category_id: { department_id: 8, department: 'Física' } }]), /mesmo departamento/)
  assert.deepEqual(catalogueFilters('profiles').map(option => option.id), [null, 'unlinked', 'incomplete', 'trashed'])
  assert.deepEqual(catalogueFilters('parameters').map(option => option.id), [null, 'unlinked', 'inactive', 'trashed'])
})

test('parameter editing preserves zero precision, usage counts and expression operands', () => {
  const info = createParameterDataFromRecord({ decimal_places: 0, profiles_count: '3', calculation_parameters: '["x", " y ", ""]' })
  assert.equal(info.decimal_places, 0)
  assert.equal(info.profiles_count, 3)
  assert.deepEqual(info.calculation_parameters, ['x', 'y'])
  assert.equal(createParameterDataFromRecord({ decimal_places: null }).decimal_places, 4)
})

test('large profiles can jump to incomplete rows and keep the original parameter identity after removal', () => {
  const parameters = Array.from({ length: 14 }, (_, index) => ({
    ...row, parameter_id: { value: index + 10, label: 'Ensaio ' + index },
  }))
  parameters[1].category_id = null
  parameters[12].max_ref_value = -1
  const start = profileWindow(parameters, null)
  assert.equal(start.rows.length, 5)
  assert.equal(start.next.index, 5)
  assert.equal(start.nextPending.index, 1)
  assert.equal(start.pending, 2)
  assert.equal(profileWindow(parameters, 11).nextPending.index, 12)
  const last = profileWindow(parameters, 22)
  assert.equal(last.first, 11)
  assert.equal(last.previous.index, 5)
  assert.equal(last.last, 14)
  assert.equal(last.nextPending.index, 1)
  assert.equal(last.options[12].optionDetail, 'Por configurar')
  last.rows[2].parameter.max_ref_value = 0
  assert.equal(rangeInvalid(parameters[12]), false)
  parameters.splice(1, 1)
  const kept = profileWindow(parameters, 22)
  assert.equal(kept.rows[1].parameter.parameter_id.value, 22)
  assert.equal(kept.pending, 0)
  assert.equal(kept.nextPending, undefined)
  assert.equal(profileWindow([], null).rows.length, 0)
})
