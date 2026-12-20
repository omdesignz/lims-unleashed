<script setup>
import LabelPreview from '@/Components/labels/LabelPreview.vue'
import { useElementWidth } from '@/Composables/useElementWidth'
import { labelPaper, placeLabels } from '@/Support/label-layout.mjs'
import { counted } from '@/Utils/presentation.mjs'
import { ChevronLeft, ChevronRight } from '@lucide/vue'
import { computed, ref, watch } from 'vue'

/** The sheets about to be printed. On a partly used sheet, choosing a position starts there. */
const props = defineProps({
  /** One entry per printed label: { label, values }. */
  entries: { type: Array, required: true },
  settings: { type: Object, required: true },
})
const emit = defineEmits(['start'])

const frame = ref(null)
const available = useElementWidth(frame)

const sizeOf = label => [Number(label.width) || 50, Number(label.height) || 25]
const sizes = computed(() => props.entries.map(entry => sizeOf(entry.label)))
const paper = computed(() => sizes.value.length ? labelPaper(sizes.value, props.settings) : labelPaper([[50, 25]], { ...props.settings, page_size: props.settings.page_size === 'Label' ? 'A4' : props.settings.page_size }))
const scale = computed(() => Math.min(available.value / paper.value.width, 360 / paper.value.height))
const places = computed(() => placeLabels(sizes.value, paper.value))
const pages = computed(() => places.value.length ? places.value.at(-1).page + 1 : 0)

const page = ref(0)
watch(pages, count => { page.value = Math.min(page.value, Math.max(0, count - 1)) })
const shown = computed(() => places.value.flatMap((place, index) => place.page === page.value ? [{ ...place, ...props.entries[index], index }] : []))

// Every position of the first sheet, when all the labels have the same size.
const positions = computed(() => {
  if (!sizes.value.length || props.settings.page_size === 'Label' || page.value > 0 || new Set(sizes.value.map(String)).size > 1) return []
  const [width, height] = sizes.value[0]
  return placeLabels(Array(400).fill([width, height]), { ...paper.value, start_at: 1 })
    .filter(place => place.page === 0)
    .map((place, index) => ({ ...place, width, height, position: index + 1 }))
})
const boxStyle = box => ({ left: `${box.left * scale.value}px`, top: `${box.top * scale.value}px`, width: `${box.width * scale.value}px`, height: `${box.height * scale.value}px` })

defineExpose({ pages })
</script>

<template>
  <div>
    <div ref="frame" class="label-stage min-h-40 p-4">
      <div v-if="available" class="label-sheet" :style="{ width: `${paper.width * scale}px`, height: `${paper.height * scale}px` }" role="img" :aria-label="`Folha ${page + 1} de ${pages}`">
        <div v-for="item in shown" :key="item.index" class="absolute" :style="{ left: `${item.left * scale}px`, top: `${item.top * scale}px` }">
          <LabelPreview :label="item.label" :values="item.values" :scale="scale" />
        </div>
        <button
          v-for="item in positions" :key="item.position" type="button" class="label-sheet-position" :data-used="item.position < paper.start_at || undefined"
          :style="boxStyle(item)" :title="`Começar na posição ${item.position}`" :aria-label="`Começar na posição ${item.position}`" @click="emit('start', item.position)"
        />
      </div>
    </div>
    <div class="mt-3 flex min-h-9 items-center justify-between gap-3 text-sm">
      <p aria-live="polite"><strong>{{ counted(entries.length, 'etiqueta') }}</strong> em {{ counted(pages, settings.page_size === 'Label' ? 'página' : 'folha') }}</p>
      <div v-if="pages > 1" class="flex items-center gap-1">
        <button type="button" class="ds-table-action" aria-label="Folha anterior" :disabled="page === 0" @click="page -= 1"><ChevronLeft class="size-4" aria-hidden="true" /></button>
        <span class="pl-num text-xs">{{ page + 1 }}/{{ pages }}</span>
        <button type="button" class="ds-table-action" aria-label="Folha seguinte" :disabled="page === pages - 1" @click="page += 1"><ChevronRight class="size-4" aria-hidden="true" /></button>
      </div>
    </div>
    <p v-if="positions.length > 1" class="text-xs text-[var(--pl-muted)]">Folha já começada? Escolha a primeira posição livre.</p>
  </div>
</template>
