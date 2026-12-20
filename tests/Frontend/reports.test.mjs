import assert from 'node:assert/strict'
import test from 'node:test'
import { changeText, figureColumns, grouped, headline, isNumeric, plainSeries, reportQuery, reportValue } from '../../resources/js/Support/reports.mjs'

const plain = text => text.replace(/[\u00a0\u202f]/g, ' ')

test('values read the same on screen and on paper', () => {
  assert.equal(plain(reportValue(1234, 'count')), '1 234')
  assert.equal(plain(reportValue(95.34, 'percent')), '95,3 %')
  assert.equal(plain(reportValue(6.5, 'days')), '6,5 d')
  assert.equal(plain(reportValue(480000, 'currency')), '480 000,00 AOA')
  assert.equal(reportValue('2026-12-05', 'date'), '05/12/2026')
  assert.equal(reportValue('<1'), '<1')
  for (const nothing of [null, undefined, '']) assert.equal(reportValue(nothing, 'count'), '—')
  assert.equal(reportValue(0, 'count'), '0')
})

test('large amounts are short in a cell and whole everywhere else', () => {
  assert.equal(plain(headline({ value: 16500000, format: 'currency' })), '16,5 M AOA')
  assert.equal(plain(headline({ value: 480000, format: 'currency' })), '480 000,00 AOA')
})

test('a change says how much and against what', () => {
  const figure = values => plain(changeText({ format: 'count', ...values }))
  assert.equal(figure({ value: 12, before: 9, change: 3 }), '+3 face a 9')
  assert.equal(figure({ value: 7, before: 9, change: -2 }), '−2 face a 9')
  assert.equal(figure({ value: 9, before: 9, change: 0 }), 'Igual ao período anterior')
  assert.equal(figure({ value: 8, before: 0, change: 8 }), '0 no período anterior')
  assert.equal(figure({ value: 8, before: null, change: null }), '')
  assert.equal(figure({ value: 90, before: 95.5, change: -5.5, format: 'percent' }), '−5,5 p.p. face a 95,5 %')
})

test('only series without a meaning of their own take a plain colour', () => {
  assert.deepEqual(plainSeries([{ name: 'a' }, { name: 'b' }, { name: 'c', tone: 'bad' }]), [{ name: 'a', slot: 0 }, { name: 'b', slot: 2 }, { name: 'c', tone: 'bad' }])
})

test('the address keeps a known period by its name', () => {
  assert.deepEqual(reportQuery({ preset: 'last_month', from: '2026-11-01', to: '2026-11-30' }), { period: 'last_month' })
  assert.deepEqual(reportQuery({ preset: null, from: '2026-11-03', to: '2026-11-30' }, 7), { from: '2026-11-03', to: '2026-11-30', customer_id: 7 })
})

test('lists are grouped in the order they come, and figures fill their rows', () => {
  assert.deepEqual(grouped([{ key: 'a', group: 'Um' }, { key: 'b', group: 'Dois' }, { key: 'c', group: 'Um' }]).map(group => [group.name, group.reports.map(report => report.key)]), [['Um', ['a', 'c']], ['Dois', ['b']]])
  assert.deepEqual([4, 5, 6, 8].map(figureColumns), [4, 5, 3, 4])
  assert.deepEqual(['count', 'text', 'date', 'trend'].map(isNumeric), [true, false, false, false])
})
