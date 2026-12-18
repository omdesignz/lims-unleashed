import { optionRows } from '@/Composables/useCommercialDocumentOptions'

export async function loadSelectOptions(path, query, setOptions, mapper = optionMappers.name, params = {}) {
  const url = new URL(path, window.location.origin)
  url.searchParams.set('q', query ?? '')
  Object.entries(params).forEach(([key, value]) => {
    if (value !== undefined && value !== null && value !== '') {
      url.searchParams.set(key, value)
    }
  })
  const response = await fetch(url, {
    credentials: 'same-origin',
    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
  })
  if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) {
    throw new Error('Não foi possível obter as opções.')
  }

  const options = optionRows(await response.json())
    .map(mapper)
    .filter(option => option?.value != null && option?.label)
  setOptions(options)
  return options
}

export const optionMappers = {
  address: item => ({ value: item.id, label: item.address }),
  code: item => ({ value: item.id, label: item.code }),
  name: item => ({ value: item.id, label: item.name }),
  numberPlate: item => ({ value: item.id, label: item.number_plate }),
}
