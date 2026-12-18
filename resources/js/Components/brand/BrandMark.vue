<template>
  <span class="brand-mark" :style="{ width: `${width}px` }">
    <img v-if="src" :src="src" alt="" :width="width" :height="height" />
    <template v-else>
      <img class="brand-mark-light" :src="`/brand/svg/${source}.svg`" alt="" :width="width" :height="height" />
      <img class="brand-mark-dark" :src="`/brand/svg/${source}_White.svg`" alt="" :width="width" :height="height" />
    </template>
  </span>
</template>

<script setup>
import { computed } from 'vue'

const props = defineProps({
  src: String,
  width: {
    type: Number,
    default: 52,
  },
})

// The brand kit ships an optically refined geometry for rendered widths below 32px.
const source = computed(() => props.width < 32 ? 'VAP_Small' : 'VAP_Master')
const height = computed(() => Math.round(props.width * 385 / 910))
</script>

<style>
.brand-mark {
  display: inline-block;
  flex: 0 0 auto;
  line-height: 0;
}

.brand-mark img {
  display: block;
  width: 100%;
  height: auto;
  aspect-ratio: 910 / 385;
  object-fit: contain;
}

.brand-mark .brand-mark-dark,
.dark .brand-mark .brand-mark-light {
  display: none;
}

.dark .brand-mark .brand-mark-dark {
  display: block;
}
</style>
