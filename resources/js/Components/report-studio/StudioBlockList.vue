<script setup>
import { EyeOff, Lock } from '@lucide/vue'

defineProps({
  canvas: { type: Object, required: true },
  scopes: { type: Array, required: true },
  kindLabel: Function,
})

const percent = new Intl.NumberFormat('pt-AO', { maximumFractionDigits: 1 })
</script>

<template>
  <div class="studio-layers">
    <p v-if="!canvas.groups.length">Adicione um bloco para começar.</p>
    <div v-for="group in canvas.groups" :key="group.value" role="group"
      :aria-label="(kindLabel ? 'Camadas em ' : 'Edição de blocos em ') + group.label">
      <h3>{{ group.label }}</h3>
      <div v-if="!kindLabel" class="layer-actions">
        <button type="button" :disabled="group.blocks.every(block => block.is_locked)" @click="canvas.lockSurface(group.value, true)">
          Bloquear tudo
        </button>
        <button type="button" :disabled="!group.blocks.some(block => block.is_locked)" @click="canvas.lockSurface(group.value, false)">
          Desbloquear tudo
        </button>
      </div>
      <button v-for="block in group.blocks" :key="block.id" class="layer" :aria-pressed="canvas.id === block.id"
        type="button" @click="canvas.id = block.id">
        <span>
          <strong>{{ block.title || 'Bloco sem título' }}</strong>
          <template v-if="block.is_locked"><span class="sr-only">Bloqueado</span><Lock aria-hidden="true" /></template>
        </span>
        <span class="metadata">
          <template v-if="kindLabel">{{ kindLabel(block.block_kind) }}</template>
          <template v-else-if="block.surface === 'content'">
            {{ block.page_scope === 'specific' ? 'Página ' + block.page_number : scopes.find(option => option.value === block.page_scope)?.label ?? 'Primeira página' }}
          </template>
          <span v-if="block.is_hidden" class="inline-flex items-center gap-1"><EyeOff aria-hidden="true" />Oculto</span>
          <span v-else>Camada {{ Number(block.z_index ?? 10) }}</span>
        </span>
        <span v-if="canvas.inFlow(block)" class="metadata">Antes do texto</span>
        <span v-else-if="!kindLabel" class="metadata">
          {{ percent.format(block.x || 0) }}% × {{ percent.format(block.y || 0) }}%
        </span>
      </button>
    </div>
  </div>
</template>

<style scoped>
.studio-layers { overflow-wrap: anywhere; font-size: var(--type-body); }
h3, p { padding: 16px 8px 8px; color: var(--pl-muted); font-size: var(--type-caption); font-weight: 600; }
.layer-actions, .layer > span { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
.layer-actions, .metadata { flex-wrap: wrap; }
.layer-actions { justify-content: flex-start; gap: 4px; }
.layer-actions button { min-height: 44px; padding: 8px; font-weight: 600; color: var(--pl-accent-text); }
.layer-actions button:disabled { color: var(--pl-faint); cursor: not-allowed; }
.layer {
  width: 100%;
  min-height: 44px;
  text-align: left;
  padding: 8px;
  border-left: 2px solid transparent;
  scroll-margin-top: 64px;
}
.layer + .layer { border-top: 1px solid var(--pl-line); }
.layer:hover, .layer-actions button:enabled:hover { background: var(--pl-layer); }
.layer[aria-pressed=true] {
  border-left-color: var(--pl-accent);
  background: color-mix(in srgb, var(--pl-accent) 8%, var(--pl-bg));
}
.layer > .metadata {
  margin-top: 4px;
  gap: 4px;
  color: var(--pl-muted);
  font-size: var(--type-caption);
  font-variant-numeric: tabular-nums;
}
.layer svg { width: 16px; height: 16px; flex-shrink: 0; }
</style>
