import { computed, ref, toValue, watch } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { normalizeOrder, sameOrder } from '@/Support/dashboardLayout'

async function send(method, dashboard, body = null) {
  const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
  const response = await fetch(`/user/dashboard-layouts/${encodeURIComponent(dashboard)}`, {
    method,
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      ...(token ? { 'X-CSRF-TOKEN': token } : {}),
    },
    credentials: 'same-origin',
    body: body ? JSON.stringify(body) : null,
  })

  if (!response.ok) throw new Error(`Layout not saved (${response.status})`)
}

/**
 * The order a person gave one dashboard's blocks, saved to their account.
 *
 * @param {string} dashboard a key the server knows (App\Enums\DashboardLayout)
 * @param {import('vue').MaybeRefOrGetter<string[]>} keys the blocks shown now, in default order
 */
export function useDashboardLayout(dashboard, keys) {
  const page = usePage()
  const saved = computed(() => page.props.auth?.user?.dashboard_layouts?.[dashboard] ?? null)
  const order = ref(normalizeOrder(saved.value, toValue(keys)))
  const isCustomised = ref(Array.isArray(saved.value))
  const saveError = ref('')

  watch(() => [saved.value, toValue(keys)], ([stored, available]) => {
    const next = normalizeOrder(isCustomised.value ? order.value : stored, available)
    if (!sameOrder(next, order.value)) order.value = next
  }, { deep: true })

  async function save(next) {
    order.value = next
    isCustomised.value = true
    saveError.value = ''
    try {
      await send('PUT', dashboard, { order: next })
    } catch {
      saveError.value = 'Não foi possível guardar a disposição. A ordem mantém-se até sair da página.'
    }
  }

  async function reset() {
    order.value = [...toValue(keys)]
    isCustomised.value = false
    saveError.value = ''
    try {
      await send('DELETE', dashboard)
    } catch {
      saveError.value = 'Não foi possível repor a disposição inicial.'
    }
  }

  return { order, isCustomised, saveError, save, reset }
}
