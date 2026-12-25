<script setup>
import { Link } from '@inertiajs/vue3'
import { ArrowRight, FlaskConical } from '@lucide/vue'
import { formatDate } from '@/Utils/presentation.mjs'

defineProps({ requests: { type: Array, default: () => [] } })
</script>

<template>
  <section v-if="requests.length" class="divide-y divide-[var(--pl-line)] border border-[var(--pl-line)] bg-[var(--pl-layer)] px-4 sm:px-5">
    <article v-for="request in requests" :key="request.id" class="flex flex-col gap-3 py-4 sm:flex-row sm:items-center sm:justify-between">
      <div class="flex min-w-0 items-start gap-3">
        <FlaskConical class="mt-1 size-5 shrink-0 text-[var(--pl-accent-text)]" aria-hidden="true" />
        <div class="min-w-0 wrap-anywhere">
          <p class="pl-muted text-xs">{{ request.lab_name }} preparou um pedido de análises</p>
          <h2 class="my-1 font-semibold">{{ request.product_name }}</h2>
          <p class="ds-copy text-sm">Confirme os perfis e indique as amostras até {{ formatDate(request.expires_at) }}.</p>
        </div>
      </div>
      <Link :href="route('portal.requests.index', { prepared: request.id })" class="ds-button ds-button-primary shrink-0">
        Completar pedido<ArrowRight aria-hidden="true" />
      </Link>
    </article>
  </section>
</template>
