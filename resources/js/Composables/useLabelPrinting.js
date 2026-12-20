import { ref } from 'vue'

/** Sends labels to the print sheet and opens the PDF, ready for the printer. */
export function useLabelPrinting() {
  const processing = ref(false)
  const errors = ref({})

  async function print(items, settings) {
    if (processing.value || !items.length) return false
    processing.value = true
    errors.value = {}
    // Opened on the click itself; a browser blocks a tab opened after the answer.
    const tab = window.open('', '_blank')
    try {
      const response = await fetch(route('vap_labels.print-sheet'), {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json, application/pdf',
          'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
        },
        body: JSON.stringify({ ...settings, items, columns: Number(settings.columns) || 0, rows: Number(settings.rows) || 0, start_at: Number(settings.start_at) || 1 }),
      })
      if (!response.ok || !response.headers.get('Content-Type')?.includes('application/pdf')) {
        const body = await response.json().catch(() => ({}))
        errors.value = body.errors
          ? Object.fromEntries(Object.entries(body.errors).map(([field, messages]) => [field, [messages].flat()[0]]))
          : { request: 'Não foi possível preparar a impressão. A selecção foi mantida; tente novamente.' }
        tab?.close()
        return false
      }
      const url = URL.createObjectURL(await response.blob())
      if (tab) tab.location.href = url
      else window.location.assign(url)
      // The viewer needs the address for as long as its tab loads it.
      setTimeout(() => URL.revokeObjectURL(url), 60_000)
      return true
    } catch {
      tab?.close()
      errors.value = { request: 'Falha de ligação. A selecção foi mantida; tente novamente.' }
      return false
    } finally {
      processing.value = false
    }
  }

  return { print, processing, errors }
}
