<script setup>
import { ref, useId } from 'vue'
import { Plus, SlidersHorizontal } from '@lucide/vue'

const props = defineProps({
  label: { type: String, required: true },
  view: Object,
})

const id = useId()
const trigger = ref(null)
const panel = ref(null)
const native = typeof HTMLElement !== 'undefined' && Object.hasOwn(HTMLElement.prototype, 'popover')
const expanded = ref(false)

function close() {
  if (native) panel.value.hidePopover()
  else expanded.value = false
  trigger.value.focus({ preventScroll: true })
}

function setStep(event) {
  const input = event.target
  const value = input.valueAsNumber
  if (Number.isFinite(value)) props.view.snap_grid_size = Math.max(1, Math.min(Number(input.max), Math.round(value)))
  input.value = props.view.snap_grid_size
}
</script>

<template>
  <div class="toolbox" @keydown.esc="!native && expanded && close()">
    <button ref="trigger" type="button" class="ds-button" :class="view ? 'ds-button-secondary' : 'ds-button-primary'"
      :popovertarget="native ? id : undefined" :aria-controls="id" :aria-expanded="native ? undefined : expanded"
      @click="!native && (expanded = !expanded)">
      <component :is="view ? SlidersHorizontal : Plus" aria-hidden="true" />{{ label }}
    </button>
    <div :id="id" ref="panel" :popover="native ? 'auto' : undefined" :hidden="!native && !expanded"
      role="group" :aria-label="label" class="tool-panel" @click="!view && $event.target.closest('button') && close()">
      <template v-if="view">
        <label><CheckboxInput v-model="view.show_canvas_grid" type="checkbox" class="ds-checkbox" />Mostrar grelha</label>
        <label v-if="'show_canvas_rulers' in view"><CheckboxInput v-model="view.show_canvas_rulers" type="checkbox" class="ds-checkbox" />Mostrar réguas</label>
        <label><CheckboxInput v-model="view.page_safe_area" type="checkbox" class="ds-checkbox" />Mostrar área segura</label>
        <label><CheckboxInput v-model="view.snap_to_grid" type="checkbox" class="ds-checkbox" />Ajustar à grelha</label>
        <label class="step">
          Passo da grelha (%)
          <BaseInput type="number" inputmode="numeric" min="1" :max="'show_canvas_rulers' in view ? 24 : 20"
            :value="view.snap_grid_size" @change="setStep" @keydown.enter.prevent="$event.target.blur()" />
        </label>
        <button type="button" class="ds-button ds-button-secondary mt-2 w-full" @click="close">Concluído</button>
      </template>
      <div v-else class="items"><slot /></div>
    </div>
  </div>
</template>

<style scoped>
.toolbox { min-width: 0; }
.tool-panel {
  width: min(288px, 100vw - 32px);
  max-height: calc(100dvh - 32px);
  overflow: auto;
  overscroll-behavior: contain;
  background: var(--pl-bg);
  border: 1px solid var(--pl-line);
  box-shadow: 0 4px 16px color-mix(in srgb, var(--ink) 12%, transparent);
  padding: 12px;
  font-size: var(--type-body);
  font-weight: 500;
  color: var(--pl-fg);
}
@supports (position-area: block-end) {
  .tool-panel[popover] {
    position: fixed;
    inset: auto;
    margin: 8px 16px;
    position-area: block-end;
    justify-self: anchor-center;
    position-try-fallbacks: flip-block;
    position-try-order: most-block-size;
    max-height: min(360px, 100% - 16px);
  }
}
.tool-panel:not([popover]) { width: 100%; margin-block: 8px; }
.tool-panel label, .items :deep(button) {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 4px 8px;
  min-height: 44px;
  overflow-wrap: anywhere;
}
.tool-panel label:hover, .items :deep(button:hover) { background: var(--pl-layer); }
.step { justify-content: space-between; border-top: 1px solid var(--pl-line); }
.step :deep(input) {
  width: 64px;
  min-height: 40px;
  padding: 4px;
  font-size: var(--type-lead);
  background: var(--pl-bg);
  border: 1px solid var(--ds-border-strong);
}
.items { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 4px; }
.items :deep(button) { gap: 8px; text-align: left; }
.items :deep(svg) { flex-shrink: 0; color: var(--pl-accent-text); }
</style>
