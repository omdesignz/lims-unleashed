<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { ChevronDown, Copy, Image, Layers, Lock, LockOpen, Move, Paintbrush, Plus, Trash2 } from '@lucide/vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { safeCssPositionValue, safePreviewMediaUrl } from '@/Support/report-studio-preview-safety.mjs'
import { mediaObjectFit } from '@/Support/report-studio-image-position.mjs'
import StudioBlockList from './StudioBlockList.vue'
import StudioImageFocus from './StudioImageFocus.vue'
import StudioImageSource from './StudioImageSource.vue'

const props = defineProps({
  canvas: { type: Object, required: true },
  options: { type: Object, required: true },
  media: { type: Object, required: true },
  errors: Object,
})
const emit = defineEmits(['invalid-block'])
const editor = ref(null)
const selectedCanvasBlock = computed(() => props.canvas.selected)
const noun = props.canvas.report ? 'bloco' : 'objecto'
const arrangements = [
  ['Horizontal', { left: 'Esquerda', center: 'Centro', right: 'Direita' }],
  ['Vertical', { top: 'Topo', middle: 'Meio', bottom: 'Base' }],
  ['Largura', { full: 'Total', wide: 'Ampla', half: '1/2', third: '1/3' }],
]
const layers = [['back', 'No fundo'], [-10, '−10'], [-1, 'Atrás'], [1, 'À frente'], [10, '+10'], ['front', 'No topo']]
const chartFields = [
  ['chart_labels', 'Rótulos', 'Recepção; Validação; Emissão'],
  ['chart_values', 'Valores', '0; 12,5; 9'],
  ['chart_colors', 'Paleta', '#0757B5; #176B43; #061F46'],
]

function positions(current, choices = props.options.imagePositionOptions) {
  if (!current || choices.some(choice => choice.value === current)) return choices
  return [{ value: current, label: 'Personalizada (' + current + ')' }, ...choices]
}

function focusTitle() {
  nextTick(() => editor.value?.querySelector('input')?.focus())
}

const invalid = computed(() => Object.entries(props.errors || {}).filter(([field]) =>
  field.startsWith('layout_schema.canvas_blocks.'),
))
watch(invalid, async errors => {
  if (!errors.length) return
  const index = Number(errors[0][0].split('.')[2])
  const block = props.canvas.blocks[index]
  if (!block) return
  props.canvas.id = block.id
  emit('invalid-block')
  await nextTick()
  const drawer = editor.value?.closest('details')
  if (drawer) drawer.open = true
  editor.value?.querySelector('[role=alert]')?.focus()
}, { immediate: true })
</script>

<template>
  <section class="objects" aria-label="Blocos posicionáveis">
    <header>
      <h3><Layers aria-hidden="true" /> Blocos posicionáveis</h3>
      <button type="button" class="ds-button ds-button-primary" @click="canvas.add(); focusTitle()">
        <Plus aria-hidden="true" /> Novo bloco
      </button>
    </header>
    <div class="workspace">
      <StudioBlockList :canvas="canvas" :scopes="options.canvasContentScopeOptions" />
      <div v-if="selectedCanvasBlock" ref="editor" class="panel">
        <header>
          <h4>Editar bloco</h4>
          <div class="actions">
            <button type="button" class="ds-icon-button" :aria-pressed="selectedCanvasBlock.is_locked"
              :aria-label="(selectedCanvasBlock.is_locked ? 'Desbloquear ' : 'Bloquear ') + noun"
              @click="selectedCanvasBlock.is_locked = !selectedCanvasBlock.is_locked">
              <Lock v-if="selectedCanvasBlock.is_locked" aria-hidden="true" />
              <LockOpen v-else aria-hidden="true" />
            </button>
            <button type="button" class="ds-icon-button" :aria-label="'Duplicar ' + noun" @click="canvas.duplicate(selectedCanvasBlock); focusTitle()">
              <Copy aria-hidden="true" />
            </button>
            <button type="button" class="ds-icon-button remove" :aria-label="'Apagar ' + noun" @click="canvas.remove(selectedCanvasBlock.id)">
              <Trash2 aria-hidden="true" />
            </button>
          </div>
        </header>
        <p v-if="selectedCanvasBlock.is_locked" class="hint">Posição e tamanho bloqueados na página.</p>
        <div v-if="invalid.length" tabindex="-1" role="alert">
          <p v-for="[field, message] in invalid" :key="field">
            {{ canvas.blocks[field.split('.')[2]]?.title }} · {{ message }}
          </p>
        </div>
        <div class="fields">
          <BaseInput v-model="selectedCanvasBlock.title" label="Título" maxlength="255" />
          <BaseSelect v-model="selectedCanvasBlock.block_kind" label="Tipo de bloco" :options="options.blockKindOptions"
            @update:model-value="kind => { if (kind === 'chart_snapshot') selectedCanvasBlock.flow_with_text ??= true }" />
          <BaseSelect v-model="selectedCanvasBlock.surface" label="Superfície" :options="canvas.surfaces" />
          <BaseSelect v-if="selectedCanvasBlock.surface === 'content'" v-model="selectedCanvasBlock.page_scope"
            label="Páginas do PDF" :options="options.canvasContentScopeOptions" />
          <BaseInput v-if="selectedCanvasBlock.surface === 'content' && selectedCanvasBlock.page_scope === 'specific'"
            v-model="selectedCanvasBlock.page_number" label="Página específica" type="number" min="1" max="999" />

          <template v-if="selectedCanvasBlock.block_kind === 'signature'">
            <BaseInput v-model="selectedCanvasBlock.signature_label" label="Etiqueta" />
            <BaseInput v-model="selectedCanvasBlock.signature_name" label="Nome ou variável" placeholder="{{customer_name}}" />
            <BaseInput v-model="selectedCanvasBlock.signature_title" label="Função ou cargo" />
            <BaseSelect v-model="selectedCanvasBlock.signature_line_style" label="Estilo da linha" :options="options.signatureLineStyleOptions" />
            <BaseSelect v-model="selectedCanvasBlock.signature_align" label="Alinhamento da assinatura" :options="options.signatureAlignOptions" />
            <label class="check"><CheckboxInput v-model="selectedCanvasBlock.signature_show_date" /> Mostrar campo de data</label>
            <BaseInput v-if="selectedCanvasBlock.signature_show_date" v-model="selectedCanvasBlock.signature_date_label"
              label="Texto do campo de data" placeholder="Data ____ / ____ / ______" />
            <fieldset class="wide source">
              <legend>Imagem da assinatura</legend>
              <StudioImageSource v-model="selectedCanvasBlock.signature_image" label="Imagem da assinatura" />
              <button type="button" class="ds-button ds-button-secondary" @click="media.open('selected-block', 'signature_image')">Escolher da galeria</button>
            </fieldset>
            <BaseSelect v-model="selectedCanvasBlock.signature_image_fit" label="Encaixe" :options="options.backgroundFitOptions" />
            <BaseSelect v-model="selectedCanvasBlock.signature_image_position" label="Foco da assinatura" :options="positions(selectedCanvasBlock.signature_image_position)" />
            <BaseInput v-model.number="selectedCanvasBlock.signature_image_width" label="Largura impressa (px)" type="number" min="24" max="360" />
            <BaseInput v-model.number="selectedCanvasBlock.signature_image_height" label="Altura impressa (px)" type="number" min="16" max="240" />
            <img v-if="safePreviewMediaUrl(selectedCanvasBlock.signature_image)" class="wide signature"
              :src="safePreviewMediaUrl(selectedCanvasBlock.signature_image)" alt="Pré-visualização da assinatura"
              :style="{
                width: (selectedCanvasBlock.signature_image_width || 180) + 'px',
                height: (selectedCanvasBlock.signature_image_height || 72) + 'px',
                objectFit: mediaObjectFit(selectedCanvasBlock.signature_image_fit),
                objectPosition: safeCssPositionValue(selectedCanvasBlock.signature_image_position),
              }" />
          </template>
          <template v-else-if="['image', 'stamp'].includes(selectedCanvasBlock.block_kind)">
            <fieldset class="wide source">
              <legend>Imagem principal</legend>
              <StudioImageSource v-model="selectedCanvasBlock.image_url" label="Imagem principal" />
              <button type="button" class="ds-button ds-button-secondary" @click="media.open('selected-block', 'image_url')">Escolher da galeria</button>
            </fieldset>
            <BaseInput v-model="selectedCanvasBlock.image_alt" class="wide" label="Texto alternativo" placeholder="Carimbo de aprovação" />
            <BaseSelect v-model="selectedCanvasBlock.image_fit" label="Ajuste da imagem" :options="options.backgroundFitOptions" />
            <BaseSelect v-model="selectedCanvasBlock.image_position" label="Posição da imagem" :options="positions(selectedCanvasBlock.image_position)" />
            <StudioImageFocus v-if="selectedCanvasBlock.image_url" :key="selectedCanvasBlock.id + '-image'" class="wide"
              v-model="selectedCanvasBlock.image_position" :source="selectedCanvasBlock.image_url"
              :fit="selectedCanvasBlock.image_fit" :alt="selectedCanvasBlock.image_alt || selectedCanvasBlock.title || 'Imagem'" />
            <p v-if="selectedCanvasBlock.block_kind === 'stamp'" class="wide hint">Para sobrepor o carimbo à assinatura, atribua ao carimbo uma camada superior.</p>
          </template>
          <template v-else-if="selectedCanvasBlock.block_kind === 'qr_code'">
            <BaseInput v-model="selectedCanvasBlock.qr_content" label="Conteúdo do QR" placeholder="{{document_code}}" maxlength="2048" />
            <BaseInput v-model="selectedCanvasBlock.qr_label" label="Legenda do QR" placeholder="Verificação digital" />
            <fieldset v-for="[field, label, fallback] in [['qr_foreground_color', 'Cor do QR', '#061F46'], ['qr_background_color', 'Fundo do QR', '#ffffff']]"
              :key="field" class="colour">
              <legend>{{ label }}</legend>
              <ColorInput v-model="selectedCanvasBlock[field]" :aria-label="'Escolher ' + label" :value="fallback" />
              <BaseInput v-model="selectedCanvasBlock[field]" :aria-label="label" :placeholder="fallback" />
            </fieldset>
            <BaseSelect v-model="selectedCanvasBlock.qr_error_correction" label="Tolerância de leitura" :options="options.qrErrorCorrectionOptions" />
            <BaseInput v-model.number="selectedCanvasBlock.qr_margin" label="Margem de segurança" type="number" min="0" max="32" />
            <p class="wide hint">Use a ligação pública de validação ou uma variável do documento. Confirme a leitura do código no PDF antes de emitir.</p>
          </template>
          <template v-else-if="selectedCanvasBlock.block_kind === 'chart_snapshot'">
            <label v-if="selectedCanvasBlock.surface === 'content'" class="check wide">
              <CheckboxInput v-model="selectedCanvasBlock.flow_with_text" /> Reservar espaço antes do texto
            </label>
            <p v-if="canvas.inline" class="wide hint">O texto começa abaixo do gráfico. Desmarque para o mover livremente sobre a página.</p>
            <BaseInput v-model="selectedCanvasBlock.chart_title" label="Título do gráfico" />
            <BaseSelect v-model="selectedCanvasBlock.chart_type" label="Tipo de gráfico" :options="options.chartTypeOptions" />
            <p class="wide hint">Separe os dados por linhas ou por ponto e vírgula. Use a vírgula para as casas decimais. O gráfico automático apresenta até 12 valores.</p>
            <BaseTextarea v-for="[field, label, sample] in chartFields" :key="field" :class="{ wide: field === 'chart_colors' }"
              :label="label" :model-value="Array.isArray(selectedCanvasBlock[field]) ? selectedCanvasBlock[field].join('; ') : selectedCanvasBlock[field]"
              :placeholder="sample" rows="3" spellcheck="false" @update:model-value="selectedCanvasBlock[field] = $event" />
            <fieldset v-for="[field, label, fallback] in [['chart_primary_color', 'Cor principal', '#0757B5'], ['chart_background_color', 'Fundo do gráfico', '#ffffff']]"
              :key="field" class="colour">
              <legend>{{ label }}</legend>
              <ColorInput v-model="selectedCanvasBlock[field]" :aria-label="'Escolher ' + label" :value="fallback" />
              <BaseInput v-model="selectedCanvasBlock[field]" :aria-label="label" :placeholder="fallback" />
            </fieldset>
            <label class="check"><CheckboxInput v-model="selectedCanvasBlock.chart_show_values" /> Mostrar valores no gráfico</label>
            <BaseInput v-model="selectedCanvasBlock.chart_caption" label="Legenda do gráfico" maxlength="1000" />
            <fieldset class="source wide">
              <legend>Imagem do gráfico</legend>
              <StudioImageSource v-model="selectedCanvasBlock.chart_image_url" label="Imagem do gráfico" />
              <button type="button" class="ds-button ds-button-secondary" @click="media.open('selected-block', 'chart_image_url')">Escolher da galeria</button>
            </fieldset>
            <BaseTextarea v-model="selectedCanvasBlock.chart_svg" class="wide" label="SVG do gráfico" rows="5" spellcheck="false"
              hint="O SVG ou a imagem substitui o gráfico automático." />
          </template>
          <BaseTextarea v-else v-model="selectedCanvasBlock.content_html" label="Conteúdo do bloco" class="wide" rows="8" spellcheck="false" />
        </div>

        <details>
          <summary><Move aria-hidden="true" /> Posição e camada <ChevronDown aria-hidden="true" /></summary>
          <div class="fields">
            <div class="wide presets">
              <button v-for="preset in options.canvasLayoutPresets" :key="preset.key" type="button"
                :title="preset.description" @click="canvas.arrange(preset.values)">{{ preset.label }}</button>
            </div>
            <fieldset v-for="[label, group] in arrangements" :disabled="label === 'Vertical' && canvas.inline" :key="label" class="segments">
              <legend>{{ label }}</legend>
              <button v-for="(text, position) in group" :key="position" type="button" @click="canvas.arrange(position)">{{ text }}</button>
            </fieldset>
            <BaseInput v-model="selectedCanvasBlock.z_index" label="Ordem visual" type="number" min="0" max="999" />
            <fieldset class="wide segments layer-order">
              <legend>Camada</legend>
              <button v-for="[level, text] in layers" :key="level" type="button" @click="canvas.layer(level)">{{ text }}</button>
            </fieldset>
            <BaseInput v-model="selectedCanvasBlock.x" label="Posição X (%)" type="number" min="0" max="100" step="any" />
            <BaseInput :disabled="canvas.inline" v-model="selectedCanvasBlock.y" label="Posição Y (%)" type="number" min="0" max="100" step="any" />
            <BaseInput v-model="selectedCanvasBlock.width" label="Largura (%)" type="number" min="1" max="100" step="any" />
            <BaseInput v-model="selectedCanvasBlock.min_height" label="Altura mínima (px)" type="number" min="0" max="4000" step="any" />
            <p v-if="!canvas.inline" class="wide hint">Na página, seleccione Mover e use as setas. Com Shift, as setas ajustam o tamanho. Esc cancela o arrasto. Ctrl ou ⌘ com D duplica o bloco.</p>
          </div>
        </details>
        <details>
          <summary><Paintbrush aria-hidden="true" /> Texto e contorno <ChevronDown aria-hidden="true" /></summary>
          <div class="fields">
            <BaseSelect v-model="selectedCanvasBlock.text_align" label="Alinhamento do texto" :options="options.textAlignmentOptions" />
            <BaseInput v-model="selectedCanvasBlock.font_size" label="Tamanho do texto (px)" type="number" min="8" max="72" />
            <BaseInput v-model="selectedCanvasBlock.line_height" label="Entrelinha" type="number" min="0.8" max="3" step="0.1" />
            <BaseInput v-model="selectedCanvasBlock.padding" label="Margem interior (px)" type="number" min="0" max="400" />
            <fieldset v-for="[field, label] in [['text_color', 'Cor do texto'], ['border_color', 'Cor do contorno']]" :key="field" class="colour">
              <legend>{{ label }}</legend>
              <ColorInput v-model="selectedCanvasBlock[field]" :aria-label="'Escolher ' + label" value="#061F46" />
              <BaseInput v-model="selectedCanvasBlock[field]" :aria-label="label" placeholder="#061F46" />
            </fieldset>
            <BaseInput v-model="selectedCanvasBlock.border_width" label="Espessura (px)" type="number" min="0" max="40" />
            <BaseInput v-model="selectedCanvasBlock.border_radius" label="Raio dos cantos (px)" type="number" min="0" max="2000" />
            <BaseInput v-model="selectedCanvasBlock.opacity" label="Opacidade do bloco" type="number" min="0.05" max="1" step="any" />
            <template v-if="canvas.report">
              <BaseSelect v-model="selectedCanvasBlock.shadow_preset" label="Sombra" :options="options.canvasShadowPresets" />
              <label class="wide">
                Rotação · {{ selectedCanvasBlock.rotation_deg || 0 }}°
                <RangeInput v-model.number="selectedCanvasBlock.rotation_deg" aria-label="Rotação" class="w-full" min="-45" max="45" step="1" />
              </label>
            </template>
          </div>
        </details>
        <details>
          <summary><Image aria-hidden="true" /> Fundo e imagem <ChevronDown aria-hidden="true" /></summary>
          <div class="fields">
            <fieldset class="source wide">
              <legend>Imagem de fundo do bloco</legend>
              <StudioImageSource v-model="selectedCanvasBlock.background_image" label="Imagem de fundo do bloco" />
              <button type="button" class="ds-button ds-button-secondary" @click="media.open('selected-block', 'background_image')">Escolher da galeria</button>
            </fieldset>
            <BaseSelect v-model="selectedCanvasBlock.background_image_fit" label="Ajuste do fundo" :options="options.backgroundFitOptions" />
            <BaseSelect v-model="selectedCanvasBlock.background_image_position" label="Posição do fundo"
              :options="positions(selectedCanvasBlock.background_image_position, options.backgroundPositionOptions)" />
            <StudioImageFocus v-if="selectedCanvasBlock.background_image" :key="selectedCanvasBlock.id + '-background'" class="wide"
              v-model="selectedCanvasBlock.background_image_position" :source="selectedCanvasBlock.background_image"
              :fit="selectedCanvasBlock.background_image_fit || 'cover'" alt="Fundo do bloco" />
            <fieldset v-for="[field, label, fallback] in [['background_color', 'Cor de fundo', '#ffffff'], ['overlay_color', 'Cor sobre a imagem', '#061F46']]"
              :key="field" class="colour">
              <legend>{{ label }}</legend>
              <ColorInput v-model="selectedCanvasBlock[field]" :aria-label="'Escolher ' + label" :value="fallback" />
              <BaseInput v-model="selectedCanvasBlock[field]" :aria-label="label" :placeholder="fallback" />
            </fieldset>
            <BaseInput v-model="selectedCanvasBlock.overlay_opacity" label="Opacidade da cor sobreposta" type="number" min="0" max="1" step="any" />
          </div>
        </details>
      </div>
    </div>
  </section>
</template>


<style scoped>
.objects {
  container-type: inline-size;
  margin-top: 24px;
  font-size: var(--type-body);
  color: var(--pl-fg);
}
header, h3, .actions, .segments, .presets, summary, .check {
  display: flex;
  gap: 8px;
  align-items: center;
}
header { flex-wrap: wrap; justify-content: space-between; }
h3, h4, summary { font-weight: 600; font-size: var(--type-lead); }
svg { width: 16px; height: 16px; flex-shrink: 0; }
.actions .ds-icon-button { width: 44px; height: 44px; }
.remove, [role=alert] { color: var(--pl-bad); }
[role=alert] { margin-top: 12px; overflow-wrap: anywhere; }
.workspace { display: grid; gap: 16px; align-items: start; margin-top: 12px; }
.workspace > *, fieldset, .fields > * { min-width: 0; }
.panel { background: var(--pl-bg); border: 1px solid var(--pl-line); padding: 12px; container-type: inline-size; }
.hint { color: var(--pl-muted); font-size: var(--type-caption); line-height: 1.5; }
.fields { display: grid; gap: 16px; margin-block: 16px 20px; }
.wide, .fields > :deep(.ds-field-group:has(.wide)) { grid-column: 1 / -1; }
.check { cursor: pointer; min-height: 44px; align-self: end; }
.signature { max-width: min(360px, 100%); max-height: 240px; margin-inline: auto; }
legend, .fields > label { font-weight: 500; margin-bottom: 8px; }
.source, .colour { display: grid; align-items: center; gap: 8px; }
.source > span { margin-top: 0; }
.colour { grid-template-columns: 44px minmax(0, 1fr); }
.colour input { width: 100%; }
summary {
  min-height: 48px;
  border-top: 1px solid var(--pl-line);
  cursor: pointer;
  list-style: none;
  color: var(--pl-accent-text);
}
summary::-webkit-details-marker { display: none; }
summary svg:last-child { margin-left: auto; }
details[open] > summary svg:last-child { transform: rotate(180deg); }
.segments, .presets { gap: 4px; flex-wrap: wrap; }
.segments button, .presets button {
  flex: 1 1 auto;
  min-height: 44px;
  padding: 8px;
  font-weight: 600;
  background: var(--pl-layer);
  border: 1px solid var(--pl-line);
}
.segments button:hover, .presets button:hover { border-color: var(--pl-accent); color: var(--pl-accent-text); }
@container (width < 30rem) {
  .layer-order { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); }
  .presets { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@container (width >= 52rem) {
  .workspace { grid-template-columns: minmax(224px, 1fr) minmax(0, 2.5fr); }
}
@container (width >= 30rem) {
  .fields { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .source { grid-template-columns: minmax(0, 1fr) auto; }
}
</style>
