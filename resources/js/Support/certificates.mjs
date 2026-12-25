import { formatDate, formatQuantity } from '../Utils/presentation.mjs'
import { readingNumber } from './resultLimits.js'

const filled = value => value !== null && value !== undefined && String(value).trim() !== ''

/** The verifier and the person signing see the figures stored with this result. */
export function uncertaintyText(result) {
  if (!filled(result.uncertainty)) return { amount: '', detail: '' }
  const raw = String(result.uncertainty).trim()
  const numeric = result.uncertainty_reference && String(result.value).includes(',') ? raw.replace('.', ',') : raw
  const factor = readingNumber(result.coverage_factor)
  const detail = [
    result.uncertainty_reference,
    result.uncertainty_reference && result.uncertainty_version && 'v' + result.uncertainty_version,
    factor > 0 && 'k = ' + String(factor).replace('.', ','),
  ].filter(Boolean).join(' · ')
  return { amount: readingNumber(raw) === null ? raw : '± ' + numeric, detail }
}

export function limitsText({ minimum, maximum }) {
  if (filled(minimum) && filled(maximum)) return `${minimum} a ${maximum}`
  return filled(maximum) ? `≤ ${maximum}` : filled(minimum) ? `≥ ${minimum}` : ''
}

/** Earlier values say what is usual only when there are enough of them; until then they are just shown. */
export function historyText(history) {
  const count = history?.previous?.length ?? 0
  if (!count) return 'Sem anteriores'
  if (history.usual && history.usual.low === history.usual.high) return `Sempre ${formatQuantity(history.usual.low)}`
  if (history.usual) return `Habitual: ${formatQuantity(round(history.usual.low))} a ${formatQuantity(round(history.usual.high))}`
  return count === 1 ? `Anterior: ${history.previous[0].value}` : `Anteriores: ${history.previous.slice(-3).map(one => one.value).join('; ')}`
}
const round = value => Number(Number(value).toPrecision(3))

/** The earlier numbers and this one, for the small line beside the result. */
export function trendOf(result) {
  const numbers = (result.history?.previous ?? []).map(one => one.number).filter(number => number !== null)
  const own = Number(String(result.value ?? '').trim().replace(',', '.'))
  return numbers.length && String(result.value ?? '').trim() !== '' && Number.isFinite(own) ? [...numbers, own] : []
}

export const unusual = results => (results ?? []).filter(result => result.history?.unusual)
export const failing = results => (results ?? []).filter(result => result.conforms === false)

/** What is missing first, then what only the laboratory can judge. */
export const openRequirements = requirements => [...(requirements ?? [])].filter(one => one.state !== 'ok' && one.place)
  .sort((a, b) => (a.state === 'missing' ? 0 : 1) - (b.state === 'missing' ? 0 : 1))

export const deliveryStates = {
  queued: { label: 'Na fila', tone: 'run' },
  sending: { label: 'A enviar', tone: 'run' },
  sent: { label: 'Enviado', tone: 'ok' },
  failed: { label: 'Falhou', tone: 'bad' },
  uncertain: { label: 'Por confirmar', tone: 'wait' },
}

/** What someone outside the laboratory reads after scanning a report. */
export function verificationState(certificate) {
  if (!certificate) return { tone: 'bad', chip: 'Não encontrado', title: 'Este código não corresponde a nenhum relatório', text: 'Confirme o endereço com o laboratório que emitiu o documento.' }
  if (certificate.withdrawn) return { tone: 'bad', chip: 'Retirado', title: 'Este relatório foi retirado', text: 'Deixou de ser válido. Fale com o laboratório.' }
  if (certificate.revision) return { tone: 'ok', chip: 'Válido', title: 'Relatório emitido por este laboratório', text: `Foi alterado a ${formatDate(certificate.revised_at)}. Se o seu exemplar não disser revisão ${certificate.revision}, peça a versão em vigor.` }
  return { tone: 'ok', chip: 'Válido', title: 'Relatório emitido por este laboratório', text: 'Compare o número com o do seu exemplar.' }
}
