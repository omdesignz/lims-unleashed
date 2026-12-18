/**
 * Ordering rules for dashboards a person can rearrange. Pure functions, so the
 * grid component, the composable and the tests share one definition.
 */

/**
 * The order to show: the saved keys that still exist, then any block the saved
 * layout does not know yet, in the dashboard's default order.
 *
 * @param {string[]|null|undefined} saved
 * @param {string[]} keys the blocks available now, in default order
 * @returns {string[]}
 */
export function normalizeOrder(saved, keys) {
  const available = new Set(keys)
  const kept = []

  for (const key of Array.isArray(saved) ? saved : []) {
    if (available.has(key) && !kept.includes(key)) kept.push(key)
  }

  return [...kept, ...keys.filter((key) => !kept.includes(key))]
}

/** @returns {boolean} */
export function sameOrder(first, second) {
  return first.length === second.length && first.every((key, index) => key === second[index])
}

/**
 * Moves one block to a new index, counted in the order without that block.
 *
 * @returns {string[]}
 */
export function moveBlockTo(order, key, index) {
  const rest = order.filter((item) => item !== key)
  if (rest.length === order.length) return [...order]
  const target = Math.max(0, Math.min(index, rest.length))
  return [...rest.slice(0, target), key, ...rest.slice(target)]
}

/** Moves one block a number of places earlier (negative) or later (positive). */
export function moveBlock(order, key, offset) {
  const from = order.indexOf(key)
  if (from < 0) return [...order]
  return moveBlockTo(order, key, from + offset)
}

/**
 * Where a dragged block lands, as an index in the order without it.
 *
 * `slots` are the other blocks' layout boxes ({ left, top, width, height }) in
 * their current order. The pointer goes before the nearest block when it is
 * ahead of that block's middle in reading order: to its left on the same row,
 * or above it otherwise.
 *
 * @param {{ x: number, y: number }} pointer
 * @param {{ left: number, top: number, width: number, height: number }[]} slots
 * @returns {number}
 */
export function dropIndex(pointer, slots) {
  if (!slots.length) return 0

  let nearest = 0
  let nearestDistance = Infinity

  slots.forEach((slot, index) => {
    const dx = Math.max(slot.left - pointer.x, 0, pointer.x - (slot.left + slot.width))
    const dy = Math.max(slot.top - pointer.y, 0, pointer.y - (slot.top + slot.height))
    const distance = dx * dx + dy * dy
    if (distance < nearestDistance) {
      nearest = index
      nearestDistance = distance
    }
  })

  const slot = slots[nearest]
  const withinRow = pointer.y >= slot.top && pointer.y <= slot.top + slot.height
  const ahead = withinRow && slot.width < rowWidth(slots)
    ? pointer.x < slot.left + slot.width / 2
    : pointer.y < slot.top + slot.height / 2

  return ahead ? nearest : nearest + 1
}

function rowWidth(slots) {
  const left = Math.min(...slots.map((slot) => slot.left))
  const right = Math.max(...slots.map((slot) => slot.left + slot.width))
  return right - left - 1
}

/**
 * The words read out after a move, e.g. "Na sua bancada: posição 1 de 3."
 *
 * @returns {string}
 */
export function positionAnnouncement(label, order, key) {
  return `${label}: posição ${order.indexOf(key) + 1} de ${order.length}.`
}
