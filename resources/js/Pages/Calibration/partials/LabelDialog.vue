<script setup>
import { computed, ref } from 'vue'
import { Printer } from '@lucide/vue'
import SlideOver from '@/Components/slide-over.vue'

/** The labels for one or more certified instruments. Sizes match `App\Support\CalibrationLabels::SIZES`. */
const props = defineProps({ jobs: { type: Array, required: true } })
defineEmits(['close'])

const sizes = { small: ['Pequena', '38 × 19 mm'], medium: ['Média', '50 × 25 mm'], large: ['Grande', '70 × 36 mm'] }
const size = ref('medium')
const paper = ref('label')
const url = computed(() => route('calibration.labels', { jobs: props.jobs, size: size.value, paper: paper.value }))
</script>

<template>
  <SlideOver size="narrow" title="Etiqueta de calibração" description="Com o certificado, a data e um código que abre a verificação." @closed="$emit('close')">
    <template #content>
      <div class="grid gap-6 px-6 py-5">
        <fieldset>
          <legend class="ds-field-label">Tamanho</legend>
          <div class="pl-choices mt-2">
            <label v-for="([name, dimensions], key) in sizes" :key="key" class="pl-choice"><RadioInput v-model="size" name="size" :value="key" /><span><strong>{{ name }}</strong><small class="pl-num">{{ dimensions }}</small></span></label>
          </div>
        </fieldset>
        <fieldset>
          <legend class="ds-field-label">Papel</legend>
          <div class="pl-choices mt-2">
            <label class="pl-choice"><RadioInput v-model="paper" name="paper" value="label" /><span><strong>Rolo</strong><small>Uma etiqueta por página</small></span></label>
            <label class="pl-choice"><RadioInput v-model="paper" name="paper" value="a4" /><span><strong>Folha A4</strong><small>Várias, com linha de corte</small></span></label>
          </div>
        </fieldset>
        <iframe :src="url" title="Pré-visualização da etiqueta" class="h-56 w-full border border-[var(--pl-line)]" />
      </div>
    </template>
    <template #action_buttons>
      <div class="flex justify-end gap-2">
        <button type="button" class="ds-button ds-button-secondary" @click="$emit('close')">Fechar</button>
        <a :href="url" target="_blank" rel="noopener" class="ds-button ds-button-primary"><Printer aria-hidden="true" /> Abrir para imprimir</a>
      </div>
    </template>
  </SlideOver>
</template>
