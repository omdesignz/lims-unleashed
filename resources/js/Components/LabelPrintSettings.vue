<script setup>
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseSelect from '@/Components/base/BaseSelect.vue'
import { computed } from 'vue'

/** The paper and how the labels sit on it. */
const settings = defineModel({ type: Object, required: true })
defineProps({ errors: { type: Object, default: () => ({}) } })

const roll = computed(() => settings.value.page_size === 'Label')
const set = (key, value) => { settings.value = { ...settings.value, [key]: value } }
</script>

<template>
  <div class="grid content-start gap-4">
    <BaseSelect :model-value="settings.page_size" :label="$t('gestlab.general.labels.vap_labels.page_size')" :error="errors.page_size" @update:model-value="set('page_size', $event)">
      <option value="A4">Folha A4</option>
      <option value="A3">Folha A3</option>
      <option value="Letter">Folha Carta</option>
      <option value="Legal">Folha Legal</option>
      <option value="Label">Rolo, uma etiqueta de cada vez</option>
    </BaseSelect>
    <p v-if="roll" class="text-xs text-[var(--pl-muted)]">Para impressoras de etiquetas: cada página sai com o tamanho exacto da etiqueta, sem margens.</p>
    <template v-else>
      <div class="pl-segmented" role="radiogroup" :aria-label="$t('gestlab.general.labels.vap_labels.orientation')">
        <button type="button" role="radio" :aria-checked="settings.orientation === 'portrait'" @click="set('orientation', 'portrait')">{{ $t('gestlab.general.labels.vap_labels.portrait') }}</button>
        <button type="button" role="radio" :aria-checked="settings.orientation === 'landscape'" @click="set('orientation', 'landscape')">{{ $t('gestlab.general.labels.vap_labels.landscape') }}</button>
      </div>
      <div class="grid grid-cols-2 gap-3">
        <BaseInput :model-value="settings.margin" type="number" min="0" max="30" step="0.5" label="Margem (mm)" :error="errors.margin" @update:model-value="set('margin', $event)" />
        <BaseInput :model-value="settings.spacing" type="number" min="0" max="30" step="0.5" label="Intervalo (mm)" :error="errors.spacing" @update:model-value="set('spacing', $event)" />
        <BaseInput :model-value="settings.columns || ''" type="number" min="0" max="20" label="Colunas" placeholder="As que couberem" :error="errors.columns" @update:model-value="set('columns', $event)" />
        <BaseInput :model-value="settings.start_at || 1" type="number" min="1" max="500" label="Começar na posição" :error="errors.start_at" @update:model-value="set('start_at', $event)" />
      </div>
      <label class="flex min-h-11 items-center gap-3 text-sm">
        <CheckboxInput :model-value="settings.include_cutouts" type="checkbox" class="ds-checkbox" @update:model-value="set('include_cutouts', $event)" />
        {{ $t('gestlab.general.labels.vap_labels.include_cutouts') }}
      </label>
    </template>
  </div>
</template>
