import { toNumber } from './calibration.mjs'

const normalized = value => String(value ?? '').normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().trim()

export const queues = {
  all: () => true,
  review: item => Boolean(item.pending.length || item.returned.length),
  investigate: item => Boolean(item.alerts.length),
  due: item => item.status !== 'retired' && item.days_left !== null && item.days_left <= 60,
  blocked: item => item.status !== 'retired' && Boolean(item.problem),
  ready: item => !item.problem,
}

export function matchesStandard(item, query, discipline) {
  if (discipline && item.discipline !== discipline) return false
  const text = normalized([item.code, item.name, item.serial_number, item.unit, item.certificate?.number,
    item.certificate?.issuer, ...Object.values(item.search_terms ?? {})].join(' '))
  return normalized(query).split(/\s+/).every(term => text.includes(term))
}

export function priority(item) {
  if (item.alerts.length) return 0
  if (item.returned.length || item.pending.length) return 1
  if (item.status === 'retired') return 5
  if (item.problem) return 2
  if (item.days_left !== null && item.days_left <= 60) return 3
  return 4
}

export function focusCertificate(item, filter, query = '') {
  const local = normalized([item.code, item.name, item.unit, item.serial_number].join(' '))
  const terms = normalized(query).split(/\s+/).filter(term => term && !local.includes(term))
  if (terms.length) {
    const matches = text => terms.every(term => normalized(text).includes(term))
    const papers = Object.entries(item.search_terms ?? {})
    if (!matches(item.search_terms?.[item.certificate?.id])) {
      const match = papers.find(([, text]) => matches(text))
      if (match) return Number(match[0])
    }
  }
  if (filter === 'review') return item.returned[0] ?? item.pending[0]
  if (filter === 'due' || filter === 'ready') return item.certificate?.id
  return item.alerts[0] ?? item.returned[0] ?? item.pending[0] ?? item.certificate?.id
}

export function decisionLabel(certificate, decisions) {
  if (certificate.issues?.some(issue => !issue.verified_at)) return 'Em investigação'
  if (certificate.blocked && ['approved', 'legacy'].includes(certificate.decision)) return 'Cadeia suspensa'
  return decisions[certificate.decision]
}

export const decisionTone = ({ decision, blocked }) => blocked ? 'bad' : ({
  pending: 'wait', approved: 'ok', returned: 'bad', withdrawn: 'bad', legacy: 'neutral', cancelled: 'neutral',
})[decision] ?? 'neutral'

export const figure = value => value == null ? '' : String(value).replace('.', ',')
export const blankPoint = () => ({ nominal: '', mark: '', value: '', uncertainty: '' })

/** Fill blanks and previously imported values without replacing a technician's own notes. */
export function equipmentIdentity(form, item, previous = null) {
  const values = { code: 'code', name: 'name', manufacturer: 'brand', model: 'model', serial_number: 'serial_number' }
  return Object.fromEntries(Object.entries(values)
    .filter(([key, source]) => !form[key] || form[key] === previous?.[source])
    .map(([key, source]) => [key, item[source] ?? '']))
}

export function certificateDraft(existing, previous) {
  const values = existing?.values ?? previous?.values ?? []
  return {
    number: existing?.number ?? '', issuer: existing?.issuer ?? '', accreditation: existing?.accreditation ?? '',
    calibrated_at: existing?.calibrated_at ?? '', due_at: existing?.due_at ?? '',
    origin: existing?.origin ?? 'external', method: existing?.method ?? '', reference: existing?.reference ?? '',
    source_certificate_id: existing?.source_certificate_id ?? null,
    parent_ids: existing?.origin === 'comparison' ? [...existing.chain[0].parent_ids] : [],
    evidence_reference: existing?.evidence_reference ?? '', attachment: null,
    coverage_factor: figure(existing?.coverage_factor), drift: figure(existing?.drift), notes: existing?.notes ?? '',
    values: values.length ? values.map(row => ({
      nominal: figure(row.nominal), mark: row.mark ?? '',
      value: existing ? figure(row.value) : '', uncertainty: existing ? figure(row.uncertainty) : '',
    })) : [blankPoint()],
  }
}

export function publishedSeries(group) {
  return {
    coverage_factor: figure(group?.coverage_factor),
    values: group ? group.values.map(row => ({
      nominal: figure(row.nominal), value: figure(row.value), uncertainty: figure(row.uncertainty), mark: '',
    })) : [blankPoint()],
  }
}

/** A pasted block is accepted in full. An ambiguous row must not shift later readings to another point. */
export function pastedPoints(input, pieces) {
  if (!input.includes('\t')) return null
  return input.trimEnd().split(/\r?\n/).map((line, index) => {
    const cells = line.split('\t').map(cell => cell.trim())
    const hasMark = pieces && cells.length === 4
    const [nominal, value, uncertainty] = hasMark ? [cells[0], cells[2], cells[3]] : cells
    if ((!hasMark && cells.length !== 3) || toNumber(nominal) === null || toNumber(value) === null || !(toNumber(uncertainty) > 0)) {
      throw new Error('Reveja a linha ' + (index + 1) + '. Indique o nominal, o valor certificado e uma incerteza positiva.')
    }
    return { nominal, mark: hasMark ? cells[1] : '', value, uncertainty }
  })
}

export function referenceOptions(records, exclude = null, discipline = null) {
  return records.filter(item => item.certificate && !item.problem && item.id !== exclude
    && (!discipline || discipline === 'other' || discipline === item.discipline || item.discipline === 'other')
    && (!exclude || !item.chain.some(node => node.standard_id === exclude)))
    .map(item => ({ value: item.certificate.id, label: [item.code, item.name, item.certificate.number].join(' · '), item }))
}

export function chainRows(nodes) {
  const byId = new Map(nodes.map(node => [node.id, node]))
  return nodes.map((node, index) => ({
    ...node, index: index + 1,
    parents: node.parent_ids.map(id => byId.get(id)).filter(Boolean),
    usedBy: nodes.filter(candidate => candidate.parent_ids.includes(node.id)).map(candidate => candidate.code),
  }))
}

export function usageFor(usage, jobs, certificate) {
  const children = usage.children.filter(child => child.roots.includes(certificate))
  const ids = new Set([certificate, ...children.map(child => child.id)])
  const match = row => ids.has(row.reference_id)
  const versions = usage.issued.filter(match)
  const jobIds = new Set([...usage.jobs.filter(match), ...versions].map(row => row.job_id))
  return {
    children, lots: usage.lots.filter(match), equipment: usage.equipment.filter(match),
    ...(usage.materials ? { materials: usage.materials.filter(match) } : {}),
    ...(usage.reagents ? { reagents: usage.reagents.filter(match) } : {}),
    jobs: jobs.filter(job => jobIds.has(job.id)).map(job => ({
      ...job,
      versions: [...new Map(versions.filter(row => row.job_id === job.id).map(row => [row.id, row])).values()],
    })),
  }
}

export async function fetchReferences(url, date, signal) {
  const response = await fetch(url + '?on=' + encodeURIComponent(date), { headers: { Accept: 'application/json' }, signal })
  if (!response.ok) throw new Error('Não foi possível consultar os padrões nesta data.')
  return response.json()
}
