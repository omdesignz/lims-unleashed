<template>
  <TransitionRoot as="template" :show="show" @after-leave="afterLeave">
    <Dialog as="div" class="fixed inset-0 z-50" @close="close">
      <!-- Backdrop -->
      <TransitionChild
        as="template"
        enter="ease-out motion-safe:duration-150"
        enter-from="opacity-0"
        enter-to="opacity-100"
        leave="ease-out motion-safe:duration-100"
        leave-from="opacity-100"
        leave-to="opacity-0"
      >
        <div class="ds-modal-backdrop absolute inset-0 motion-safe:transition-opacity" />
      </TransitionChild>

      <div class="absolute inset-0 z-10 overflow-y-auto" scroll-region>
        <div class="flex min-h-full items-end justify-center p-4 text-center sm:items-center sm:p-6">
          <TransitionChild
            as="template"
            enter="motion-safe:duration-150 ease-out"
            enter-from="motion-safe:translate-y-1"
            enter-to="translate-y-0"
            leave="motion-safe:duration-150 ease-out"
            leave-from="translate-y-0"
            leave-to="motion-safe:translate-y-1"
          >
            <DialogPanel
              class="ds-modal-panel relative w-full overflow-hidden text-left motion-safe:transition-transform sm:my-8"
              :class="maxWidthClass"
            >
              <slot />
            </DialogPanel>
          </TransitionChild>
        </div>
      </div>
    </Dialog>
  </TransitionRoot>
</template>

<script setup>
import { computed, nextTick, onUnmounted, watch } from 'vue'
import { Dialog, DialogPanel, TransitionChild, TransitionRoot } from '@headlessui/vue'

const props = defineProps({
  show: {
    type: Boolean,
    default: false,
  },
  maxWidth: {
    type: String,
    default: '2xl',
  },
  closeable: {
    type: Boolean,
    default: true,
  },
})

const emit = defineEmits(['close', 'after-leave'])

let opener
watch(() => props.show, visible => {
  if (visible) opener = globalThis.document?.activeElement
}, { immediate: true })

function restoreFocus() {
  const target = opener
  opener = null
  nextTick(() => {
    if (target?.isConnected && document.activeElement === document.body) target.focus({ preventScroll: true })
  })
}

onUnmounted(restoreFocus)

function afterLeave() {
  restoreFocus()
  emit('after-leave')
}

const close = () => {
  if (props.closeable) {
    emit('close')
  }
}

const maxWidthClass = computed(() => ({
  sm: 'sm:max-w-sm',
  md: 'sm:max-w-md',
  lg: 'sm:max-w-lg',
  xl: 'sm:max-w-xl',
  '2xl': 'sm:max-w-2xl sm:w-full',
  '3xl': 'sm:max-w-3xl sm:w-full',
  '4xl': 'sm:max-w-4xl sm:w-full',
  '5xl': 'sm:max-w-5xl sm:w-full',
  '6xl': 'sm:max-w-6xl sm:w-full',
  full: 'sm:w-full',
}[props.maxWidth]))
</script>
