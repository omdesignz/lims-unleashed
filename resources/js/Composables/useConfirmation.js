import { onBeforeUnmount, shallowRef } from 'vue'

export function useConfirmation() {
  const decision = shallowRef(null)

  function confirm(options) {
    if (decision.value) return Promise.resolve(false)
    return new Promise(resolve => {
      const finish = accepted => {
        decision.value = null
        resolve(accepted)
      }
      decision.value = {
        variant: 'question',
        ...options,
        onConfirmed: () => finish(true),
        onCanceled: () => finish(false),
      }
    })
  }

  onBeforeUnmount(() => decision.value?.onCanceled())
  return { decision, confirm }
}
