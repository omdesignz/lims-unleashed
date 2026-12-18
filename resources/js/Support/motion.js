import { animate } from 'motion'

/**
 * Plano's motion presets, built on Motion (motion.dev). Movement uses springs so
 * an interrupted animation carries its velocity into the next one; nothing moves
 * for people who ask the system for reduced motion.
 */
export const springs = {
  /** Blocks travelling to a new place in a layout. */
  layout: { type: 'spring', visualDuration: 0.32, bounce: 0.12 },
  /** Small feedback: lifting a block, a toolbar arriving. */
  snappy: { type: 'spring', visualDuration: 0.2, bounce: 0 },
}

export function prefersReducedMotion() {
  return typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches === true
}

const running = new WeakMap()

/** Stops a running Motion animation on the element and clears what it left behind. */
export function settle(element) {
  running.get(element)?.stop()
  running.delete(element)
  element.style.transform = ''
}

/**
 * Animates the elements from where they are drawn now to where `update` puts
 * them (FLIP). `update` may be async, e.g. a Vue state change and nextTick().
 * `beforeAnimate` runs once the new layout is in place, before anything moves:
 * the place to scroll an element into view, so no running offset skews it.
 *
 * @param {HTMLElement[]|(() => HTMLElement[])} elements
 * @param {() => void|Promise<void>} update
 * @param {{ transition?: object, beforeAnimate?: () => void }} [options]
 */
export async function animateReflow(elements, update, { transition = springs.layout, beforeAnimate } = {}) {
  const list = () => (typeof elements === 'function' ? elements() : elements)
  const before = new Map(list().map((element) => [element, element.getBoundingClientRect()]))

  await update()
  beforeAnimate?.()
  if (prefersReducedMotion()) return

  for (const element of list()) {
    const from = before.get(element)
    if (!from) continue
    settle(element)
    const to = element.getBoundingClientRect()
    const x = from.left - to.left
    const y = from.top - to.top
    if (Math.abs(x) < 0.5 && Math.abs(y) < 0.5) continue
    const controls = animate(element, { x: [x, 0], y: [y, 0] }, transition)
    running.set(element, controls)
    controls.finished.then(() => {
      if (running.get(element) === controls) settle(element)
    }).catch(() => {})
  }
}

/** A short entrance for something that has just appeared, such as a toolbar. */
export function animateEntrance(element, { y = -4 } = {}) {
  if (!element || prefersReducedMotion()) return
  animate(element, { opacity: [0, 1], y: [y, 0] }, springs.snappy)
}
