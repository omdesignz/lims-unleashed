import { daysUntil, formatDate } from '../Utils/presentation.mjs'

/** How the library names, reads and moves controlled documents. */
export const states = {
  draft: { label: 'Rascunho', tone: 'neutral' },
  in_review: { label: 'Em revisão', tone: 'run' },
  approved: { label: 'Aprovado', tone: 'run' },
  effective: { label: 'Em vigor', tone: 'ok' },
  obsolete: { label: 'Obsoleto', tone: 'done' },
  archived: { label: 'No arquivo', tone: 'neutral' },
}
export const levels = { consult: 'Consulta', review: 'Parecer', read: 'Leitura', write: 'Edição', admin: 'Gestão' }
export const levelNotes = { read: 'Vê todas as revisões', write: 'Altera e envia para revisão', admin: 'Aprova, partilha e elimina' }
export const confidentiality = { public: 'Público', internal: 'Interno', confidential: 'Confidencial', restricted: 'Restrito' }
export const taskStates = { pending: ['À espera', 'wait'], in_progress: ['Em curso', 'run'], completed: ['Sem objecções', 'ok'], rejected: ['Devolvido', 'bad'], cancelled: ['Cancelado', 'neutral'] }

const dot = name => { const at = String(name ?? '').lastIndexOf('.'); return at > 0 && name.length - at <= 6 ? at : -1 }
export const titleOf = name => (dot(name) < 0 ? name : name.slice(0, dot(name)))
export const extensionOf = name => (dot(name) < 0 ? '' : name.slice(dot(name) + 1).toUpperCase())

/** The number, unless the title already starts with it. */
export const numberOf = document => (document.document_number && !titleOf(document.name).replace(/[_ ]/g, '-').startsWith(document.document_number) ? document.document_number : null)

export function formatSize(bytes) {
  if (bytes === null || bytes === undefined) return ''
  const units = ['B', 'KB', 'MB', 'GB']
  let value = Number(bytes)
  let unit = 0
  while (value >= 1000 && unit < units.length - 1) { value /= 1000; unit++ }
  return `${value.toLocaleString('pt-PT', { maximumFractionDigits: value < 10 && unit > 0 ? 1 : 0 })} ${units[unit]}`
}

const kinds = { MQ: 'Manual', PO: 'Procedimento', PT: 'Procedimento', PR: 'Procedimento', PG: 'Procedimento', PE: 'Procedimento', POP: 'Procedimento', IT: 'Instrução de trabalho', IN: 'Instrução de trabalho', FR: 'Modelo', MOD: 'Modelo', IM: 'Modelo', FT: 'Ficha técnica', PL: 'Plano', PN: 'Norma', NP: 'Norma', ISO: 'Norma' }

/** Laboratories name their files after the document: "PT-07 Determinação de chumbo.pdf". */
export function identify(filename) {
  const title = titleOf(filename)
  const match = title.match(/^([A-Z]{2,5}(?:[-.][A-Z]{2,5})*)[-_. ]?(\d{1,5}(?:[-.]\d{1,3})*)(?=[\s_–-]|$)/)
  if (!match) return { document_number: '', document_type: '' }
  return { document_number: match[0].replace(/[_ ]/g, '-'), document_type: kinds[match[1].split(/[-.]/)[0]] ?? '' }
}

/** Folders in reading order, each with its depth, closed ones hiding what they hold. */
export function outline(folders, closed = new Set()) {
  const children = new Map()
  for (const folder of folders) children.set(folder.parent_id, [...(children.get(folder.parent_id) ?? []), folder])
  const lines = []
  const visit = (parent, depth) => {
    for (const folder of children.get(parent) ?? []) {
      const inside = children.has(folder.id)
      lines.push({ ...folder, depth, inside, open: inside && !closed.has(folder.id) })
      if (inside && !closed.has(folder.id)) visit(folder.id, depth + 1)
    }
  }
  visit(null, 0)
  return lines
}

export function pathOf(folders, id) {
  const path = []
  for (let folder = folders.find(item => item.id === id); folder && path.length < 50; folder = folders.find(item => item.id === folder.parent_id)) path.unshift(folder.name)
  return path.join(' / ')
}

/** A folder cannot go inside itself or anything it holds. */
export function destinations(folders, movingId = null) {
  const inside = new Set([movingId])
  for (let grew = true; grew;) {
    grew = false
    for (const folder of folders) if (inside.has(folder.parent_id) && folder.parent_id !== null && !inside.has(folder.id)) { inside.add(folder.id); grew = true }
  }
  return folders.filter(folder => !inside.has(folder.id) && ['write', 'admin'].includes(folder.level)).map(folder => ({ id: folder.id, name: pathOf(folders, folder.id) })).sort((a, b) => a.name.localeCompare(b.name, 'pt'))
}

/** What to create so that chosen files keep the folders they came in: parents first. */
export function foldersToCreate(paths) {
  const needed = new Set()
  for (const path of paths) for (let depth = 1; depth <= path.length; depth++) needed.add(path.slice(0, depth).join('/'))
  return [...needed].sort((a, b) => a.split('/').length - b.split('/').length || a.localeCompare(b))
}

/** Is the next review close enough to say so? */
export function reviewDue(date, limit = 30) {
  if (!date) return null
  const days = daysUntil(date)
  return days < 0 ? 'late' : days <= limit ? 'soon' : null
}

/** Where one revision stands, for whoever is about to use it. */
export function standing(version, state) {
  if (version.in_force) return { label: 'Em vigor', tone: 'ok', text: 'em vigor' }
  if (!version.approved_at) return version.working ? { label: 'Em preparação', tone: 'neutral', text: 'em preparação, ainda não pode ser usada' } : { text: 'nunca aprovada' }
  if (version.working && state === 'approved') return { label: 'Aprovada', tone: 'run', text: `aprovada, entra em vigor a ${formatDate(version.effective_at)}` }
  return { text: version.working ? 'deixou de ser usada' : 'já substituída' }
}

const onDay = date => (date ? formatDate(date) : '')
export function journey(document, versions, tasks = []) {
  const order = ['draft', 'in_review', 'approved', 'effective']
  const working = versions.find(version => version.working) ?? versions[0]
  const asked = tasks.filter(task => task.current ?? (!working || new Date(task.created_at) >= new Date(working.created_at)))
  const heard = asked.filter(task => task.status === 'completed').map(task => task.completed_at).sort().at(-1)
  const at = document.state === 'obsolete' ? order.length : order.indexOf(document.state)
  const steps = [
    { label: 'Rascunho', title: working?.creator, note: onDay(working?.created_at) },
    { label: 'Em revisão', title: document.state === 'in_review' ? (asked.length && asked.every(task => task.status === 'completed') ? 'Para aprovação' : 'A decorrer') : at > 1 ? (asked.length ? 'Concluída' : 'Sem pedido de parecer') : '', note: onDay(heard) },
    { label: 'Aprovado', title: working?.approver, note: onDay(working?.approved_at) },
    { label: document.state === 'obsolete' ? 'Obsoleto' : 'Em vigor', title: document.state === 'obsolete' ? 'Deixou de ser usado' : document.state === 'effective' ? 'Pode ser usado' : '', note: onDay(document.state === 'obsolete' ? document.obsolete_at : working?.effective_at) },
  ]
  return steps.map((step, index) => ({ ...step, state: document.state === 'effective' || index < at ? 'done' : index === at ? 'current' : 'todo' }))
}

/** The one thing this person can do next for this document. */
export function nextStep({ document, can, reading, tasks = [] }) {
  const open = tasks.filter(task => task.current !== false && ['pending', 'in_progress'].includes(task.status))
  const mine = open.find(task => task.mine)
  const old = document.in_force && document.in_force.revision_code !== document.revision ? ` A ${document.in_force.revision_code} continua em vigor até lá.` : ''
  if (document.state === 'archived') return { text: 'Está no arquivo e não pode ser usado.', actions: can.write && document.can_restore !== false ? ['restore'] : [] }
  if (document.state === 'obsolete') return { text: `Obsoleto desde ${formatDate(document.obsolete_at)}. Já não pode ser usado.`, actions: [] }
  if (mine && document.state === 'in_review') return { text: `Pediram a sua revisão${mine.due_date ? ` até ${formatDate(mine.due_date)}` : ''}. Leia a ${document.revision} e diga se pode ser aprovada.${old}`, actions: ['sendBack', can.approve && !document.requires_review && open.length === 1 ? 'approve' : 'agree'] }
  if (document.state === 'in_review' && document.requires_review) {
    const decision = !open.length && can.approve && document.can_decide
    const waiting = open.map(task => task.assignee ?? 'Pessoa removida').join(', ')
    const detail = open.length ? 'Faltam pareceres de ' + waiting + '.' : decision
      ? 'Todos os pareceres são favoráveis. Pode decidir sobre a ' + document.revision + '.'
      : 'A aguardar aprovação de ' + (document.designated_approver || 'quem gere o documento') + '.'
    return { text: detail + old, actions: decision ? ['sendBack', 'approve'] : can.approve ? ['sendBack'] : [] }
  }
  if (reading?.asked && !reading.mine) return { text: `Leia a revisão ${document.in_force.revision_code} e confirme que a compreendeu.`, actions: ['acknowledge'] }
  if (document.state === 'draft') {
    if (document.requires_review) return can.write ? { text: 'Confirme o conteúdo da ' + document.revision + ' e escolha quem revê e quem aprova.' + old, actions: ['submit'] } : null
    return can.write ? { text: `A ${document.revision} é um rascunho: peça uma revisão${can.approve ? ' ou aprove-a' : ''} para poder ser usada.${old}`, actions: can.approve ? ['submit', 'approve'] : ['submit'] } : null
  }
  if (document.state === 'in_review') {
    const waiting = open.map(task => task.assignee).filter(Boolean)
    if (can.approve) return { text: `${waiting.length ? `À espera da opinião de ${waiting.join(' e ')}.` : `A ${document.revision} está pronta para decisão.`}${old}`, actions: open.length ? ['sendBack'] : ['sendBack', 'approve'] }
    return { text: waiting.length ? `À espera da opinião de ${waiting.join(' e ')}.${old}` : `À espera de aprovação.${old}`, actions: [] }
  }
  if (document.state === 'approved') return { text: `A ${document.revision} está aprovada e entra em vigor a ${formatDate(document.effective_at)}.${old}`, actions: can.approve ? ['sendBack'] : [] }
  const due = reviewDue(document.review_due_at)
  if (due && can.approve) return { text: due === 'late' ? `A revisão periódica está em atraso desde ${formatDate(document.review_due_at)}. Releia e confirme, ou carregue uma nova revisão.` : `Tem de ser revisto até ${formatDate(document.review_due_at)}.`, actions: ['revise', 'reviewed'] }
  return null
}

/** Decisions always carry the identity of the edition visible when the form opened. */
export function revisionGuard(document, issued = false) {
  return {
    context_lab_id: document.lab_id,
    control_revision: document.control_revision,
    version_id: issued ? document.in_force?.id : document.version_id,
  }
}

export function previewStep(step, document, shown, readOnly = false) {
  if (readOnly || !step) return null
  const working = step.actions.some(action => ['submit', 'agree', 'sendBack', 'approve'].includes(action))
  const issued = step.actions.some(action => ['acknowledge', 'reviewed'].includes(action))
  const wanted = working ? document.version_id : issued ? document.in_force?.id : null
  if (wanted && wanted !== shown?.id) {
    const revision = working ? document.revision : document.in_force.revision_code
    return { text: 'Está a consultar a ' + shown?.revision_code + '. Abra a ' + revision + ' antes de continuar.', actions: ['show'], version: wanted, revision }
  }
  return step
}

export function recipients(document, people, deliveries, reading) {
  const excluded = new Set([document.operator_id, ...deliveries.filter(copy => copy.active).map(copy => copy.user_id)])
  for (const person of reading?.people ?? []) if (person.at) excluded.add(person.id)
  for (const copy of deliveries) if (copy.version_id === document.in_force?.id && copy.confirmed_at) excluded.add(copy.user_id)
  return people.filter(person => !excluded.has(person.id))
}

export function draftFilename(title) {
  const clean = title.trim().replace(/\.txt$/i, '').trim()
  return !clean || /^[.]/.test(clean) || /[/\\\u0000-\u001f]/.test(clean) || new TextEncoder().encode(clean).length > 240 ? null : clean + '.txt'
}

export const procedureTemplate = ['Objectivo', 'Âmbito', 'Responsabilidades', 'Procedimento', 'Registos e referências']
  .map((label, index) => (index + 1) + '. ' + label + '\n').join('\n\n')

/** A proposed recipient list for the next release. Reissuing still requires an explicit decision. */
export function previousRecipients(document, deliveries, available) {
  const prior = deliveries.filter(copy => copy.version_id !== document.in_force?.id && !copy.withdrawn_at)
    .sort((a, b) => b.revision.localeCompare(a.revision, 'pt', { numeric: true }))
  const revision = prior[0]?.revision
  const ids = new Set(prior.filter(copy => copy.revision === revision && copy.eligible).map(copy => copy.user_id))
  return { revision, ids: available.filter(person => ids.has(person.id)).map(person => person.id) }
}
