<script setup>
import { computed, ref } from 'vue'
import { Braces, ChartColumn, Image, Layers, PenLine, QrCode, Stamp } from '@lucide/vue'
import Combobox from '@/Components/combobox.vue'
import StudioChoices from './StudioChoices.vue'
import StudioImageSource from './StudioImageSource.vue'
import toast from '@/Stores/toast'

const props = defineProps({
  snippets: { type: Array, required: true },
  media: { type: Object, required: true },
  canvas: { type: Object, required: true },
  surface: { type: String, required: true },
  variables: { type: Array, required: true },
})
const mediaAssetUrl = defineModel({ type: String, default: '' })
const emit = defineEmits(['background'])
const variable = ref(null)
const entries = computed(() => props.variables.map(({ value, label }) => ({
  value, label: label === value ? label : label + ' · ' + value,
})))
const destination = computed(() => props.canvas.surfaces.find(item => item.value === props.surface)?.label || 'CSS adicional')
const objects = [
  ['image', 'Imagem livre', Image], ['chart_snapshot', 'Gráfico', ChartColumn],
  ['stamp', 'Carimbo', Stamp], ['qr_code', 'Código QR', QrCode],
  ['lab', 'Assinatura do laboratório', PenLine], ['client', 'Aceitação do cliente', PenLine],
  ['approval', 'Validação', PenLine],
]

function insert(kind, source = mediaAssetUrl.value) {
  const block = kind === 'snippet'
    ? props.canvas.add({ title: source.label, content_html: source.html })
    : props.canvas.insert(kind, source || '')
  toast.success(`Bloco adicionado · ${block.title}`)
}
</script>

<template>
  <div class="mt-4 grid min-w-0 grid-cols-1 gap-5">
    <div v-if="entries.length" class="flex flex-wrap items-end gap-2">
      <Combobox v-model="variable" class="min-w-0 flex-[1_1_18rem]" :options="entries"
        :title-label="'Variáveis · ' + destination" placeholder="Pesquisar por nome ou código" />
      <button type="button" class="ds-button ds-button-secondary" :disabled="!variable"
        @click="canvas.append(variable.value); toast.success('Variável inserida · ' + destination); variable = null">
        <Braces aria-hidden="true" /> Inserir variável
      </button>
    </div>
    <p v-if="surface === 'styles_css'" class="pl-banner">Seleccione o corpo, o cabeçalho ou o rodapé para inserir conteúdo.</p>
    <template v-else>
      <StudioChoices label="Blocos de conteúdo" :count="snippets.length">
        <li v-for="snippet in snippets" :key="snippet.label">
          <div class="flex flex-col gap-2 border border-[var(--pl-line)] p-4">
            <h3 class="font-semibold">{{ snippet.label }}</h3>
            <p class="ds-copy grow">{{ snippet.description }}</p>
            <div class="flex flex-wrap gap-2 pt-2">
              <button type="button" class="ds-button ds-button-secondary"
                @click="canvas.append(snippet.html); toast.success('Conteúdo inserido · ' + destination)">Inserir no texto</button>
              <button type="button" class="ds-button ds-button-primary"
                @click="insert('snippet', snippet)"><Layers aria-hidden="true" />Criar bloco</button>
            </div>
          </div>
        </li>
      </StudioChoices>

      <section>
        <h3 class="text-base font-bold">Imagens e assinaturas</h3>
        <div class="mt-3 flex flex-wrap gap-2">
          <button v-for="[kind, label, icon] in objects" :key="kind" type="button"
            class="ds-button ds-button-secondary" @click="insert(kind)">
            <component :is="icon" aria-hidden="true" />{{ label }}
          </button>
          <button v-for="asset in media.signatures" :key="asset.id" type="button"
            class="ds-button ds-button-secondary" :disabled="media.busy" @click="media.choose(asset, item => insert('saved', item))">
            <PenLine aria-hidden="true" />{{ asset.label }}
          </button>
        </div>
      </section>

      <section>
        <h3 class="text-base font-bold">Imagem da composição</h3>
        <StudioImageSource v-model="mediaAssetUrl" label="Imagem da composição" />
        <div class="mt-3 flex flex-wrap gap-2">
          <button type="button" class="ds-button ds-button-secondary" @click="media.open('asset-url')">Abrir biblioteca</button>
          <button type="button" class="ds-button ds-button-secondary" :disabled="!mediaAssetUrl" @click="insert('cover')">Inserir imagem</button>
          <button type="button" class="ds-button ds-button-secondary" :disabled="!mediaAssetUrl"
            @click="emit('background'); toast.success('Fundo do documento actualizado.')">Usar como fundo</button>
        </div>
      </section>
    </template>
  </div>
</template>
