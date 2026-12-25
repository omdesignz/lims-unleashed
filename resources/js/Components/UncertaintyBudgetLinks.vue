<script setup>
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight } from '@lucide/vue'
defineProps({ budgets: { type: Array, default: () => [] } })
</script>

<template>
  <section v-if="budgets.length" class="pl-panel min-w-0" aria-label="Orçamentos de incerteza">
    <header class="pl-panel-head"><h3 class="pl-k">Orçamentos de incerteza</h3></header>
    <ul class="divide-y divide-[var(--pl-line)] text-sm">
      <li v-for="budget in budgets" :key="budget.url" class="px-5 py-3">
        <Link :href="budget.url" class="ds-link wrap-anywhere">{{ budget.reference }} · {{ budget.title }} <ArrowUpRight aria-hidden="true" class="inline size-3.5" /></Link>
      </li>
    </ul>
  </section>
</template>
