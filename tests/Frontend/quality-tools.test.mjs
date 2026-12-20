import test from 'node:test'
import assert from 'node:assert/strict'
import { readdirSync, readFileSync } from 'node:fs'
import { auditState, auditStep, byClause, needsEvidence, span, todayOn } from '../../resources/js/Support/audits.mjs'
import { levelFor, levelOf, matrix, placeOf, riskStep } from '../../resources/js/Support/risks.mjs'
import { aim, amount, periodName, standing, standingLabel } from '../../resources/js/Support/objectives.mjs'

test('an audit is drawn inside its year, even when it starts before or ends after it', () => {
  const whole = span({ planned_from: '2025-12-20', planned_until: '2027-01-10' }, 2026)
  assert.deepEqual(whole, { left: 0, width: 100 })
  const day = span({ planned_from: '2026-01-01', planned_until: '2026-01-01' }, 2026)
  assert.equal(day.left, 0)
  assert.ok(Math.abs(day.width - 100 / 365) < 1e-9)
  assert.equal(todayOn(2025, '2026-12-19'), null)
  assert.ok(todayOn(2026, '2026-12-19') > 96)
})

test('questions are grouped by clause in the order of the standard, not of the alphabet', () => {
  const checks = [{ id: 1, family: '7.10' }, { id: 2, family: '7.2' }, { id: 3, family: null }, { id: 4, family: '7.2' }]
  const groups = byClause(checks, [{ clause: '7.2', subject: 'Métodos' }, { clause: '7.10', subject: 'Trabalho não conforme' }])
  assert.deepEqual(groups.map(group => [group.clause, group.subject, group.checks.length]), [['7.2', 'Métodos', 2], ['7.10', 'Trabalho não conforme', 1], ['', 'Outras questões', 1]])
})

test('an audit says what is missing before it can be closed', () => {
  const today = '2026-12-19'
  assert.equal(auditState({ status: 'planned', late: true }).label, 'Por iniciar')
  assert.equal(auditState({ status: 'in_progress', late: true }).label, 'Por encerrar')
  assert.equal(needsEvidence('nonconform'), true)
  assert.equal(needsEvidence('conform'), false)
  assert.equal(auditStep({ status: 'in_progress' }, [], today).actions[0], 'edit')
  assert.equal(auditStep({ status: 'planned', lead: 'Ana' }, [], today).actions[0], 'starter')
  assert.match(auditStep({ status: 'planned', lead: 'Ana', planned_from: '2026-12-01' }, [{ verdict: null }], today).text, /ainda não começou/)
  const asked = { status: 'in_progress', lead: 'Ana' }
  assert.equal(auditStep(asked, [{ verdict: 'conform' }, { verdict: null }], today).text, 'Falta responder a uma questão.')
  assert.match(auditStep(asked, [{ verdict: 'nonconform', reference: 'AI-0001.02' }], today).text, /AI-0001\.02/)
  assert.deepEqual(auditStep(asked, [{ verdict: 'conform' }], today).actions, ['close'])
  const closed = auditStep({ status: 'closed' }, [{ verdict: 'nonconform', non_conformity: { status: 'open' } }], today)
  assert.match(closed.text, /Falta encerrar a não conformidade/)
  assert.equal(auditStep({ status: 'closed' }, [{ verdict: 'nonconform', non_conformity: { status: 'closed' } }], today), null)
})

test('the map rates every crossing once, from the most to the least likely', () => {
  assert.deepEqual(matrix.map(row => row.likelihood), [5, 4, 3, 2, 1])
  assert.deepEqual([levelOf(1, 4), levelOf(1, 5), levelOf(2, 5), levelOf(3, 5)], ['low', 'medium', 'high', 'critical'])
  assert.equal(levelFor({ kind: 'risk', level: 'critical' }).tone, 'bad')
  assert.equal(levelFor({ kind: 'opportunity', level: 'critical' }).tone, 'run')
  assert.deepEqual(placeOf({ likelihood: 4, impact: 5 }, true), [4, 5])
  assert.deepEqual(placeOf({ likelihood: 4, impact: 5, target_likelihood: 2, target_impact: 3 }, true), [2, 3])
})

test('a risk asks first for an owner, then for a plan, then for a new rating', () => {
  const risk = { status: 'open', issues: ['no_owner', 'no_plan', 'plan_late'], due_at: '2026-12-01' }
  assert.equal(riskStep(risk).action, 'edit')
  assert.match(riskStep(risk).text, /quem acompanha/)
  assert.match(riskStep({ ...risk, issues: ['no_plan', 'plan_late'] }).text, /ainda não tem tratamento/)
  assert.equal(riskStep({ ...risk, issues: ['plan_late', 'review_late'] }).action, 'rate')
  assert.equal(riskStep({ status: 'closed', issues: [], closed_at: '2026-12-01' }).action, 'reopen')
})

test('periods carry the name people use for them', () => {
  assert.equal(periodName('2026-10-01', 'monthly'), 'Out 2026')
  assert.equal(periodName('2026-10-01', 'quarterly'), '4.º trim. 2026')
  assert.equal(periodName('2026-07-01', 'half_yearly'), '2.º sem. 2026')
  assert.equal(periodName('2026-01-01', 'yearly'), '2026')
  assert.equal(amount(0, '%'), '0 %')
  assert.equal(amount(null, '%'), 'Sem valor')
  assert.equal(aim({ direction: 'at_most', target: 7, unit: 'dias' }), 'No máximo 7 dias')
})

test('an objective is judged by its last finished period, never by the one still running', () => {
  const objective = { source: 'manual', status: 'active', direction: 'at_most', target: 2 }
  const track = [{ value: 1, closed: true, met: true }, { value: null, closed: true, met: null }, { value: 9, closed: false, met: false }]
  const state = standing(objective, track)
  assert.equal(state.last.value, 1)
  assert.equal(state.missing, 1)
  assert.equal(state.tone, 'ok')
  assert.equal(standing({ ...objective, source: 'complaints' }, track).missing, 0)
  const missed = standing(objective, [{ value: 3, closed: true, met: false }])
  assert.equal(standingLabel(objective, missed), 'Acima do pretendido')
  assert.equal(standing(objective, [{ value: 9, closed: false, met: false }]).key, 'empty')
})

test('a tool with nothing in it yet opens on a message that has room around it', () => {
  const pages = new URL('../../resources/js/Pages/QMS/', import.meta.url)
  const frames = readdirSync(pages).filter((name) => name.endsWith('.vue'))
    .flatMap((name) => [...readFileSync(new URL(name, pages), 'utf8').matchAll(/class="(ds-empty-state[^"]*)"/g)].map((match) => [name, match[1]]))

  assert.ok(frames.length >= 8)
  for (const [name, classes] of frames) {
    assert.match(classes, /\bgap-\d/, `${name}: the message and the button touch`)
    assert.match(classes, /\bp-\d/, `${name}: the message touches the frame`)
  }
})

test('the side menu brings the current page into view, and a search bar above an empty list closes its frame', () => {
  const source = path => readFileSync(new URL(`../../resources/${path}`, import.meta.url), 'utf8')
  const menu = source('js/Shared/Navigation/side-nav.vue')
  assert.match(menu, /onMounted\(revealActive\)/)
  assert.match(menu, /watch\(activeHref, revealActive\)/)
  assert.match(menu, /column\.scrollTop \+=/)
  assert.doesNotMatch(menu, /scrollIntoView/)
  const css = source('css/app.css')
  assert.match(css, /\.pl-filter:is\(:last-child, :has\(\+ \.ds-empty-state\)\) \{ border-bottom: 1px solid var\(--pl-line\); \}/)
  assert.match(css, /button\.pl-cell \{ align-content: space-between; \}/)
})
