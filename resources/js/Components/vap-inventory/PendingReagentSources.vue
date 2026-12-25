<script setup>
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight } from '@lucide/vue'

defineProps({ lots: { type: Array, required: true } })
</script>

<template>
  <div class="grid min-w-0 justify-items-start gap-1 border-l-2 border-[var(--pl-bad)] pl-3 text-sm">
    <p class="font-medium">Lotes de origem em avaliação</p>
    <Link v-for="lot in lots" :key="lot.id" class="ds-link inline-flex max-w-full items-center gap-1 py-1" :href="route('vap-inventory.lots.show', lot.id)">
      <span class="min-w-0 wrap-anywhere">{{ lot.number }} · {{ lot.item }} · #{{ lot.id }}</span>
      <ArrowUpRight aria-hidden="true" class="size-4 shrink-0" />
    </Link>
  </div>
</template>
