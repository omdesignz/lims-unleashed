import { ref, watch } from 'vue'

/** Settle a scanner's Enter only for a successful, still-current search. */
export function useRecordSearch(query, { endpoint, delay = 180, fetcher = (...args) => fetch(...args) }) {
    const groups = ref([])
    const searching = ref(false)
    const failed = ref(false)
    let pending = Promise.resolve(true)

    watch(query, (value, previous, onCleanup) => {
        const term = String(value ?? '').trim()
        groups.value = []
        failed.value = false
        searching.value = term.length >= 2
        if (!searching.value) {
            pending = Promise.resolve(true)
            return
        }

        pending = new Promise(resolve => {
            const controller = new AbortController()
            const { signal } = controller
            const timer = setTimeout(async () => {
                try {
                    const response = await fetcher(`${endpoint()}?q=${encodeURIComponent(term)}`, {
                        credentials: 'same-origin',
                        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                        signal,
                    })
                    const results = response.ok ? (await response.json()).groups : null
                    if (signal.aborted) return
                    failed.value = !Array.isArray(results)
                    if (!failed.value) groups.value = results
                } catch {
                    if (!signal.aborted) failed.value = true
                } finally {
                    if (!signal.aborted) {
                        searching.value = false
                        resolve(!failed.value)
                    }
                }
            }, delay)

            onCleanup(() => {
                clearTimeout(timer)
                controller.abort()
                resolve(false)
            })
        })
    }, { flush: 'sync' })

    return { groups, searching, failed, settle: () => pending }
}
