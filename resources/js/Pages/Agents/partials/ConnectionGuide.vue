<script setup>
import { computed, onBeforeUnmount, ref } from 'vue'
import { Check, Copy } from '@lucide/vue'
import { programs } from '@/Support/agents.mjs'

/** The lines to paste into the program, with the key in place when there is one. */
const props = defineProps({
  address: { type: String, required: true },
  accessKey: { type: String, default: '' },
})
const chosen = ref(programs[0].key)
const copied = ref(null)
const program = computed(() => programs.find(item => item.key === chosen.value))
const text = computed(() => program.value.text(props.address, props.accessKey))
let timer
async function copy(name, value) {
  clearTimeout(timer)
  copied.value = await navigator.clipboard.writeText(value).then(() => name, () => 'failed')
  timer = setTimeout(() => { copied.value = null }, 2500)
}
onBeforeUnmount(() => clearTimeout(timer))
</script>

<template>
  <div class="grid gap-4">
    <div v-if="accessKey" class="cg-code">
      <header><span>Chave de acesso</span><button type="button" class="ds-link" @click="copy('key', accessKey)"><component :is="copied === 'key' ? Check : Copy" aria-hidden="true" class="size-4" /> {{ copied === 'key' ? 'Copiada' : 'Copiar' }}</button></header>
      <pre tabindex="0" aria-label="Chave de acesso">{{ accessKey }}</pre>
    </div>
    <div class="pl-segmented" role="group" aria-label="Programa"><button v-for="item in programs" :key="item.key" type="button" :aria-pressed="chosen === item.key" @click="chosen = item.key">{{ item.label }}</button></div>
    <div class="cg-code">
      <header><span>{{ program.hint }}</span><button type="button" class="ds-link" @click="copy('text', text)"><component :is="copied === 'text' ? Check : Copy" aria-hidden="true" class="size-4" /> {{ copied === 'text' ? 'Copiado' : 'Copiar' }}</button></header>
      <pre tabindex="0" :aria-label="`Ligação para ${program.label}`">{{ text }}</pre>
    </div>
    <p aria-live="polite" class="text-sm" :class="copied === 'failed' ? 'text-[var(--pl-bad)]' : 'sr-only'">{{ copied === 'failed' ? 'O navegador não deixou copiar. Seleccione o texto e copie-o à mão.' : copied ? 'Copiado.' : '' }}</p>
  </div>
</template>

<style scoped>
.cg-code { min-width: 0; border: 1px solid var(--pl-line); }
.cg-code header { display: flex; min-height: 40px; align-items: center; justify-content: space-between; gap: 12px; border-bottom: 1px solid var(--pl-line); padding: 0 12px; color: var(--pl-muted); font-size: var(--type-caption); }
.cg-code header button { display: inline-flex; flex: none; min-height: 40px; align-items: center; gap: 6px; }
.cg-code pre { max-height: 260px; overflow: auto; background: var(--pl-layer); padding: 12px; font: 400 var(--type-caption)/1.6 var(--pl-mono); overflow-wrap: anywhere; white-space: pre-wrap; }
</style>
