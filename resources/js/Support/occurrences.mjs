/** Where an occurrence is in its treatment; the server derives it from what was recorded. */
export const occurrenceStages = {
  new: { label: 'Por tratar', note: 'Sem causa, acção ou prazo.', tone: 'bad' },
  treating: { label: 'Em curso', note: 'Com acção ou prazo definido.', tone: 'run' },
  verify: { label: 'Por verificar', note: 'Resolvida, falta confirmar que resultou.', tone: 'wait' },
  closed: { label: 'Encerrada', plural: 'Encerradas', note: 'Verificada e fechada.', tone: 'ok' },
}

const filled = value => value !== null && value !== undefined && String(value).trim() !== ''

/**
 * The one thing the dossier is waiting for, and the part of the form where it is
 * written. Null once the occurrence is closed.
 */
export function nextEvidence(occurrence) {
  const steps = [
    [filled(occurrence.date_closed), null],
    [filled(occurrence.user_id) || filled(occurrence.responsible_name), { text: 'Ninguém está responsável por esta ocorrência.', action: 'Indicar responsável', section: 'identificacao' }],
    [filled(occurrence.cause_corrective_actions), { text: 'Falta apurar porque aconteceu.', action: 'Registar a causa', section: 'investigacao' }],
    [filled(occurrence.corrective_action), { text: 'A causa está apurada. Falta dizer o que se vai fazer.', action: 'Definir a acção', section: 'accao' }],
    [filled(occurrence.implementation_date) || filled(occurrence.date_resolved), { text: 'A acção está definida, sem prazo para ficar feita.', action: 'Marcar o prazo', section: 'accao' }],
    [filled(occurrence.date_resolved), { text: 'Quando a acção estiver feita, registe a data de resolução.', action: 'Registar a resolução', section: 'estado' }],
    [occurrence.was_effective !== null && occurrence.was_effective !== undefined, { text: 'Está resolvida. Falta confirmar se a acção resultou.', action: 'Verificar a eficácia', section: 'accao' }],
    [occurrence.was_effective !== false, { text: 'A acção não resultou. Defina outra antes de encerrar.', action: 'Rever a acção', section: 'accao' }],
  ]
  if (steps[0][0]) return null
  return steps.slice(1).find(([done]) => !done)?.[1] ?? { text: 'A acção resultou. Pode encerrar a ocorrência.', action: 'Encerrar', section: 'estado' }
}

/** The four stages with the date each one was reached. */
export function occurrenceJourney(occurrence, format) {
  const order = Object.keys(occurrenceStages)
  const at = order.indexOf(occurrence.stage)
  const titles = {
    new: format(occurrence.date_reported),
    treating: filled(occurrence.implementation_date) ? format(occurrence.implementation_date) : '—',
    verify: filled(occurrence.date_resolved) ? format(occurrence.date_resolved) : '—',
    closed: filled(occurrence.date_closed) ? format(occurrence.date_closed) : '—',
  }
  const notes = {
    new: 'Registada',
    treating: filled(occurrence.implementation_date) ? 'Prazo da acção' : 'Sem prazo',
    verify: filled(occurrence.date_resolved) ? 'Resolvida' : 'Por resolver',
    closed: occurrence.was_effective === true ? 'Acção eficaz' : occurrence.was_effective === false ? 'Acção não eficaz' : 'Eficácia por verificar',
  }
  return order.map((key, index) => ({
    label: key === 'new' ? 'Registo' : key === 'treating' ? 'Tratamento' : key === 'verify' ? 'Verificação' : 'Encerramento',
    state: occurrence.stage === 'closed' || index < at ? 'done' : index === at ? 'current' : 'todo',
    title: titles[key],
    note: notes[key],
  }))
}

/** An entry of the activity log in words. */
export function describeOccurrenceEntry(entry) {
  if (entry.created) return { ...entry, title: 'Registou a ocorrência', tone: 'run' }
  if (entry.archived === true) return { ...entry, title: 'Arquivou a ocorrência', tone: 'wait' }
  if (entry.archived === false) return { ...entry, title: 'Restaurou a ocorrência', tone: 'run' }
  if (entry.stage && entry.from && entry.stage !== entry.from) {
    const reopened = Object.keys(occurrenceStages).indexOf(entry.stage) < Object.keys(occurrenceStages).indexOf(entry.from)
    return { ...entry, title: `${reopened ? 'Voltou a' : 'Passou a'} “${occurrenceStages[entry.stage]?.label ?? entry.stage}”`, tone: occurrenceStages[entry.stage]?.tone === 'bad' ? 'wait' : occurrenceStages[entry.stage]?.tone }
  }
  return { ...entry, title: 'Actualizou o dossier', tone: undefined }
}
