import { onBeforeUnmount, onMounted, ref } from 'vue'

/** The inner width of an element in pixels, 0 until it is laid out. */
export function useElementWidth(element) {
  const width = ref(0)
  let observer = null
  onMounted(() => {
    if (!element.value || typeof ResizeObserver === 'undefined') return
    observer = new ResizeObserver(([entry]) => { width.value = entry.contentRect.width })
    observer.observe(element.value)
  })
  onBeforeUnmount(() => observer?.disconnect())

  return width
}
