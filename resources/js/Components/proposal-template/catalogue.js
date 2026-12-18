import { trans } from 'laravel-vue-i18n'

const translationKeys = {
  general: 'gestlab.general.labels.vap_proposal_templates.categories.general',
  compliance: 'gestlab.general.labels.vap_proposal_templates.categories.compliance',
  'field-services': 'gestlab.general.labels.vap_proposal_templates.categories.field_services',
  chemical: 'gestlab.general.labels.vap_proposal_templates.categories.chemical',
  microbiology: 'gestlab.general.labels.vap_proposal_templates.categories.microbiology',
  physical: 'gestlab.general.labels.vap_proposal_templates.categories.physical',
  environmental: 'gestlab.general.labels.vap_proposal_templates.categories.environmental',
  food: 'gestlab.general.labels.vap_proposal_templates.categories.food',
}

export const categories = Object.keys(translationKeys)

export function getCategoryLabel(category) {
  if (category && !Object.hasOwn(translationKeys, category)) return category
  return trans(translationKeys[category] || translationKeys.general)
}

export function acceptanceRate(accepted, proposals) {
  if (!Number(proposals)) return '—'
  return (accepted / proposals).toLocaleString('pt-AO', { style: 'percent', maximumFractionDigits: 1 })
}
