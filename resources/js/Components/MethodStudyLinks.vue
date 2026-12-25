<script setup>
import { Link } from '@inertiajs/vue3'
import { ArrowUpRight } from '@lucide/vue'

defineProps({ methods: { type: Array, default: () => [] } })
</script>

<template>
  <section v-if="methods.length" class="grid min-w-0 gap-2 border-l-2 border-[var(--pl-accent)] pl-4" aria-label="Estudos de métodos associados">
    <h3 class="pl-k">Estudos de métodos</h3>
    <ul class="grid gap-1">
      <li v-for="row in methods" :key="row.id" class="min-w-0 text-sm wrap-anywhere">
        <Link :href="row.url" class="ds-link">{{ row.reference }}{{ row.version ? ' v' + row.version : '' }} · {{ row.title }}{{ row.archived ? ' · Arquivado' : '' }} <ArrowUpRight aria-hidden="true" class="inline size-3.5" /></Link>
      </li>
    </ul>
  </section>
</template>
