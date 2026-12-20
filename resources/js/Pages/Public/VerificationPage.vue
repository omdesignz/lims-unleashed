<script setup>
import { computed } from 'vue'
import { Head, usePage } from '@inertiajs/vue3'
import BrandMark from '@/Components/brand/BrandMark.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'

/** What someone outside the laboratory sees after scanning the code on a document. */
defineProps({
  title: { type: String, required: true },
  state: { type: Object, required: true },
  facts: { type: Array, default: () => [] },
  note: { type: String, default: '' },
})
const branding = computed(() => usePage().props.settings)
const brandName = computed(() => branding.value?.app_name || 'LIMS Unleashed')
</script>

<template>
  <div class="min-h-screen bg-[var(--pl-bg)] text-[var(--pl-fg)]">
    <Head :title="title" />
    <main class="mx-auto grid max-w-xl gap-8 px-6 py-12 sm:py-20">
      <p class="flex items-center gap-3 font-semibold"><BrandMark :src="branding?.logo_url" :width="56" /> {{ brandName }}</p>
      <div class="grid justify-items-start gap-3"><StatusChip :tone="state.tone">{{ state.chip }}</StatusChip><h1 class="pl-d2">{{ state.title }}</h1><p class="text-[var(--pl-muted)]">{{ state.text }}</p></div>
      <dl v-if="facts.length" class="pl-facts border-t border-[var(--pl-line)]"><div v-for="[label, value] in facts" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd>{{ value }}</dd></div></dl>
      <p v-if="note && facts.length" class="text-sm text-[var(--pl-muted)]">{{ note }}</p>
    </main>
  </div>
</template>
