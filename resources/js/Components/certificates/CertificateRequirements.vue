<script setup>
import { computed } from 'vue'
import { Check } from '@lucide/vue'
import { Link } from '@inertiajs/vue3'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { openRequirements } from '@/Support/certificates.mjs'
import { counted } from '@/Utils/presentation.mjs'

/** What ISO/IEC 17025 asks a report to carry: what is missing in full, what is there folded away. */
const props = defineProps({
  requirements: { type: Array, required: true },
  // Where each kind of gap is put right, for whoever may go there.
  places: { type: Object, default: () => ({}) },
})
const open = computed(() => openRequirements(props.requirements))
const missing = computed(() => open.value.filter(one => one.state === 'missing').length)
const met = computed(() => props.requirements.filter(one => one.state === 'ok'))
</script>

<template>
  <section class="pl-panel" aria-labelledby="requirements-title">
    <div class="pl-panel-head"><h2 id="requirements-title" class="pl-k">O que a ISO/IEC 17025 pede</h2><StatusChip :tone="missing ? 'bad' : open.length ? 'wait' : 'ok'">{{ missing ? counted(missing, 'em falta', 'em falta') : open.length ? counted(open.length, 'ponto a rever', 'pontos a rever') : 'Completo' }}</StatusChip></div>
    <ul v-if="open.length">
      <li v-for="one in open" :key="one.label" class="grid gap-x-4 gap-y-1 border-b border-[var(--pl-line)] p-4 text-sm sm:grid-cols-[minmax(0,1fr)_auto]">
        <div class="min-w-0"><p class="font-semibold">{{ one.label }} <span class="pl-num ml-1 text-xs font-normal text-[var(--pl-muted)]">{{ one.clause }}</span></p><p :class="one.state === 'missing' ? 'text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">{{ one.detail }}</p></div>
        <Link v-if="places[one.place]" :href="places[one.place].url" class="ds-link self-center">{{ places[one.place].label }}</Link>
      </li>
    </ul>
    <details v-if="met.length" class="px-4">
      <summary class="flex min-h-11 cursor-pointer items-center text-sm hover:text-[var(--pl-accent-text)]">{{ counted(met.length, 'ponto cumprido', 'pontos cumpridos') }}</summary>
      <ul class="grid gap-2 pb-4 text-sm"><li v-for="one in met" :key="one.label" class="flex items-center gap-2"><Check class="size-4 shrink-0 text-[var(--pl-ok)]" aria-hidden="true" />{{ one.label }}<span class="pl-num text-xs text-[var(--pl-muted)]">{{ one.clause }}</span></li></ul>
    </details>
  </section>
</template>
