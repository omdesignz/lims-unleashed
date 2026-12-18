const disposals = new WeakMap()

// Headless UI owns focus, selection and dismissal. Only the open list moves
// above scrolling tables, sticky actions and panels that clip their children.
export const vFieldOptions = {
  mounted(list, { value }) {
    const control = value?.$el ?? value
    if (!control || !list.isConnected) return
    if (Object.hasOwn(HTMLElement.prototype, 'popover')) {
      list.popover = 'manual'
      list.showPopover()
      if (CSS.supports('anchor-name: --field') && CSS.supports('position-area: block-end')) {
        const name = '--' + list.id
        control.style.anchorName = name
        list.style.positionAnchor = name
        return
      }
    }

    const position = () => {
      const rect = control.getBoundingClientRect()
      const below = innerHeight - rect.bottom
      const above = below < 296 && rect.top > below
      Object.assign(list.style, {
        position: 'fixed', margin: '0', inset: 'auto', width: rect.width + 'px', left: rect.left + 'px',
        maxHeight: Math.min(288, Math.max(40, (above ? rect.top : below) - 8)) + 'px',
        top: above ? 'auto' : rect.bottom + 4 + 'px',
        bottom: above ? innerHeight - rect.top + 4 + 'px' : 'auto',
      })
    }
    position()
    const observer = new ResizeObserver(position)
    observer.observe(control)
    window.addEventListener('resize', position)
    window.addEventListener('scroll', position, true)
    disposals.set(list, () => {
      observer.disconnect()
      window.removeEventListener('resize', position)
      window.removeEventListener('scroll', position, true)
    })
  },
  unmounted(list) {
    disposals.get(list)?.()
    disposals.delete(list)
  },
}
