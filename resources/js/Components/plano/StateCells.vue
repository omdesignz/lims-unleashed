<script setup>
const props = defineProps({
  items: { type: Array, required: true },
  modelValue: { type: [String, Number, null], default: null },
  label: { type: String, default: 'Filtrar por estado' },
})

const emit = defineEmits(['update:modelValue'])
</script>

<template>
  <div class="pl-cells pl-filters" role="group" :aria-label="props.label">
    <button
      v-for="item in props.items"
      :key="item.key"
      type="button"
      class="pl-cell"
      :class="{ 'pl-cell-bad': item.tone === 'bad' && Number(item.value) !== 0 }"
      :aria-pressed="props.modelValue === item.key"
      @click="emit('update:modelValue', item.key)"
    >
      <span class="pl-cell-label">
        <component :is="item.icon" v-if="item.icon" aria-hidden="true" />
        {{ item.label }}
      </span>
      <span class="pl-cell-value">{{ item.value ?? 0 }}</span>
    </button>
  </div>
</template>
