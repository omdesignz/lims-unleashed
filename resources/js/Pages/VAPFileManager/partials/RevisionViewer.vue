<script setup>
import { computed, ref, watch } from 'vue'
import { Download, ExternalLink } from '@lucide/vue'
import { extensionOf, formatSize, standing } from '@/Support/documents.mjs'

/** The document itself, at the revision chosen. */
const props = defineProps({
  document: { type: Object, required: true },
  versions: { type: Array, required: true },
  version: { type: Object, required: true },
  canRead: Boolean,
  canReport: Boolean,
})
const emit = defineEmits(['show'])

const address = computed(() => route('file-manager.content', { file: props.document.id, version: props.version.id }))
const download = computed(() => route('files.download', { file: props.document.id, version: props.version.id }))
const recent = computed(() => props.versions.slice(0, 4))
const large = computed(() => props.version.preview === 'text' && props.version.size > 1_000_000)
const text = ref(null)
const failed = ref(false)
watch(address, async url => {
  text.value = null
  failed.value = false
  if (props.version.preview !== 'text' || large.value) return
  try {
    const response = await fetch(url, { credentials: 'same-origin' })
    if (!response.ok) throw new Error(String(response.status))
    const body = await response.text()
    if (url === address.value) text.value = body
  } catch { if (url === address.value) failed.value = true }
}, { immediate: true })
</script>

<template>
  <section class="pl-panel" aria-label="Documento">
    <header class="vw-head">
      <div v-if="recent.length > 1" class="pl-segmented" role="group" aria-label="Revisão mostrada"><button v-for="item in recent" :key="item.id" type="button" :aria-pressed="item.id === version.id" @click="emit('show', item.id)">{{ item.revision_code }}</button></div>
      <p class="text-sm"><strong>{{ version.revision_code }}</strong> <span class="text-[var(--pl-muted)]">{{ standing(version, document.state).text }}</span></p>
      <span class="ml-auto flex gap-1">
        <a v-if="canReport" :href="route('file-manager.report', { file: document.id, version: version.id })" class="ds-link self-center text-xs">Ficha da {{ version.revision_code }}</a>
        <a v-if="version.preview" :href="address" target="_blank" rel="noopener" class="ds-icon-button" aria-label="Abrir noutro separador"><ExternalLink aria-hidden="true" class="size-4" /></a>
        <a :href="download" class="ds-icon-button" :aria-label="`Descarregar ${version.revision_code}`"><Download aria-hidden="true" class="size-4" /></a>
      </span>
    </header>
    <div class="vw-body">
      <iframe v-if="version.preview === 'pdf'" :key="version.id" :src="address" :title="`${document.name}, ${version.revision_code}`" />
      <img v-else-if="version.preview === 'image' && !failed" :key="version.id" :src="address" :alt="`${document.name}, ${version.revision_code}`" @error="failed = true">
      <pre v-else-if="text !== null" tabindex="0">{{ text }}</pre>
      <div v-else class="vw-none">
        <p v-if="version.preview === 'text' && !large && !failed" role="status">A abrir…</p>
        <template v-else><p class="font-semibold">{{ failed ? 'Não foi possível abrir o ficheiro.' : large ? 'O ficheiro é demasiado grande para mostrar aqui.' : `Os ficheiros ${extensionOf(document.name) || 'deste tipo'} abrem no programa de origem.` }}</p><a :href="download" class="ds-button ds-button-secondary"><Download aria-hidden="true" class="size-4" /> Descarregar {{ formatSize(version.size) }}</a></template>
      </div>
    </div>
  </section>
</template>

<style scoped>
.vw-head { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 16px; border-bottom: 1px solid var(--pl-line); padding: 10px 12px 10px 20px; }
.vw-body { display: grid; background: var(--pl-layer); }
.vw-body > iframe { width: 100%; height: min(80vh, 900px); }
.vw-body > img { max-width: 100%; max-height: 80vh; justify-self: center; padding: 20px; object-fit: contain; }
.vw-body > pre { max-height: 70vh; overflow: auto; padding: 20px; font: var(--type-body)/1.7 var(--pl-mono); white-space: pre-wrap; overflow-wrap: anywhere; }
.vw-none { display: grid; justify-items: start; gap: 14px; padding: 32px 20px; font-size: var(--type-body); }
</style>
