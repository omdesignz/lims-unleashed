<script setup>
import { Link } from '@inertiajs/vue3'

/**
 * One record in a lane: its state on top, what it is, then who has it and when it is due.
 */
defineProps({
  href: { type: String, required: true },
  title: { type: String, required: true },
  reference: { type: String, default: '' },
  tone: { type: String, default: undefined },
})
</script>

<template>
  <article class="pl-ticket" :data-tone="tone">
    <div class="pl-ticket-meta">
      <span class="pl-num">{{ reference }}</span>
      <slot name="badge" />
    </div>
    <Link :href="href" class="pl-ticket-title">{{ title }}</Link>
    <slot />
    <div class="pl-ticket-meta"><slot name="meta" /></div>
  </article>
</template>
