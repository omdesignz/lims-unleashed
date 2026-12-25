import { laboratoryDate, shiftCalendarDay } from '../Utils/presentation.mjs'

export const workLabels = {
  configure: 'Plano de controlo', plan: 'Planear intervenção', hold: 'Suspender uso', start: 'Iniciar manutenção',
  stop: 'Interromper manutenção', assess: 'Decidir calibração', complete: 'Concluir intervenção', verify: 'Registar verificação', release: 'Autorizar uso',
  return: 'Pedir nova verificação', retire: 'Retirar de serviço', reactivate: 'Reabrir para verificação',
  calibration: 'Registar calibração', technical: 'Actualizar dados técnicos',
}

export function equipmentTone(status) {
  if (status.ready) return status.soon ? 'wait' : 'ok'
  if (status.key === 'retired') return 'neutral'
  if (['commissioning', 'verification', 'review', 'maintenance', 'calibrating'].includes(status.key)) return 'wait'
  return 'bad'
}

export function nextEquipmentAction(record, canCalibrate, canEdit) {
  const { status, can } = record
  const next = (operation, title, note, allowed) => ({ operation: allowed ? operation : null, title, note })
  if (status.state === 'retired') return next('reactivate', 'Retirado de serviço', 'O histórico está preservado. Para voltar a usar, reabra e verifique o equipamento.', can.manage)
  if (status.key === 'calibrating') return next(null, 'Calibração interna em curso', 'Conclua ou cancele a ordem. A utilização exige uma verificação e uma nova autorização.', false)
  if (record.active_task_id || status.key === 'maintenance') return next('complete', 'Manutenção em curso', 'Conclua a intervenção e registe a verificação antes de voltar a usar.', record.active_task_id && can.service)
  if (record.traceability?.problem) return next(null, 'Rastreabilidade em avaliação', record.traceability.problem, false)
  if (record.pending_certificate) return next('assess', 'Certificado por avaliar', 'Consulte o certificado interno e registe a decisão de aptidão metrológica.', can.manage)
  if (record.pending_calibration_id && record.tasks?.some(task => task.id === record.pending_calibration_id)) {
    return next('assess', 'Calibração por decidir', 'Confirme o certificado e a validade. A execução original mantém-se no histórico.', can.service)
  }
  if (record.calibration_disposition === 'pending') return next(null, 'Calibração por decidir', 'Peça à equipa responsável que avalie a calibração antes de verificar o equipamento.', false)
  if (status.calibration_issue) {
    const technical = record.technical_issue
    return next(technical ? 'technical' : 'calibration', 'Uso suspenso', status.calibration_issue, technical ? canEdit : canCalibrate)
  }
  if (status.late) return next('verify', 'Verificação vencida', 'O prazo terminou. Registe novos controlos e peça autorização.', can.verify)
  if (status.state === 'review') {
    if (record.independent_review) return next(null, 'A aguardar outra pessoa', 'O equipamento é crítico. Peça a outra pessoa com permissão de gestão que reveja os resultados e autorize o uso.', false)
    return next('release', 'Verificação conforme', record.impact_required ? 'Avalie o impacto nos resultados anteriores antes de decidir.' : 'Confirme os resultados da verificação para permitir o uso.', can.manage)
  }
  if (!record.procedure && status.state === 'commissioning' && can.manage) {
    return next('configure', 'Preparar a entrada em serviço', 'Defina o responsável, a periodicidade e os critérios de verificação.', true)
  }
  if (!status.ready) return next('verify', status.state === 'held' ? 'Equipamento fora de uso' : 'Verificar a aptidão', status.state === 'held'
    ? 'Corrija a causa e registe os controlos. A autorização exige uma avaliação do impacto.'
    : 'Compare os resultados observados com os critérios de aceitação.', can.verify)
  if (!record.procedure && can.manage) return next('configure', 'Definir o plano de controlo', 'Atribua um responsável e indique quando repetir a verificação.', true)
  if (status.soon) return next('verify', 'Verificação nos próximos 30 dias', 'Pode antecipar a verificação e rever a autorização.', can.verify)
  return next('verify', 'Disponível para uso', 'Registe uma verificação periódica ou suspenda o uso se detectar um desvio.', can.verify)
}

export function newCheck(label = '') {
  return { kind: 'observation', label, observation: '', outcome: '', target: '', measured: '', tolerance: '', unit: '' }
}

function millionths(raw, signed = true) {
  const number = String(raw ?? '').trim().replace(',', '.')
  if (!/^-?\d{1,9}(\.\d{1,6})?$/.test(number) || (!signed && number.startsWith('-'))) return null
  const [whole, fraction = ''] = number.replace('-', '').split('.')
  return Number(whole + fraction.padEnd(6, '0')) * (number.startsWith('-') ? -1 : 1)
}

export function evaluateCheck(check) {
  if (check.kind === 'observation') return { passed: ['pass', 'fail'].includes(check.outcome) ? check.outcome === 'pass' : null }
  const measured = millionths(check.measured)
  const target = millionths(check.target)
  const tolerance = millionths(check.tolerance, false)
  if ([measured, target, tolerance].includes(null)) return { passed: null }
  return { difference: (measured - target) / 1000000, passed: Math.abs(measured - target) <= tolerance }
}

export function checkVerdict(checks) {
  const outcomes = checks.map(row => evaluateCheck(row).passed)
  if (outcomes.includes(false)) return 'fail'
  return outcomes.length && outcomes.every(Boolean) ? 'pass' : 'pending'
}

export function checkPayload(check) {
  const { kind, label, observation, outcome, target, measured, tolerance, unit } = check
  return kind === 'measurement' ? { kind, label, target, measured, tolerance, unit } : { kind, label, observation, outcome }
}

export function equipmentEditDates(item, certificateDatesLocked = false) {
  const dates = { metrology_review_due_at: laboratoryDate(item.metrology_review_due_at) || null }
  if (!certificateDatesLocked) {
    dates.last_calibration_date = laboratoryDate(item.last_calibration_date) || null
    dates.next_calibration_date = laboratoryDate(item.next_calibration_date) || null
  }
  return dates
}

export function impactStart(record, item) {
  return laboratoryDate(record?.verified_on) || laboratoryDate(item?.last_calibration_date)
}

export function afterDays(date, days) {
  if (!date || !Number.isFinite(Date.parse(date)) || !Number.isInteger(Number(days)) || Number(days) < 1 || Number(days) > 3650) return ''
  return shiftCalendarDay(date.slice(0, 10), Number(days))
}

export function freshChecks(record, item) {
  const previous = record.last_check?.details?.checks ?? []
  if (!previous.length) return [newCheck((item.acceptance_criteria || '').slice(0, 500))]
  return previous.map(row => ({
    ...newCheck(row.label), kind: row.kind, target: row.target ?? '', tolerance: row.tolerance ?? '', unit: row.unit ?? '',
  }))
}

export function nextEquipmentDeadline(item, attention = '') {
  const equipment = item.equipment
  if (!equipment || equipment.state === 'retired') return null
  const awaitingDecision = ['pending', 'rejected', 'voided'].includes(equipment.calibration_disposition)
  const dates = [
    { filter: 'verification', kind: 'Verificação', date: equipment.due_on },
    { filter: 'maintenance', kind: 'Intervenção', date: equipment.maintenance_due_on },
    { filter: 'calibration', kind: 'Calibração', date: awaitingDecision ? null : item.next_calibration_date },
    { filter: 'calibration', kind: 'Revisão metrológica', date: equipment.metrology_review_on },
  ].filter(row => row.date).sort((a, b) => a.date.localeCompare(b.date))
  return dates.find(row => row.filter === attention) ?? dates[0] ?? null
}

export function maintenanceRows(record) {
  const tasks = record.tasks ?? []
  return [
    ...tasks.filter(task => task.id === record.active_task_id),
    ...tasks.filter(task => !task.is_executed && task.id !== record.active_task_id),
    ...tasks.filter(task => task.is_executed).sort((a, b) => String(b.performed_on).localeCompare(String(a.performed_on))),
  ]
}
