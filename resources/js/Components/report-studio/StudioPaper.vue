<script setup>
import { computed, ref } from 'vue'
import { useElementSize } from '@vueuse/core'
import StudioCanvasLayer from './StudioCanvasLayer.vue'
import StudioFlowMeasure from './studio-flow-measure.vue'
import { Scan, ZoomIn } from '@lucide/vue'

const props = defineProps({
  dimensions: { type: Object, required: true },
  page: { type: Object, required: true },
  layers: { type: Object, required: true },
  segments: Array,
  margin: { type: Function, required: true },
  header: { type: Function, required: true },
  footer: { type: Function, required: true },
  safeArea: Boolean,
  total: { type: Number, required: true },
  pageStyle: { type: Object, required: true },
  zoom: Number,
  grid: Number,
  rulers: Boolean,
})

defineEmits(['measured'])
const canvas = computed(() => props.layers.canvas)
const contentBlocks = computed(() => props.page.flowIndex === 0
  ? canvas.value.previewContentBlocksForPage(props.page.segmentNumber) : [])
const viewport = ref(null)
const actualSize = ref(false)
const { width: available } = useElementSize(viewport)
const pageWidth = computed(() => props.dimensions.width * 96 / 25.4)
const pageHeight = computed(() => props.dimensions.height * 96 / 25.4)
function frame(page) {
  const { top, bottom, left, right } = props.margin(page)
  return {
    left, right,
    '--header-space': parseFloat(top) * pageHeight.value / 100 + 'px',
    '--footer-space': parseFloat(bottom) * pageHeight.value / 100 + 'px',
  }
}

const fit = computed(() => available.value ? Math.min(1, available.value / pageWidth.value) : 1)
const scale = computed(() => (props.zoom ?? (actualSize.value ? 1 : 0)) || fit.value)
const size = computed(() => ({
  width: pageWidth.value * scale.value + 'px',
  height: pageHeight.value * scale.value + 'px',
}))
</script>

<template>
  <div class="studio-sheet">
    <div v-if="zoom == null && fit < 1" class="mb-2 flex items-center justify-between gap-2">
      <span class="text-sm tabular-nums">Página {{ page.pageNumber }} · {{ Math.round(scale * 100) }}%</span>
      <button type="button" class="ds-button ds-button-secondary" :aria-pressed="actualSize" @click="actualSize = !actualSize">
        <component :is="actualSize ? Scan : ZoomIn" aria-hidden="true" />{{ actualSize ? 'Ajustar' : 'Ver a 100%' }}
      </button>
    </div>
    <div ref="viewport" class="paper-viewport" :tabindex="scale > fit ? 0 : undefined"
      role="group" :aria-label="'Pré-visualização da página ' + page.pageNumber">
      <div class="paper-size" :style="size">
        <div class="studio-preview-document" :class="{ gridded: grid }" :style="{
          ...pageStyle, width: pageWidth + 'px', height: pageHeight + 'px',
          '--grid-step': grid ? grid + '%' : undefined,
          '--studio-zoom': scale, transform: 'scale(' + scale + ')',
        }">
          <div class="sheet-caption">
            <span>{{ page.pageNumber === 1 ? 'Primeira página' : 'Página contínua' }}</span>
            <span>{{ page.pageNumber }}/{{ total }}</span>
          </div>
          <div v-if="rulers" aria-hidden="true" class="rulers">
            <span v-for="mark in [0, 25, 50, 75, 100]" :key="'x'+mark" class="tick top" :style="{ left: mark + '%' }">{{ mark }}%</span>
            <span v-for="mark in [25, 50, 75, 100]" :key="'y'+mark" class="tick left" :style="{ top: mark + '%' }">{{ mark }}%</span>
          </div>
          <StudioFlowMeasure
            v-if="segments"
            :segments="segments"
            :first-page-style="frame(1)" :next-page-style="frame(2)"
            :first-header-html="header(1)" :next-header-html="header(2)"
            :footer-html="footer(1, total)"
            @measured="$emit('measured', $event)"
          />
          <div class="print-frame" :class="{ 'safe-area': safeArea }" :style="frame(page.pageNumber)">
            <div data-canvas-surface="header" class="print-header relative">
              <div v-html="header(page.pageNumber)" />
              <StudioCanvasLayer v-model="canvas.id" v-bind="layers" :blocks="canvas.previewHeaderBlocksForPage(page.pageNumber)" />
            </div>
            <div data-canvas-surface="content" class="relative min-h-0 flex-1">
              <div class="studio-preview-flow" :style="{ height: page.limit == null ? undefined : page.limit + 'px' }">
                <div class="studio-preview-body" :style="{ marginTop: -page.offset + 'px' }" v-html="page.content" />
              </div>
              <StudioCanvasLayer v-model="canvas.id" v-bind="layers" :blocks="contentBlocks" />
            </div>
            <div data-canvas-surface="footer" class="print-footer relative">
              <div v-html="footer(page.pageNumber, total)" />
              <StudioCanvasLayer v-model="canvas.id" v-bind="layers" :blocks="canvas.previewFooterBlocks" />
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.studio-sheet { width: 100%; min-width: 0; }
.paper-viewport { container-type: inline-size; overflow-x: auto; }
.paper-size { position: relative; margin-inline: auto; overflow: clip; }
.studio-preview-document { position: relative; transform-origin: top left; background-color: var(--paper); color: var(--ink); }
.gridded :deep([data-canvas-surface]) {
  background-image: var(--studio-grid);
  background-size: var(--grid-step) var(--grid-step);
}
.sheet-caption {
  display: flex;
  justify-content: space-between;
  gap: 8px;
  font: 500 var(--type-caption)/1.4 var(--pl-mono);
  color: var(--ink);
  pointer-events: none;
}
.sheet-caption span { background-color: color-mix(in srgb, var(--paper) 92%, transparent); }
.studio-preview-document .sheet-caption { position: absolute; inset: 16px 20px auto; z-index: 20; }
.rulers {
  position: absolute;
  inset: 40px;
  pointer-events: none;
  z-index: 20;
  border-top: 1px solid var(--pl-line);
  border-left: 1px solid var(--pl-line);
  color: color-mix(in srgb, var(--ink) 75%, var(--paper));
  font-size: 12px;
  line-height: 16px;
  font-variant-numeric: tabular-nums;
}
.tick { position: absolute; background: var(--paper); white-space: nowrap; width: max-content; text-align: center; }
.tick::before { display: block; content: ''; width: 1px; height: 4px; margin-inline: auto; background: currentColor; }
.tick.top { top: 0; transform: translateX(-50%); }
.tick.left { left: 0; transform: translate(-50%, -50%) rotate(-90deg) translateY(-50%); }
/* In print the running header and footer occupy the page margins. */
.studio-preview-document :deep(.print-frame) {
  position: absolute;
  inset-block: 0;
  display: flex;
  flex-direction: column;
  overflow: hidden;
}
.studio-preview-document :deep(.print-header) {
  flex: none;
  min-height: var(--header-space);
  padding-block: 40px 12px;
}
.studio-preview-document :deep(.print-footer) {
  flex: none;
  min-height: var(--footer-space);
  padding-block: 12px 20px;
}
.studio-preview-flow { overflow: hidden; }
.studio-preview-document :deep(.print-frame > div) { border: 1px solid transparent; }
.safe-area [data-canvas-surface] { border: 1px dashed color-mix(in srgb, var(--action) 32%, transparent); }
</style>
