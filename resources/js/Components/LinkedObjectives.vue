<script setup>
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight } from '@lucide/vue'
import { periodName } from '@/Support/objectives.mjs'

defineProps({ items: { type: Array, required: true } })
</script>

<template>
  <section v-if="items.length" class="pl-panel min-w-0" aria-label="Objectivos associados">
    <header class="pl-panel-head"><h3 class="pl-k">Objectivos da qualidade</h3></header>
    <ul class="divide-y divide-[var(--pl-line)] text-sm">
      <li v-for="row in items" :key="row.id + '-' + row.period" class="grid min-w-0 gap-1 p-4 wrap-anywhere">
        <Link :href="row.url" class="ds-link">{{ row.reference }} · {{ row.title }} <ArrowUpRight aria-hidden="true" class="inline size-3.5" /></Link>
        <p class="text-xs text-[var(--pl-muted)]">{{ periodName(row.period, row.frequency) }} · {{ row.stage }}</p>
      </li>
    </ul>
  </section>
</template>
