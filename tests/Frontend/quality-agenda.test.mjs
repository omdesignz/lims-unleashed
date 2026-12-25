import { readFileSync } from 'node:fs'
import test from 'node:test'
import assert from 'node:assert/strict'
import { agendaRows, systemMap, tools } from '../../resources/js/Support/qualityAgenda.mjs'

const today = '2026-12-19'
const qualification = { id: 4, capability: 'Operar o ICP-MS', user: { id: 9, name: 'Ana' }, authorized_until: '2026-12-30', days_until_expiry: 11, follow_up_state: 'overdue', follow_up_due_at: '2026-12-01', renewal_readiness: 'training_pending' }

test('what is late comes first, then what has no date, then what is coming', () => {
  const rows = agendaRows({ today, agenda: [
    { tool: 'audits', title: 'Futura', note: '', due: '2027-01-04', url: '/a/1' },
    { tool: 'risks', title: 'Sem data', note: '', due: null, url: '/r/1' },
    { tool: 'validations', title: 'Hoje', note: '', due: '2026-12-19', url: '/v/1' },
    { tool: 'objectives', title: 'Atrasada', note: '', due: '2026-12-18', url: '/o/1' },
  ] })
  assert.deepEqual(rows.map(row => [row.title, row.state]), [['Atrasada', 'late'], ['Sem data', 'undated'], ['Hoje', 'coming'], ['Futura', 'coming']])
})

test('inventory follow-up distinguishes expired lots from undated holds and preserves the exact warehouse lot link', () => {
  const rows = agendaRows({ today, agenda: [
    { tool: 'inventory', title: 'Material', note: 'Quarentena', due: null, url: '/vap-inventory/lots/12' },
    { tool: 'inventory', title: 'Material', note: 'Vencido', due: '2026-12-18', url: '/vap-inventory/lots/14' },
  ] })
  assert.equal(tools.inventory, 'Lotes e validade')
  assert.deepEqual(rows.map(row => [row.state, row.url]), [['late', '/vap-inventory/lots/14'], ['undated', '/vap-inventory/lots/12']])
})

test('one competence is one matter and its note explains the date shown', () => {
  const [row, ...others] = agendaRows({ today, qualifications: [qualification, { ...qualification }] })
  assert.equal(others.length, 0)
  assert.equal(row.due, '2026-12-01')
  assert.equal(row.note, 'Ana · Acompanhamento em atraso. Expira em 11 dias.')
  const [renewal] = agendaRows({ today, qualifications: [{ ...qualification, follow_up_state: 'unscheduled', follow_up_due_at: null }] })
  assert.equal(renewal.due, '2026-12-30')
  assert.equal(renewal.note, 'Ana · Formação pendente. Expira em 11 dias.')
})

test('a receiving deviation already in the agenda is not listed twice', () => {
  const agenda = [{ tool: 'non_conformities', title: 'Caixa aberta', note: '', due: '2026-12-10', url: 'https://lab.test/vap-non-conformities/7' }]
  const receiving = [{ id: 7, nc_number: 'NC-7', title: 'Caixa aberta', reported_at: '2026-12-02' }, { id: 17, nc_number: 'NC-17', title: 'Frasco partido', reported_at: '2026-12-03' }]
  assert.deepEqual(agendaRows({ today, agenda, receiving }).map(row => row.title), ['Caixa aberta', 'Frasco partido'])
})

const counts = { audits: 0, risks: 2, impartiality: 0, objectives: 1, validations: 3, budgets: 0, charts: 1, rounds: 0, standards: 0, occurrences: 0, reviews: 1 }
const summary = { responsibility_assignments: 0, environmental_entries_today: 0, suppliers_high_risk: 1, open_complaints: 0, open_non_conformities: 4 }
const coverage = { staff_with_valid_qualification: 1, active_staff: 3, equipment_records: 5, effective_controlled_documents: 2, controlled_documents: 6 }

test('the map follows the order of the standard and flags only requirements without records', () => {
  const sections = systemMap({ counts, summary, coverage })
  assert.deepEqual(sections.map(section => section.section), ['4', '5', '6', '7', '8'])
  for (const { section, rows } of sections) {
    const order = rows.map(row => Number(row.clause.split('.')[1]))
    assert.ok(rows.every(row => row.clause.startsWith(`${section}.`)))
    assert.deepEqual(order, [...order].sort((a, b) => a - b))
  }
  const rows = Object.fromEntries(sections.flatMap(section => section.rows).map(row => [row.subject, row]))
  assert.equal(rows[tools.traceability].clause, '6.5')
  assert.equal(rows[tools.traceability].to[0], 'calibration.standards.index')
  assert.equal(rows[tools.traceability].text, 'Nenhum padrão activo')
  assert.equal(rows['Incerteza de medição'].none, true)
  assert.equal(rows['Incerteza de medição'].text, 'Nenhum orçamento aprovado')
  assert.equal(rows['Reclamações'].none, false)
  assert.equal(rows['Reclamações'].text, 'Nenhuma em aberto')
  assert.equal(rows['Pessoas e competências'].text, '1 de 3 pessoas autorizadas')
  assert.equal(rows['Documentos'].text, '2 de 6 em vigor')
  assert.equal(rows['Validação de métodos'].text, '3 métodos aprovados')
})

test('every place the hub links to is a route of the app', () => {
  const { routes } = JSON.parse(readFileSync(new URL('../../resources/js/ziggy.js', import.meta.url), 'utf8').match(/const Ziggy = (\{[^\n]*\});/)[1])
  const matters = agendaRows({ today, qualifications: [qualification], suppliers: [{ id: 1 }], receiving: [{ id: 2, title: 'x' }], documents: [{ id: 3, name: 'y' }] })
  assert.equal(matters.length, 4)
  for (const { to, tool } of [...matters, ...systemMap({ counts, summary, coverage }).flatMap(section => section.rows)]) {
    assert.ok(routes[to[0]], to[0])
    if (tool) assert.ok(tools[tool], tool)
  }
})

test('the environmental overview distinguishes active work, the next reading and a restricted register', () => {
  const overview = changes => systemMap({ counts, summary: changes, coverage }).flatMap(section => section.rows)
    .find(row => row.subject === 'Condições ambientais').text
  assert.equal(overview({}), 'Acesso reservado')
  assert.equal(overview({ environmental_entries_today: 0 }), 'Sem registos hoje')
  assert.equal(overview({ environmental_entries_today: 1 }), '1 registo hoje')
  assert.equal(overview({ environmental_open: 1, environmental_due: 2 }), '1 desvio em aberto · 2 pontos a medir')
  assert.equal(overview({ environmental_due: 1, environmental_entries_today: 7 }), '1 ponto a medir')
  assert.match(overview({ environmental_next_at: '2026-12-10T12:45:00+01:00' }), /^Próxima leitura · .*12:45/)
})
