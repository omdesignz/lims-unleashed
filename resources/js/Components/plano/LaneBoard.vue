<script setup>
import { counted } from '@/Utils/presentation.mjs'
/**
 * Records laid out by the stage they are in, left to right. Each lane says how many
 * records it holds, even when only the most urgent ones are listed. On a phone the
 * lanes scroll sideways, one at a time.
 */
defineProps({
  /** [{ key, label, note?, count, records: [], tone? }] */
  lanes: { type: Array, required: true },
  label: { type: String, required: true },
  empty: { type: String, default: 'Sem registos nesta etapa.' },
})

defineEmits(['more'])
</script>

<template>
  <div class="pl-lanes" role="group" :aria-label="label" tabindex="0">
    <section v-for="lane in lanes" :key="lane.key" class="pl-lane" :data-tone="lane.tone" :aria-label="lane.label">
      <header class="pl-lane-head">
        <h3>{{ lane.label }}</h3>
        <span class="pl-num">{{ lane.count }}</span>
        <p v-if="lane.note">{{ lane.note }}</p>
      </header>
      <ul v-if="lane.records.length">
        <li v-for="record in lane.records" :key="record.id"><slot :record="record" :lane="lane" /></li>
      </ul>
      <p v-else class="pl-lane-empty">{{ empty }}</p>
      <button v-if="lane.count > lane.records.length" type="button" class="pl-lane-more" @click="$emit('more', lane)">
        Ver os {{ counted(lane.count, 'registo') }}
      </button>
    </section>
  </div>
</template>
