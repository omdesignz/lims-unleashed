import test from 'node:test'
import assert from 'node:assert/strict'
import { readdirSync, readFileSync } from 'node:fs'
import { auditEvidenceError, auditState, auditStep, byClause, findingTone, matchesAudit, matchesQuestion, needsEvidence, nextUnanswered, repeatPlan, schedulingConflicts, span, todayOn } from '../../resources/js/Support/audits.mjs'
import { canTakeRiskStep, levelFor, levelOf, matrix, placeOf, riskGroups, riskJourney, riskList, riskSourceOptions, riskStep, riskTaskOwner, targetMet } from '../../resources/js/Support/risks.mjs'
import {
  aim, amount, changeSince, closingStatus, comparison, figure, objectiveCycle, objectiveList, objectiveReviewers, objectiveStep, objectiveTone,
  periodAction, periodName, readingQueue, standing, standingLabel, verificationChoices,
} from '../../resources/js/Support/objectives.mjs'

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

test('identification remains unscored and a pending measure precedes implementation', () => {
  const item = { kind: 'risk', stage: 'assess', issues: ['no_owner'], missing: ['owner_id', 'plan'] }
  assert.equal(levelOf(null, null), 'unrated')
  assert.equal(levelFor({ kind: 'opportunity', level: 'unrated' }).label, 'Por avaliar')
  assert.equal(riskStep(item).action, 'rate')
  assert.equal(riskJourney(item)[0].title, 'Por avaliar')
  assert.equal(riskStep({ ...item, stage: 'plan' }).action, 'edit')
  const assessed = { ...item, score: 15, stage: 'implement', issues: [], missing: [], measure_count: 2, pending_count: 1 }
  assert.equal(riskJourney(assessed, 20)[1].title, '1 de 2 medidas')
  assert.equal(riskStep(assessed).action, 'measures')
  assert.equal(riskStep({ ...assessed, pending_count: 0 }).action, 'implement')
  assert.equal(riskStep({ ...assessed, pending_count: 0, stage: 'rework' }).action, 'implement')
  assert.equal(riskStep({ ...assessed, pending_count: 0, stage: 'rework', missing: ['criterion'] }).action, 'edit')
})

test('assessment thresholds and direction stay distinct for opportunity and residual risk', () => {
  const risk = { kind: 'risk', target: 6, stage: 'verify', score: 10 }
  const opportunity = { ...risk, kind: 'opportunity' }
  assert.equal(targetMet(risk, 2, 3), true)
  assert.equal(targetMet(opportunity, 3, 2), true)
  assert.equal(targetMet(opportunity, 1, 5), false)
  assert.equal(targetMet(risk, 2, 4), false)
  assert.equal(targetMet(opportunity, 2, 4), true)
  assert.equal(targetMet(risk, null, 2), null)
  assert.equal(targetMet({ ...risk, target: null }, 4, 4), null)
  assert.equal(riskJourney(risk, 15)[2].title, 'Meta ≤ 6')
  assert.equal(riskJourney(opportunity, 4)[2].title, 'Meta ≥ 6')
  assert.equal(riskJourney({ ...risk, stage: 'monitor', treatment: 'accept', outcome: 'accepted' })[2].title, 'Aceite')
  assert.equal(riskJourney({ ...risk, stage: 'closed' }).every(step => step.state === 'done'), true)
})

test('required origins, manual decisions and reviewer permissions guide the next step', () => {
  const risk = { stage: 'verify', issues: [], can_implement: true, can_verify: false }
  assert.equal(riskStep(risk).action, 'verify')
  assert.equal(riskStep({ ...risk, stage: 'disposition', treatment: 'decline' }).action, 'decide')
  assert.equal(riskStep({ ...risk, blocked: true }).action, 'sources')
  assert.equal(riskStep({ ...risk, stage: 'recheck', outdated: true, closed_at: '2026-01-02' }).action, 'reopen')
  assert.equal(riskStep({ ...risk, stage: 'recheck', outdated: true }).action, 'verify')
  assert.equal(canTakeRiskStep(risk, 'implement', false, true), true)
  assert.equal(canTakeRiskStep(risk, 'verify', true, true), false)
  assert.equal(canTakeRiskStep({ ...risk, can_verify: true }, 'decide', true, false), false)
  assert.equal(canTakeRiskStep(risk, 'sources', false, false), true)
  assert.equal(canTakeRiskStep(risk, 'reopen', false, true), false)
  assert.equal(canTakeRiskStep({ ...risk, can_verify: true }, 'verify', true, true), true)
})

test('a linked finding only excludes the same type and key from origin choices', () => {
  const finding = { type: 'audit_check', id: 2, reference: 'AI-01', title: 'Arquivo', stamp: 'a', state: 'Por verificar' }
  const action = { ...finding, type: 'corrective_action', reference: 'NC-33 · #2', stamp: 'b' }
  const choices = riskSourceOptions([finding, action], [{ type: 'audit_check', id: 2 }, { restricted: true }])
  assert.equal(choices.length, 1)
  assert.deepEqual(choices[0].source, action)
  assert.equal(choices[0].optionDetail, 'Por verificar')
})

test('the register separates closed records, ranks follow-up, and filters by area or matrix cell', () => {
  const item = { kind: 'risk', status: 'open', area: 'data', likelihood: 5, impact: 4, target_likelihood: 1, target_impact: 2, score: 20 }
  const rows = [
    { ...item, id: 1, stage: 'implement' },
    { ...item, id: 2, area: 'equipment', stage: 'verify', deadline: '2027-01-02' },
    { ...item, id: 3, stage: 'rework', score: 4, likelihood: 2, impact: 2, deadline: '2027-02-02' },
    { ...item, id: 4, kind: 'opportunity', stage: 'assess', score: null },
    { ...item, id: 5, status: 'closed' },
    { ...item, id: 6, late: true, stage: 'implement', deadline: '2026-12-01' },
  ]
  const grouped = riskGroups(rows)
  assert.deepEqual(grouped.map(group => group[2].length), [4, 1, 1])
  const open = grouped[0][2]
  assert.deepEqual(riskList(open).map(row => row.id), [3, 6, 2, 1])
  assert.deepEqual(riskList(open, 'data', '5-4', false).map(row => row.id), [6, 1])
  assert.deepEqual(riskList(open, 'data', '1-2', true).map(row => row.id), [3, 6, 1])
  assert.deepEqual(riskList(open, null, null, false, 'deadline').map(row => row.id), [6, 2, 3, 1])
  assert.equal(riskList(open, null, null, false, 'score').at(-1).id, 3)
  assert.equal(open[0].id, 1)
})

test('untreated serious risks stay visible and deadlines identify the person doing the work', () => {
  const critical = { id: 1, kind: 'risk', score: 20, stage: 'plan' }
  const action = { id: 2, kind: 'risk', score: 10, stage: 'implement', late: true, owner: 'Ana', task: 'measure', measure_owner: 'Luís' }
  const review = { id: 3, kind: 'opportunity', score: 20, stage: 'verify', owner: 'Ana', task: 'verify', reviewer: 'Maria' }
  assert.deepEqual(riskList([action, review, critical]).map(row => row.id), [1, 2, 3])
  assert.equal(riskTaskOwner(action), 'Luís')
  assert.equal(riskTaskOwner(review), 'Maria')
  assert.equal(riskTaskOwner({ ...review, reviewer: null }), 'Gestor de riscos')
  assert.equal(riskTaskOwner({ ...action, task: 'implement' }), 'Ana')
  assert.match(riskStep({ stage: 'monitor', issues: ['review_late'], next_review_at: '2026-01-02' }).text, /antes de encerrar/)
})

test('objectives retain four decimal places, zero baselines and direction-neutral distances', () => {
  const objective = { target: 2, unit: '%', direction: 'at_most', baseline: 0 }
  assert.equal(figure(' 1 200,0123 '), 1200.0123)
  assert.equal(figure(''), null)
  assert.equal(figure('1.00001'), null)
  assert.equal(figure('not measured'), null)
  assert.equal(amount(95.2499, '%'), '95,2499 %')
  assert.equal(comparison(objective, 2.0001), '0,0001 p.p. acima da meta')
  assert.equal(comparison(objective, 1.99), '0,01 p.p. abaixo da meta')
  assert.equal(comparison(objective, null), '')
  assert.equal(comparison(objective, 2), 'Na meta')
  assert.equal(changeSince(objective, 0), 'Sem variação')
  assert.equal(changeSince(objective, 2), '+2 p.p.')
  assert.equal(changeSince({ baseline: 1.0001, unit: 'dias' }, 1), '−0,0001 dias')
})

test('old shortfalls lead the objective register and ownership controls each step', () => {
  const obj = { id: 8, title: 'Prazos', status: 'active', frequency: 'monthly', target: 90, pending: 1, focus: '2026-03-01', can_measure: true }
  const shortfall = { start: obj.focus, stage: 'plan', pending: true, closed: true, value: 83, met: false }
  const short = objectiveStep(obj, [shortfall, { stage: 'met', value: 97 }], true, true)
  assert.match(short.text, /Mar 2026/)
  assert.equal(short.action[0], 'plan')
  assert.equal(periodAction(shortfall, obj, false, true), null)
  assert.equal(periodAction({ ...shortfall, stage: 'missing' }, obj, false, true)[0], 'measure')
  assert.equal(periodAction({ ...shortfall, stage: 'verify', can_verify: true, blocked: true }, obj, true, true), null)
  assert.equal(periodAction({ ...shortfall, stage: 'verify', can_verify: true }, obj, true, true)[0], 'verify')
  assert.equal(periodAction({ ...shortfall, stage: 'implement', can_implement: true }, obj, false, false), null)
  assert.equal(periodAction({ ...shortfall, stage: 'implement', can_implement: true }, obj, false, true)[0], 'implement')
  const closed = { ...obj, id: 9, status: 'closed', pending: 0 }
  const reopen = { ...closed, id: 10, reopen: true }
  assert.equal(objectiveStep(reopen, [], true, true).action[0], 'reopen')
  assert.equal(objectiveTone('recheck'), 'bad')
  assert.deepEqual(objectiveList([closed, obj, reopen]).map(item => item.id), [10, 8, 9])
})

test('confirmation requires completed post-execution readings, while closure omits an empty partial month', () => {
  const objective = { status: 'active', source: 'manual', frequency: 'monthly', target: 99, reference: 'OQ-1' }
  const period = { start: '2026-01-01', follow_up: { implemented_at: '2026-03-12T10:00:00+01:00' } }
  const pass = { start: '2026-03-01', end: '2026-03-31', closed: true, met: true, value: 99 }
  const earlier = { ...pass, start: '2026-02-01', end: '2026-02-28' }
  const current = { ...pass, start: '2026-04-01', end: '2026-04-30', closed: false, value: null, met: null }
  const track = [earlier, pass, current]
  assert.deepEqual(verificationChoices(objective, period, [...track, { ...pass, met: false }, { ...pass, recorded_at: '2026-03-01T10:00:00+01:00' }]), [pass])
  assert.deepEqual(closingStatus(objective, track, '2026-04-21'), { end: pass.end, measured: 2, met: 2 })
  assert.ok(closingStatus(objective, [pass, { ...current, value: 10, met: false }], '2026-04-21').error)
  assert.ok(closingStatus({ ...objective, pending: 1 }, track, '2026-04-21').error)
  assert.ok(closingStatus(objective, [], '2026-04-21').error)
  const next = objectiveCycle({ ...objective, id: 8, progress_revision: 'reviewed', ends_on: '2026-12-31', last: { value: 0 }, baseline: 15, revision: 'previous', events: [period] })
  assert.equal(next.starts_on, '2027-01-01')
  assert.equal(next.baseline, 0)
  assert.equal(next.previous, 'OQ-1')
  assert.equal(next.previous_id, 8)
  assert.equal(next.previous_revision, 'reviewed')
  assert.equal(next.events, undefined)
  assert.equal(next.revision, undefined)
})

test('register readings use the oldest eligible deadline, skip only for this pass and keep the latest revision', () => {
  const first = { id: 1, title: 'Pedidos', status: 'active', next_reading: { end: '2026-03-31' }, missing: 2, revision: 'one' }
  const second = { id: 2, title: 'Atrasos', status: 'active', next_reading: { end: '2026-04-30' }, missing: 1 }
  const rows = [second, first, { ...first, id: 3, next_reading: null }, { ...first, id: 4, status: 'closed' }]
  assert.deepEqual(readingQueue(rows), { next: first, canSkip: true, count: 3 })
  assert.deepEqual(readingQueue(rows, [1]), { next: second, canSkip: false, count: 1 })
  assert.deepEqual(readingQueue(rows, [1, 2]), { next: null, canSkip: false, count: 0 })
  const updated = { ...first, missing: 1, revision: 'two', next_reading: { end: '2026-04-30' } }
  assert.equal(readingQueue([second, updated]).next.id, 2)
  assert.equal(readingQueue([updated]).next.revision, 'two')
  assert.equal(readingQueue(rows).count, 3)
})

test('reassigning a check retains the plan and excludes executors, the former reviewer and people without case access', () => {
  const people = [1, 2, 3, 4, 5, 6].map(id => ({ id, reviewer: id !== 5, can_view_cases: id !== 4 }))
  const period = { stage: 'verify', unavailable: true, sources: [{ restricted: true }], follow_up: { implemented_by_id: 2, reviewer_id: 3 } }
  assert.deepEqual(objectiveReviewers(people, period, 1, true).map(person => person.id), [6])
  assert.deepEqual(objectiveReviewers(people, { ...period, sources: [] }, 1, true).map(person => person.id), [4, 6])
  assert.deepEqual(objectiveReviewers(people, period, 1).map(person => person.id), [2, 3, 6])
  assert.equal(periodAction(period, { status: 'active' }, true, true)[0], 'reassign')
  assert.equal(periodAction(period, { status: 'active' }, false, true), null)
})

test('a justified gap is neither a missing task nor a successful reading and must be acknowledged on closure', () => {
  const objective = { status: 'active', source: 'manual', frequency: 'monthly', absent: 1, ends_on: '2026-03-31' }
  const gap = { start: '2026-03-01', end: objective.ends_on, closed: true, stage: 'absent', met: null, value: null }
  assert.equal(standing(objective, [gap]).missing, 0)
  assert.equal(standing(objective, [gap]).key, 'absent')
  assert.equal(periodAction(gap, objective, true, true), null)
  assert.deepEqual(closingStatus(objective, [gap], '2026-04-01'), { end: gap.end, met: 0, measured: 0, acknowledge: true })
  assert.ok(closingStatus({ ...objective, ends_on: null }, [gap], '2026-04-01').error)
  const met = { start: '2026-02-01', end: '2026-02-28', closed: true, value: 1, met: true }
  assert.deepEqual(closingStatus(objective, [met, gap], '2026-04-01'), { end: gap.end, met: 1, measured: 1, acknowledge: true })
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

test('audit planning carries questions into a clean cycle and flags real date overlaps only', () => {
  const people = [{ id: 2, name: 'Ana' }, { id: 3, name: 'Paulo' }]
  const current = { id: 4, title: 'Arquivo', revision: 'v1', questions: 3, lead_auditor_id: 2, auditor_ids: [3, 9], auditee_id: 11,
    planned_from: '2026-12-29', planned_until: '2027-01-03', status: 'closed', conclusion: 'Texto reservado', evidence: 'A', checks: [{ id: 3 }] }
  const plan = repeatPlan(current, people)
  assert.equal(plan.copy_from, 4)
  assert.equal(plan.copy_revision, 'v1')
  assert.deepEqual(plan.auditor_ids, [3])
  assert.equal(plan.auditee_id, null)
  for (const key of ['id', 'status', 'planned_from', 'planned_until', 'conclusion', 'evidence', 'checks']) assert.equal(key in plan, false)
  const calendar = [current, { ...current, id: 5, lead_auditor_id: 9, auditor_ids: [3] }, { ...current, id: 6, planned_from: '2027-01-04' }, { ...current, id: 7, lead_auditor_id: null, auditor_ids: [] }]
  const conflicts = schedulingConflicts({ ...current, planned_from: '2027-01-03', planned_until: '' }, calendar, people)
  assert.deepEqual(conflicts.map(item => item.names), ['Paulo'])
  assert.deepEqual(schedulingConflicts(plan, calendar, people), [])
})

test('the checklist wraps around skipped questions and searches Portuguese accents, evidence and clauses', () => {
  const checks = [{ id: 2, question: 'Está válido?', clause: '4.1' }, { id: 1, verdict: 'opportunity', evidence: 'Versão alterada' }, { id: 3, answered_by: 'Lúcia' }]
  assert.equal(nextUnanswered(checks).id, 2)
  assert.equal(nextUnanswered(checks, 2).id, 3)
  assert.equal(nextUnanswered(checks, 3).id, 2)
  assert.equal(nextUnanswered(checks.slice(0, 2), 2), null)
  assert.equal(matchesQuestion(checks[0], 'open', 'valido'), true)
  assert.equal(matchesQuestion(checks[0], null, '4.1'), true)
  assert.equal(matchesQuestion(checks[2], null, 'lucia'), true)
  assert.equal(matchesQuestion(checks[1], 'opportunity', 'versao'), true)
  assert.equal(matchesQuestion(checks[1], 'open', ''), false)
  assert.equal(matchesQuestion({ ...checks[1], files: [{ name: 'Versão-final.pdf' }] }, '', 'versao-final'), true)
})

test('a signed report keeps the next review visible until follow-up has actually been confirmed', () => {
  const check = { verdict: 'nonconform', non_conformity: { status: 'closed' }, follow_up: { linked: true, stage: 'review', done: false } }
  assert.deepEqual(auditStep({ status: 'closed' }, [check]).actions, ['follow'])
  assert.deepEqual(auditStep({ status: 'in_progress', lead: 'Ana' }, [{ ...check, non_conformity: null }]).actions, ['close'])
  assert.equal(findingTone(check.follow_up), 'wait')
  assert.equal(findingTone({ stage: 'rework' }), 'bad')
  assert.equal(findingTone({ stage: 'monitor', late: true }), 'bad')
  assert.equal(findingTone({ stage: 'implement' }), 'run')
  check.follow_up.done = true
  assert.equal(findingTone(check.follow_up), 'ok')
  assert.equal(auditStep({ status: 'closed' }, [check]), null)
})

test('audit evidence validation clears after removal and uses the same upload limits for answers and reviews', () => {
  const file = { size: 10 * 1024 * 1024 }
  assert.equal(auditEvidenceError([]), '')
  assert.equal(auditEvidenceError(Array(10).fill(file)), '')
  assert.match(auditEvidenceError(Array(11).fill(file)), /10 ficheiros/)
  assert.match(auditEvidenceError([{ size: file.size + 1 }]), /10 MB/)
  assert.match(auditEvidenceError([{ size: 0 }]), /vazios/)
})

test('programme filters combine team participation, status, late work and accent-insensitive search', () => {
  const audit = { title: 'Revisão anual', reference: 'AI-0112', team: ['Inês'], auditee: 'Rúben', status: 'planned', mine: true, late: true, pending: 0 }
  assert.equal(matchesAudit(audit, 'mine', 'ines'), true)
  assert.equal(matchesAudit(audit, 'late', 'Ruben'), true)
  assert.equal(matchesAudit(audit, 'pending', ''), false)
  assert.equal(matchesAudit(audit, 'planned', 'ai-0112'), true)
  assert.equal(matchesAudit(audit, 'closed', 'revisao'), false)
  assert.equal(matchesAudit({ ...audit, pending: 2, mine: false }, 'pending', 'anual'), true)
  assert.equal(matchesAudit({ ...audit, mine: false }, 'mine', ''), false)
})
