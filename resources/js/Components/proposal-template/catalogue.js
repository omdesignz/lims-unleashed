import { trans } from 'laravel-vue-i18n'

const translationKeys = {
  general: 'lims.general.labels.vap_proposal_templates.categories.general',
  compliance: 'lims.general.labels.vap_proposal_templates.categories.compliance',
  'field-services': 'lims.general.labels.vap_proposal_templates.categories.field_services',
  chemical: 'lims.general.labels.vap_proposal_templates.categories.chemical',
  microbiology: 'lims.general.labels.vap_proposal_templates.categories.microbiology',
  physical: 'lims.general.labels.vap_proposal_templates.categories.physical',
  environmental: 'lims.general.labels.vap_proposal_templates.categories.environmental',
  food: 'lims.general.labels.vap_proposal_templates.categories.food',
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
