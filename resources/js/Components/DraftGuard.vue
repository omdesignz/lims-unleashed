<script setup>
import { onBeforeUnmount, onMounted, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import { useConfirmation } from '@/Composables/useConfirmation'

const props = defineProps({ dirty: Boolean })
const { decision, confirm } = useConfirmation()

function warnBeforeUnload(event) {
  event.preventDefault()
  event.returnValue = true
}

onMounted(() => {
  watch(() => props.dirty, (dirty, _, cleanup) => {
    if (!dirty) return
    window.addEventListener('beforeunload', warnBeforeUnload)
    cleanup(() => window.removeEventListener('beforeunload', warnBeforeUnload))
  }, { immediate: true })
})

let approved = false
const unsubscribe = router.on('before', event => {
  const visit = event.detail.visit
  if (event.defaultPrevented || approved || !props.dirty || visit.prefetch) return
  if (visit.method !== 'get' && visit.preserveState !== false) return
  if (visit.preserveState && visit.url.href === window.location.href) return

  event.preventDefault()
  confirm({
    variant: 'warning',
    title: 'Sair sem guardar?',
    description: 'As alterações feitas neste formulário serão descartadas.',
    confirm: 'Sair sem guardar',
    cancel: 'Continuar a editar',
  }).then(leave => {
    if (!leave) return
    approved = true
    router.visit(visit.url, visit)
    approved = false
  })
})

onBeforeUnmount(unsubscribe)
</script>

<template>
  <ConfirmDialog v-if="decision" v-bind="decision" />
</template>
