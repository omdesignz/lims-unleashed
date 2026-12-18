export function notificationTarget(data, origin = window.location.origin) {
    const target = data?.action_url || data?.need_url || data?.analysis_url || data?.collection_url || data?.worksheet_url || data?.url
    if (!target || !URL.canParse(target, origin)) return null
    const url = new URL(target, origin)
    return url.origin === origin && ['http:', 'https:'].includes(url.protocol) && !url.username && !url.password ? url.href : null
}

// Reverb can deliver the same ID more than once. Only the scoped database
// response can decide whether a message is still unread or even visible.
export function notificationInbox({ userId, session, endpoint, currentPage, update, notify, discard, invalidate }) {
    const prefix = `lims.notifications.${userId}.`
    const storageKey = prefix + session
    const displayed = new Set()
    const controller = new AbortController()
    const { signal } = controller
    const queued = new Set()
    const waitingForStorage = new Set()
    const changes = window.BroadcastChannel ? new window.BroadcastChannel(storageKey) : null
    let storage
    let presenting = false
    let acquiring = false
    let release
    let synchronized = false
    let running = false
    let changed = false
    let timer
    let backoff = 0

    // One visible tab presents alerts. Every tab still maintains its own badge and inbox.
    function present() {
        acquiring = false
        if (document.hidden || signal.aborted) return
        presenting = true
        try {
            storage = window.localStorage ?? sessionStorage
            for (const key of Object.keys(storage)) {
                if (key.startsWith(prefix) && key !== storageKey) storage.removeItem(key)
            }
            for (const id of storage.getItem(storageKey)?.split(',') ?? []) displayed.add(id)
        } catch {
            // A restricted browser can still deduplicate within this document.
        }
        if (synchronized) refresh()
        return new Promise(resolve => { release = resolve })
    }

    function takeTurn() {
        if (document.hidden || acquiring || presenting || signal.aborted) return
        if (!window.navigator?.locks) return present()
        acquiring = true
        window.navigator.locks.request(storageKey, { signal }, present).catch(error => {
            if (!signal.aborted) {
                console.warn('Coordenação de avisos entre separadores indisponível.', error)
                present()
            }
        })
    }

    function giveUpTurn() {
        presenting = false
        if (queued.size) discard(queued)
        queued.clear()
        release?.()
        release = null
    }

    function deliver(message) {
        const { id } = message
        waitingForStorage.delete(id)
        if (!presenting || !id || displayed.has(id) || queued.has(id) || signal.aborted) return
        queued.add(id)
        notify(message, () => {
            if (signal.aborted || !queued.delete(id)) return
            displayed.add(id)
            try {
                storage?.setItem(storageKey, [...displayed].join(','))
            } catch {
                // Keep the in-memory record if tab storage is unavailable.
            }
        })
    }

    async function refresh() {
        if (signal.aborted) return
        changed = true
        if (running) return
        clearTimeout(timer)
        running = true
        let interrupted = false
        try {
            while (changed && !signal.aborted) {
                changed = false
                const page = currentPage()
                const obsolete = new Set(queued)
                const url = new URL(endpoint)
                if (page) url.searchParams.set('page', page)
                let next
                do {
                    if (next) url.searchParams.set('cursor', next)
                    const response = await fetch(url, {
                        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                        credentials: 'same-origin',
                        cache: 'no-store',
                        // WebKit otherwise cancels before pagehide, while this page can still schedule a sync.
                        keepalive: true,
                        signal,
                    })
                    if (signal.aborted) return
                    if ([401, 403, 409, 419].includes(response.status)) return invalidate()
                    if (!response.ok) throw new Error(`HTTP ${response.status}`)
                    const snapshot = await response.json()
                    if (signal.aborted) return
                    if (snapshot.user_id !== userId || snapshot.session !== session) return invalidate()
                    if (currentPage() !== page) changed = true
                    if (changed) break
                    for (const alert of snapshot.alerts) {
                        obsolete.delete(alert.id)
                        deliver(alert)
                    }
                    next = snapshot.next
                    if (!next) {
                        for (const id of obsolete) {
                            if (!queued.delete(id)) obsolete.delete(id)
                        }
                        if (obsolete.size) discard(obsolete)
                        synchronized = true
                        update(snapshot)
                    }
                } while (next && !signal.aborted)
            }
        } catch (error) {
            interrupted = true
            if (!signal.aborted) console.error('Não foi possível sincronizar as notificações.', error)
        } finally {
            running = false
            // Laravel can process the database and broadcast channels on different workers.
            // Reconcile an early frame without inventing an unread count or showing stale data.
            if (!signal.aborted && (interrupted || waitingForStorage.size) && backoff < 5) {
                timer = setTimeout(refresh, 400 * 2 ** backoff++)
            } else {
                waitingForStorage.clear()
                backoff = 0
            }
        }
    }

    function receive(message) {
        if (signal.aborted || !message.id || displayed.has(message.id) || queued.has(message.id)) return
        if (waitingForStorage.has(message.id)) return
        waitingForStorage.add(message.id)
        refresh()
    }

    takeTurn()
    changes?.addEventListener('message', refresh, { signal })
    window.addEventListener('online', refresh, { signal })
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) giveUpTurn()
        else {
            takeTurn()
            if (!presenting) refresh()
        }
    }, { signal })

    function stop() {
        clearTimeout(timer)
        controller.abort()
        changes?.close()
        giveUpTurn()
    }

    function pageChanged({ navigated, mutated }) {
        if (mutated) changes?.postMessage('inbox')
        if (navigated || mutated || running || queued.size) refresh()
    }

    return { receive, refresh, pageChanged, stop }
}
