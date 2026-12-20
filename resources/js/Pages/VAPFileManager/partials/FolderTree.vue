<script setup>
import { computed, ref, watch } from 'vue'
import { ChevronRight, Folder, FolderOpen, Library } from '@lucide/vue'
import { outline } from '@/Support/documents.mjs'

/** The folders of the library. Documents and files can be dropped on any folder this person may write to. */
const props = defineProps({
  folders: { type: Array, required: true },
  current: { type: String, default: null },
})
const emit = defineEmits(['open', 'drop'])

const closed = ref(new Set())
const lines = computed(() => outline(props.folders, closed.value))
// The folder being looked at is never hidden inside a closed one.
watch(() => props.current, id => {
  const open = new Set(closed.value)
  for (let folder = props.folders.find(item => item.id === id); folder; folder = props.folders.find(item => item.id === folder.parent_id)) open.delete(folder.parent_id)
  closed.value = open
}, { immediate: true })
function toggle(id) {
  const next = new Set(closed.value)
  if (!next.delete(id)) next.add(id)
  closed.value = next
}

const over = ref(undefined)
const accepts = folder => folder === null || ['write', 'admin'].includes(folder.level)
function enter(event, folder) {
  if (!accepts(folder)) return
  event.preventDefault()
  over.value = folder?.id ?? null
}
function drop(event, folder) {
  over.value = undefined
  if (accepts(folder)) emit('drop', { event, folder: folder?.id ?? null })
}
</script>

<template>
  <nav aria-label="Pastas" class="ft">
    <div class="ft-line" :data-over="over === null || undefined" @dragover="enter($event, null)" @dragleave="over = undefined" @drop.prevent="drop($event, null)">
      <button type="button" class="ft-name" :aria-current="current === null ? 'page' : undefined" @click="emit('open', null)"><Library aria-hidden="true" /> <span>Biblioteca</span></button>
    </div>
    <div v-for="line in lines" :key="line.id" class="ft-line" :style="{ paddingLeft: `${line.depth * 16}px` }" :data-over="over === line.id || undefined" @dragover="enter($event, line)" @dragleave="over = undefined" @drop.prevent="drop($event, line)">
      <button v-if="line.inside" type="button" class="ft-toggle" :aria-label="`${line.open ? 'Fechar' : 'Abrir'} ${line.name}`" :aria-expanded="line.open" @click="toggle(line.id)"><ChevronRight aria-hidden="true" :data-open="line.open || undefined" /></button>
      <span v-else class="ft-toggle" aria-hidden="true" />
      <button type="button" class="ft-name" :aria-current="current === line.id ? 'page' : undefined" :title="line.name" @click="emit('open', line.id)"><component :is="current === line.id ? FolderOpen : Folder" aria-hidden="true" /> <span>{{ line.name }}</span><small v-if="line.documents" class="pl-num">{{ line.documents }}</small></button>
    </div>
  </nav>
</template>

<style scoped>
.ft-line { display: flex; align-items: center; }
.ft-line[data-over] { outline: 2px solid var(--pl-accent); outline-offset: -2px; }
.ft-toggle { display: grid; width: 24px; height: 34px; flex: none; place-items: center; color: var(--pl-muted); }
.ft-toggle svg { width: 14px; transition: transform 120ms; }
.ft-toggle svg[data-open] { transform: rotate(90deg); }
.ft-name { display: flex; min-width: 0; min-height: 34px; flex: 1; align-items: center; gap: 8px; padding: 0 8px; color: var(--pl-muted); font-size: var(--type-body); text-align: left; }
.ft-name > svg { width: 16px; flex: none; }
.ft-name > span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.ft-name > small { margin-left: auto; color: var(--pl-faint); font-size: var(--type-caption); }
.ft-name:hover { background: var(--pl-layer); color: var(--pl-fg); }
.ft-name[aria-current] { background: color-mix(in srgb, var(--pl-accent) 10%, transparent); color: var(--pl-accent-text); font-weight: 600; }
@media (prefers-reduced-motion: reduce) { .ft-toggle svg { transition: none; } }
</style>
