<script setup>
import ToastListItem from '@/Components/toast-list-item.vue'
import toast from '@/Stores/toast'
import { usePage } from '@inertiajs/vue3'
import { nextTick, ref, watch, watchPostEffect } from 'vue'

const page = usePage()
const stack = ref(null)
let priorFocus

watch(() => page.flash?.toast, item => {
  if (item) toast.add(item)
}, { immediate: true })

watchPostEffect(() => {
  if (stack.value?.isConnected) stack.value.showPopover?.()
})

function rememberFocus({ relatedTarget }) {
  if (relatedTarget instanceof HTMLElement && !stack.value.contains(relatedTarget)) priorFocus = relatedTarget
}

async function dismiss(id, button) {
  const restoreFocus = button === document.activeElement
  toast.remove(id)
  if (!restoreFocus) return
  await nextTick()
  const next = stack.value?.querySelector('[data-toast-close]') ?? priorFocus
  if (next?.isConnected) next.focus({ preventScroll: true })
}
</script>

<template>
  <div
    v-if="toast.items.length"
    ref="stack"
    popover="manual"
    role="region"
    aria-label="Avisos"
    class="pointer-events-none fixed inset-x-0 top-auto bottom-[var(--bottombar-height)] z-[90] m-0 flex w-full justify-center overflow-visible border-0 bg-transparent p-2 md:bottom-4 md:justify-end md:px-6"
    @focusin="rememberFocus"
  >
    <div class="flex w-full max-w-[26rem] flex-col items-stretch gap-2">
      <TransitionGroup
        enter-from-class="motion-safe:translate-y-1"
        enter-active-class="motion-safe:transition-transform duration-150 ease-out"
        move-class="motion-safe:transition-transform duration-150 ease-out"
        @leave="(_card, done) => done()"
      >
        <ToastListItem
          v-for="item in toast.items.slice(0, 2)"
          :key="`${item.id}:${item.generation}`"
          :item="item"
          @remove="dismiss(item.id, $event)"
        />
      </TransitionGroup>
    </div>
  </div>
</template>
