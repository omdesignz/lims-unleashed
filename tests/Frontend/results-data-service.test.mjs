import assert from 'node:assert/strict'
import test from 'node:test'
import { ResultsDataService } from '../../resources/js/Services/ResultsDataService.js'

test('normalizes qualitative result options from parameter metadata', () => {
  const result = ResultsDataService.normalizeResults([
    {
      parameter_id: {
        value: 10,
        code: 'SAL',
        result_is_qualitative: true,
      },
    },
  ])[0]

  assert.equal(ResultsDataService.isQualitativeResult(result), true)
  assert.deepEqual(ResultsDataService.getQualitativeOptions(result), ['Presença', 'Ausência'])
})

test('formats numeric result values in scientific notation without mutating raw values', () => {
  const result = {
    inserted_value: '0.000012',
    decimal_places: 2,
    extra_data: {
      display_format: 'scientific',
    },
  }

  assert.equal(ResultsDataService.formatResultValue(result.inserted_value, result), '1.20 × 10^-5')
  assert.equal(result.inserted_value, '0.000012')
})

test('keeps non-numeric qualitative values unchanged under scientific display mode', () => {
  const result = {
    inserted_value: 'Presença',
    result_is_qualitative: true,
    display_format: 'scientific',
  }

  assert.equal(ResultsDataService.getDisplayFormat(result), 'standard')
  assert.equal(ResultsDataService.formatResultValue(result.inserted_value, result), 'Presença')

  ResultsDataService.setDisplayFormat(result, 'scientific')

  assert.equal(result.display_format, 'standard')
  assert.equal(result.extra_data.display_format, 'standard')
})

test('treats zero as a valid result value', () => {
  const result = {
    inserted_value: 0,
    decimal_places: 2,
    display_format: 'scientific',
  }

  assert.equal(ResultsDataService.hasResultValue(result.inserted_value), true)
  assert.equal(ResultsDataService.formatResultValue(result.inserted_value, result), '0.00 × 10^0')
})

test('individual results with no database id keep their parameter, unit and selected budget on the correct row', () => {
  const rows = [15, 16].map(value => ({ result_id: null, inserted_value: null, parameter_id: { value, code: 'P' + value }, unit_id: { value: 7, label: 'mm' } }))
  const merged = ResultsDataService.mergeIndividualResult(rows, {
    result_id: null, parameter_id: 16, unit_id: 7, inserted_value: 0, uncertainty_budget_id: 92, uncertainty_revision: 'approved',
  })
  assert.equal(merged.length, 2)
  assert.equal(merged[0].uncertainty_budget_id, undefined)
  assert.equal(merged[1].parameter_id.code, 'P16')
  assert.equal(merged[1].unit_id.label, 'mm')
  assert.equal(merged[1].inserted_value, 0)
  assert.equal(merged[1].uncertainty_budget_id, 92)
  assert.equal(merged[1].uncertainty_revision, 'approved')
})

test('calculated zero and its chosen absolute uncertainty survive all three result stages', () => {
  const rows = [{ requires_calculation: true, parameter_id: { value: 1, code: 'A' } }]
  const fields = { uncertainty_value: '0.10', uncertainty_revision: 'version', uncertainty_budget_id: 3, uncertainty_coverage_factor: 2.025 }
  const calculation = { results: { A: 0, A_min_ref_value: 0, A_max_ref_value: 0, A_uncertainty_fields: fields, A_uncertainty_value: '0.10' }, overrides: {}, metadata: {} }
  for (const [action, field] of [['analyze', 'inserted_value'], ['verify', 'verified_value'], ['approve', 'approved_value']]) {
    const [row] = ResultsDataService.mergeCalculationResults(rows, calculation, action)
    assert.equal(row[field], 0)
    assert.equal(row.min_ref_value, 0)
    assert.equal(row.max_ref_value, 0)
    for (const [key, value] of Object.entries(fields)) assert.equal(row[key], value)
  }
})

test('a decimal comma keeps the full value displayed with its uncertainty', () => {
  assert.equal(ResultsDataService.normalizeNumericValue('9,90'), 9.9)
  assert.equal(ResultsDataService.normalizeNumericValue('9,90 mm'), null)
  assert.equal(ResultsDataService.normalizeNumericValue('−0,1'), -0.1)
})
