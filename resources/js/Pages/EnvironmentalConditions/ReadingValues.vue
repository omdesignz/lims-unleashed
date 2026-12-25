<script setup>
import { computed } from 'vue'
import { band, channels, outside } from '@/Support/environment.mjs'
import { formatQuantity } from '@/Utils/presentation.mjs'

const props = defineProps({ row: { type: Object, required: true } })
const visible = computed(() => channels.filter(field => props.row[field.value] != null))
</script>

<template>
  <dl class="grid min-w-0 grid-cols-[repeat(auto-fit,minmax(min(100%,8rem),1fr))] gap-3">
    <div v-for="field in visible" :key="field.key" class="grid gap-1">
      <dt class="text-xs pl-muted">{{ field.label }}</dt>
      <dd class="grid gap-1 tabular-nums">
        <strong class="text-lg tracking-tight" :class="{ 'text-[var(--pl-bad)]': outside(row, field) }">{{ formatQuantity(row[field.value]) }} {{ field.unit }}</strong>
        <span class="text-xs pl-muted">{{ band(row, field) }}</span>
      </dd>
    </div>
  </dl>
</template>
