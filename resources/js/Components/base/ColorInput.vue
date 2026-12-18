<script setup>
import { computed } from 'vue'
import { hexColour } from '@/Utils/brandingPalette'

const props = defineProps({ modelValue: String, value: String })
const emit = defineEmits(['update:modelValue'])
const colour = computed(() => hexColour(props.modelValue, hexColour(props.value)))
</script>

<template>
  <input type="color" :value="colour" class="min-h-11 min-w-11 cursor-pointer border border-[var(--pl-line-strong)] bg-[var(--pl-bg)] p-1"
    @input="emit('update:modelValue', $event.target.value)" />
</template>
