import { onScopeDispose, ref } from 'vue'
import toast from '../Stores/toast.js'

export function useClipboardFeedback({ success, failure } = {}) {
  const copied = ref(false)
  let attempt = 0
  let timeout

  async function copy(value, key = true) {
    const current = ++attempt
    clearTimeout(timeout)
    copied.value = false
    if (!value) return false
    try {
      await navigator.clipboard.writeText(value)
    } catch {
      if (current === attempt) toast.error(failure || 'Não foi possível copiar. Seleccione o texto e copie manualmente.')
      return false
    }
    if (current !== attempt) return false
    copied.value = key
    if (success) toast.success(success)
    timeout = setTimeout(() => { copied.value = false }, 2000)
    return true
  }

  onScopeDispose(() => {
    attempt++
    clearTimeout(timeout)
  })

  return { copy, copied }
}
