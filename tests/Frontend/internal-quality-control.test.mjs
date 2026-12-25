import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { compileScript, compileStyle, compileTemplate, parse } from '@vue/compiler-sfc'
import { decisionOptions, disposition, missingByProfile, progressSteps, resultTotal } from '../../resources/js/Support/internalQualityControl.mjs'

test('insertion, verification and approval stay distinct and no results never means completed', () => {
  assert.ok(progressSteps({ results: 0 }).every(step => !step.complete && step.percent === 0))
  const steps = progressSteps({ results: 4, inserted: 4, verified: 2, approved: 1 })
  assert.deepEqual(steps.map(step => step.percent), [100, 50, 25])
  assert.deepEqual(steps.map(step => step.complete), [true, false, false])
})

test('the issued scope counts missing parameters for each profile even before any results exist', () => {
  assert.ok(progressSteps({ expected: 4, missing: 4, results: 0 }).every(step => step.total === 4 && !step.complete))
  assert.equal(resultTotal({ expected: 2, results: 2, missing: 1 }), 3)
  assert.equal(resultTotal({ results: 4 }), 4)
  assert.deepEqual(missingByProfile([
    { profile: 'A', parameter: 'pH' }, { profile: 'B', parameter: 'pH' }, { profile: 'A', parameter: 'Cor' },
  ]), [{ profile: 'A', parameters: ['pH', 'Cor'] }, { profile: 'B', parameters: ['pH'] }])
})

test('actions reflect the server gate and do not silently lift a quarantine', () => {
  const enabled = gate => decisionOptions({ can_change: true, ...gate }).filter(item => !item.disabled).map(item => item.value)
  assert.deepEqual(enabled({ can_change: false }), [])
  assert.ok(!enabled({}).includes('released'))
  assert.ok(enabled({ allowed_decisions: ['released'] }).includes('released'))
  const hold = { current_decision: { decision: 'quarantined' }, allowed_decisions: ['review_completed', 'investigation_required', 'rejected'] }
  assert.ok(enabled(hold).includes('review_completed'))
  assert.ok(!enabled(hold).includes('trend_recorded'))
  assert.ok(!enabled(hold).includes('released'))
  assert.deepEqual(enabled({ current_decision: { decision: 'rejected' }, allowed_decisions: ['investigation_required'] }), ['investigation_required'])
  assert.deepEqual(enabled({ ...hold, allowed_decisions: ['released', 'trend_recorded'] }), ['released', 'trend_recorded'])
  assert.deepEqual(enabled({ allowed_decisions: ['unknown'] }), [])
})

test('inactive lots take precedence over a historical release in the queue', () => {
  assert.equal(disposition({ decision: 'released' }).tone, 'ok')
  assert.deepEqual(disposition({ decision: 'review_due' }), { tone: 'bad', label: 'Reavaliação pendente' })
  assert.equal(disposition({ decision: 'released', status: 'CANCELADO' }).label, 'Cancelada')
  assert.equal(disposition({ decision: 'released', retention_status: 'discarded' }).label, 'Descartada')
  assert.equal(disposition({}).label, 'Por decidir')
})

for (const path of ['Pages/VAPSamples/InternalQualityControl', 'Components/InternalQualityReview', 'Pages/VAPSamples/Show', 'Pages/ControlCharts/Index', 'Pages/ControlCharts/Show', 'Components/control-charts/PointReview', 'Components/control-charts/RunSheet', 'Components/control-charts/LimitsDialog', 'Components/control-charts/ControlChartForm', 'Components/control-charts/ControlPlot']) {
  test(path + ' compiles as a single Vue page or component', () => {
    const filename = path + '.vue'
    const source = readFileSync(new URL('../../resources/js/' + filename, import.meta.url), 'utf8')
    const { descriptor, errors } = parse(source, { filename })
    assert.deepEqual(errors, [])
    const id = 'qc'
    const { bindings } = compileScript(descriptor, { id })
    const template = compileTemplate({ id, filename, source: descriptor.template.content, compilerOptions: { bindingMetadata: bindings } })
    assert.deepEqual(template.errors, [])
    for (const style of descriptor.styles) assert.deepEqual(compileStyle({ id, filename, source: style.content, scoped: style.scoped }).errors, [])
  })
}
