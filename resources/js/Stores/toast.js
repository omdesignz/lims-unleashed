import { reactive } from 'vue'

let nextToastId = 1

const severityFrom = (toast) => {
  const value = String(toast?.variant || toast?.type || toast?.priority || 'info').toLowerCase()

  if (value.includes('urgent') || value.includes('error') || value.includes('failed')) return 'error'
  if (value.includes('high') || value.includes('warning') || value.includes('alert')) return 'warning'
  if (value.includes('success') || value.includes('approved') || value.includes('completed')) return 'success'

  return 'info'
}

const defaultDuration = (variant, priority) => {
  if (priority === 'urgent') return 0
  if (variant === 'error') return 10000
  if (variant === 'warning') return 8000
  return 6000
}

export default reactive({
  items: [],

  success(message) { return this.add({ variant: 'success', title: message }) },
  error(message) { return this.add({ variant: 'error', title: message }) },
  warning(message) { return this.add({ variant: 'warning', title: message }) },
  info(message) { return this.add({ variant: 'info', title: message }) },

  add(input = {}) {
    const variant = severityFrom(input)
    const priority = input.priority || 'normal'
    const fingerprint = input.dedupeKey || [variant, input.key, input.title, input.message, input.action_url || input.actionUrl].filter(Boolean).join('|')
    const existing = fingerprint ? this.items.find((item) => item.fingerprint === fingerprint) : null
    const title = input.title && input.title !== 'Notificação' ? input.title : input.message
    const normalized = {
      ...input,
      variant,
      priority,
      title: title || (variant === 'error' ? 'Atenção necessária' : 'Actualização operacional'),
      message: input.message === title ? '' : input.message || '',
      duration: input.duration ?? defaultDuration(variant, priority),
      fingerprint,
      receivedAt: input.receivedAt || new Date().toISOString(),
    }

    if (existing) {
      if (existing.notificationSession) return existing.id
      Object.assign(existing, normalized, { id: existing.id, generation: existing.generation + 1 })
      return existing.id
    }

    const id = nextToastId++
    const item = { ...normalized, id, generation: 0 }
    // Only two cards are mounted. Preserve their timers and queue the rest of a burst.
    if (item.notificationSession || this.items.some(entry => entry.notificationSession)) {
      if (item.priority === 'urgent') this.items.splice(2, 0, item)
      else this.items.push(item)
      return id
    }
    this.items.unshift(item)
    this.items.sort((a, b) => Number(b.priority === 'urgent') - Number(a.priority === 'urgent'))
    this.items.splice(5)

    return id
  },

  remove(id) {
    const index = this.items.findIndex((item) => item.id === id)
    if (index >= 0) this.items.splice(index, 1)
  },

  clearNotifications(session, ids) {
    if (session) this.items = this.items.filter(item =>
      item.notificationSession !== session || (ids && !ids.has(item.dedupeKey)),
    )
  },

  clear() {
    this.items.splice(0)
  },
})
