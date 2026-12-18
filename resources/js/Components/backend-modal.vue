<script setup>
import { computed, defineAsyncComponent, ref, watch } from 'vue'
import { router, usePage } from '@inertiajs/vue3'

const pages = import.meta.glob('../Pages/**/*.vue')
const page = usePage()
const modal = computed(() => page.props._modal)
const name = computed(() => modal.value?.component)
const panel = computed(() => name.value && defineAsyncComponent(pages[`../Pages/${name.value}.vue`]))
const show = ref(true)
watch(name, () => { show.value = true })

function returnToRecord() {
  if (modal.value && !show.value) {
    router.visit(modal.value.baseUrl, { replace: true, preserveScroll: true })
  }
}
</script>

<template>
  <component
    :is="panel"
    v-if="panel"
    :key="modal.baseUrl"
    v-bind="modal.props"
    :show="show"
    @close="show = false"
    @after-leave="returnToRecord"
  />
</template>
