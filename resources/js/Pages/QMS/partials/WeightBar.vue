<script setup>
import { computed } from 'vue'
import { byWeight } from '@/Support/uncertainty.mjs'

/** What the uncertainty is made of: each source takes the width of its share of the variance. */
const props = defineProps({
  shares: { type: Array, required: true },
  types: { type: Object, default: () => ({}) },
})
const ordered = computed(() => byWeight(props.shares))
const percent = share => `${(share * 100).toLocaleString('pt-PT', { maximumFractionDigits: share < 0.1 ? 1 : 0 })} %`
const label = computed(() => ordered.value.map(item => `${item.title} ${percent(item.share)}`).join(', '))
</script>

<template>
  <div v-if="ordered.length" class="wb">
    <div class="wb-bar" role="img" :aria-label="label"><i v-for="(item, index) in ordered" :key="item.id" :style="{ flexGrow: item.share, '--step': Math.min(index, 4) }" :title="`${item.title}: ${percent(item.share)}`" /></div>
    <p><b class="pl-num">{{ percent(ordered[0].share) }}</b> {{ ordered[0].title }}<template v-if="ordered.length > 1">, e mais {{ ordered.length - 1 }}</template></p>
  </div>
  <p v-else class="text-sm text-[var(--pl-faint)]">Sem fontes quantificadas</p>
</template>

<style scoped>
.wb { position: relative; display: grid; gap: 8px; min-width: 0; }
.wb-bar { display: flex; height: 12px; gap: 1px; }
.wb-bar > i { min-width: 2px; flex-basis: 0; background: color-mix(in srgb, var(--pl-accent) calc(100% - var(--step) * 20%), var(--pl-layer)); }
.wb > p { overflow: hidden; color: var(--pl-muted); font-size: var(--type-caption); text-overflow: ellipsis; white-space: nowrap; }
.wb > p b { color: var(--pl-fg); font-weight: 600; }
</style>
