import { decisionNames, decisionTones } from './internalQualityControl.mjs'

export const materialCategories = {
  raw_material: 'Matéria-prima',
  ingredient: 'Ingrediente',
  packaging_material: 'Material de embalagem',
  intermediate: 'Produto intermédio',
  finished_product: 'Produto acabado',
  culture_medium: 'Meio de cultura',
  reagent: 'Reagente',
  other: 'Outro',
}

export const lotStates = {
  held: { label: 'Em quarentena', tone: 'wait' },
  released: { label: 'Libertado', tone: 'ok' },
  withdrawn: { label: 'Retirado', tone: 'neutral' },
}

/** A cancelled sample that had already rejected the lot still counts as a rejection. */
export function sampleState(sample) {
  if (sample.status === 'CANCELADO' && sample.decision !== 'rejected') return { label: 'Cancelada', tone: 'done' }
  if (!sample.decision || sample.decision === 'pending') return { label: 'Por decidir', tone: 'neutral' }
  return { label: decisionNames[sample.decision] ?? 'Por decidir', tone: decisionTones[sample.decision] ?? 'neutral' }
}

export function controlState(control) {
  if (control.samples.some(sample => sample.decision === 'rejected')) return { label: 'Rejeitado', tone: 'bad' }
  return control.block ? { label: 'Pendente', tone: 'wait' } : { label: 'Concluído', tone: 'ok' }
}

export function planState(plan) {
  if (!plan) return { label: 'Sem controlo', tone: 'neutral' }
  if (!plan.active) return { label: 'Suspenso', tone: 'neutral' }
  return plan.complete ? { label: 'Activo', tone: 'ok' } : { label: 'Incompleto', tone: 'bad' }
}

/** Each department signs its own sample, so the profiles are always read by department. */
export function byDepartment(profiles = []) {
  const groups = new Map()
  for (const profile of profiles) {
    const name = profile.department || 'Sem departamento'
    if (!groups.has(name)) groups.set(name, [])
    groups.get(name).push(profile)
  }
  return Array.from(groups, ([department, rows]) => ({ department, profiles: rows })).sort((a, b) => a.department.localeCompare(b.department, 'pt'))
}

/** What the form starts from: the saved plan, without the profiles that left the product's matrix. */
export function planDraft(plan, options, item = {}) {
  const product = options.products.find(row => row.id === plan?.product_id)
  const offered = new Set(product?.profiles.map(profile => profile.id))
  return {
    active: plan?.active ?? true,
    product_id: product?.id ?? null,
    customer_id: plan?.customer_id ?? options.default?.customer_id ?? null,
    warehouse_id: plan?.warehouse_id ?? options.default?.warehouse_id ?? null,
    profile_ids: (plan?.profile_ids ?? []).filter(id => offered.has(id)),
    material_category: plan?.material_category ?? (item.consumption_mode === 'reagent' ? 'reagent' : 'raw_material'),
    sampling_notes: plan?.sampling_notes ?? '',
  }
}

export function samplesNeeded(count) {
  if (!count) return 'Escolha pelo menos um perfil.'
  return count === 1 ? 'Cada lote cria 1 amostra.' : `Cada lote cria ${count} amostras, uma por departamento.`
}
