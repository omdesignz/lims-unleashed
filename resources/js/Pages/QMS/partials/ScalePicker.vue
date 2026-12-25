<script setup>
import { computed } from 'vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { impacts, levelFor, levelOf, likelihoods } from '@/Support/risks.mjs'

/** Likelihood and impact, each from 1 to 5, with what the pair amounts to. */
const props = defineProps({ likelihood: { type: Number, default: null }, impact: { type: Number, default: null }, kind: { type: String, default: 'risk' }, optional: Boolean, errors: { type: Object, default: () => ({}) } })
const emit = defineEmits(['update:likelihood', 'update:impact'])
const scales = computed(() => [['likelihood', 'Probabilidade', likelihoods], ['impact', props.kind === 'opportunity' ? 'Benefício' : 'Impacto', impacts]])
const level = computed(() => (props.likelihood && props.impact ? levelFor({ kind: props.kind, level: levelOf(props.likelihood, props.impact) }) : null))
const pick = (name, value) => emit(`update:${name}`, props.optional && props[name] === value ? null : value)
</script>

<template>
  <div class="sp">
    <div v-for="[name, label, words] in scales" :key="name">
      <p class="ds-field-label">{{ label }}<span class="font-normal text-[var(--pl-muted)]">{{ props[name] ? `: ${words[props[name] - 1].toLowerCase()}` : '' }}</span></p>
      <div class="sp-steps" role="group" :aria-label="label"><button v-for="(word, index) in words" :key="word" type="button" :aria-pressed="props[name] === index + 1" :aria-label="`${index + 1}, ${word}`" :title="word" :data-under="props[name] > index + 1 || undefined" @click="pick(name, index + 1)">{{ index + 1 }}</button></div>
      <p v-if="errors[name]" class="ds-field-error" role="alert">{{ errors[name] }}</p>
    </div>
    <p class="sp-result" role="status"><template v-if="level"><strong class="pl-num">{{ likelihood * impact }}</strong><StatusChip :tone="level.tone">{{ level.label }}</StatusChip></template><span v-else class="text-[var(--pl-muted)]">{{ optional ? 'Opcional' : 'Por avaliar' }}</span></p>
  </div>
</template>

<style scoped>
.sp { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) 120px; gap: 16px 24px; }
.sp-steps { display: grid; grid-template-columns: repeat(5, 1fr); margin-top: 8px; border: 1px solid var(--pl-line-strong); }
.sp-steps > button { min-height: 44px; font: 500 var(--type-body)/1 var(--pl-mono); }
.sp-steps > button + button { border-left: 1px solid var(--pl-line); }
.sp-steps > button:hover { background: var(--pl-layer); }
.sp-steps > [data-under] { background: color-mix(in srgb, var(--pl-accent) 14%, var(--pl-bg)); }
.sp-steps > [aria-pressed='true'] { background: var(--pl-accent); color: var(--pl-accent-ink); }
.sp-result { display: flex; align-items: center; gap: 12px; padding-top: 24px; font-size: var(--type-body); }
.sp-result > strong { font-size: var(--type-section); line-height: 1; }
@media (max-width: 767px) { .sp { grid-template-columns: minmax(0, 1fr); } .sp-result { padding-top: 0; } }
</style>
