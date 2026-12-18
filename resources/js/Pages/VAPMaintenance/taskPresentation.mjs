import { daysUntil } from '../../Utils/presentation.mjs'

const units = {
  hours: ['hora', 'horas'],
  days: ['dia', 'dias'],
  weeks: ['semana', 'semanas'],
  months: ['mês', 'meses'],
  years: ['ano', 'anos'],
}

export function maintenancePeriod({ periodicity, periodicity_unit: unit }) {
  return `${periodicity} ${units[unit]?.[Number(periodicity) === 1 ? 0 : 1] ?? unit}`
}

export function maintenanceState(task) {
  if (task.deleted_at) return { label: 'Arquivada', tone: 'done', text: 'text-[var(--pl-muted)]' }
  if (task.is_executed) return { label: 'Concluída', tone: 'ok', text: 'text-[var(--pl-ok)]' }
  const days = task.days_until_due ?? daysUntil(task.due_date)
  if (days === null) return { label: 'Sem prazo', tone: 'neutral', text: 'text-[var(--pl-muted)]' }
  if (days < 0) return { label: 'Atrasada', tone: 'bad', text: 'text-[var(--pl-bad)]' }
  if (days <= 7) return { label: days === 0 ? 'Vence hoje' : days === 1 ? 'Vence amanhã' : `Vence em ${days} dias`, tone: 'wait', text: 'text-[var(--pl-warn)]' }
  if (days <= 30) return { label: 'Próxima', tone: 'run', text: 'text-[var(--pl-accent-text)]' }
  return { label: 'Agendada', tone: 'neutral', text: 'text-[var(--pl-muted)]' }
}
