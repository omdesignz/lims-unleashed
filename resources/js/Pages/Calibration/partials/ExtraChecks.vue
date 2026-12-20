<script setup>
import { computed } from 'vue'
import { toNumber } from '@/Support/calibration.mjs'
import { figuresIn, formatMeasure } from '@/Support/calibrationJobs.mjs'

/** Tests made once for the whole instrument: repeatability at one load and eccentricity on the plate. */
const props = defineProps({
  run: { type: Object, required: true },
  results: { type: Object, default: () => ({}) },
  unit: { type: String, default: '' },
  readonly: Boolean,
})
const emit = defineEmits(['change'])

const repeatability = computed(() => props.run.checks?.repeatability)
const eccentricity = computed(() => props.run.checks?.eccentricity)
// The centre first, then around the plate, as the procedures number them.
const places = computed(() => {
  const around = (eccentricity.value?.readings.length ?? 1) - 1
  return [{ left: 50, top: 50, name: 'centro' }, ...Array.from({ length: around }, (_, index) => {
    const angle = (2 * Math.PI * index) / around - (3 * Math.PI) / 4
    return { left: 50 + 34 * Math.cos(angle), top: 50 + 34 * Math.sin(angle), name: `posição ${index + 2}` }
  })]
})
const largest = computed(() => props.results.eccentricity?.largest ?? null)
const invalid = value => value !== '' && toNumber(value) === null

function paste(event, readings, from) {
  const figures = figuresIn(event.clipboardData?.getData('text') ?? '')
  if (figures.length < 2) return
  event.preventDefault()
  figures.slice(0, readings.length - from).forEach((figure, index) => { readings[from + index] = figure.replace('.', ',') })
  emit('change')
}
</script>

<template>
  <div class="cal-checks">
    <section v-if="repeatability" aria-labelledby="check-repeatability">
      <h3 id="check-repeatability" class="font-semibold">Repetibilidade</h3>
      <p class="mt-1 text-sm text-[var(--pl-muted)]">A mesma carga, posta e retirada a cada leitura.</p>
      <div class="cal-load">
        <span>Carga</span>
        <strong v-if="readonly" class="pl-num">{{ repeatability.load || '—' }}</strong>
        <BaseInput v-else v-model="repeatability.load" class="pl-num" inputmode="decimal" aria-label="Carga da repetibilidade" @update:model-value="emit('change')" />
        <span>{{ unit }}</span>
      </div>
      <ol class="cal-list">
        <li v-for="(reading, index) in repeatability.readings" :key="index">
          <span class="pl-num text-[var(--pl-muted)]">{{ index + 1 }}</span>
          <span v-if="readonly" class="pl-num">{{ reading || '—' }}</span>
          <BaseInput v-else v-model="repeatability.readings[index]" class="pl-num" inputmode="decimal" autocomplete="off" :aria-label="`Repetibilidade, leitura ${index + 1}`" :aria-invalid="invalid(reading)" @update:model-value="emit('change')" @paste="paste($event, repeatability.readings, index)" />
        </li>
      </ol>
      <p class="mt-3 text-sm">Desvio-padrão <strong class="pl-num">{{ results.repeatability ? formatMeasure(Number(results.repeatability.deviation.toPrecision(2))) : '—' }}</strong> {{ unit }}</p>
    </section>

    <section v-if="eccentricity" aria-labelledby="check-eccentricity">
      <h3 id="check-eccentricity" class="font-semibold">Excentricidade</h3>
      <p class="mt-1 text-sm text-[var(--pl-muted)]">A mesma carga em cada posição do prato.</p>
      <div class="cal-load">
        <span>Carga</span>
        <strong v-if="readonly" class="pl-num">{{ eccentricity.load || '—' }}</strong>
        <BaseInput v-else v-model="eccentricity.load" class="pl-num" inputmode="decimal" aria-label="Carga da excentricidade" @update:model-value="emit('change')" />
        <span>{{ unit }}</span>
      </div>
      <div class="cal-plate">
        <div v-for="(place, index) in places" :key="index" class="cal-place" :style="{ left: `${place.left}%`, top: `${place.top}%` }">
          <span class="pl-num">{{ index + 1 }}</span>
          <strong v-if="readonly" class="pl-num">{{ eccentricity.readings[index] || '—' }}</strong>
          <BaseInput v-else v-model="eccentricity.readings[index]" class="pl-num" inputmode="decimal" autocomplete="off" :aria-label="`Excentricidade, ${place.name}`" :aria-invalid="invalid(eccentricity.readings[index])" @update:model-value="emit('change')" @paste="paste($event, eccentricity.readings, index)" />
          <small v-if="index && results.eccentricity?.differences?.[index] !== null && results.eccentricity?.differences?.[index] !== undefined" class="pl-num" :data-largest="Math.abs(results.eccentricity.differences[index]) === largest || undefined">{{ results.eccentricity.differences[index] > 0 ? '+' : '' }}{{ formatMeasure(Number(results.eccentricity.differences[index].toPrecision(3))) }}</small>
        </div>
      </div>
      <p class="mt-3 text-sm">Maior diferença para o centro <strong class="pl-num">{{ largest === null ? '—' : formatMeasure(Number(largest.toPrecision(3))) }}</strong> {{ unit }}</p>
    </section>
  </div>
</template>

<style scoped>
.cal-checks { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 280px), 1fr)); gap: 1px; background: var(--pl-line); }
.cal-checks > section { background: var(--pl-bg); padding: 16px; }
.cal-load { display: flex; align-items: center; gap: 8px; margin-top: 12px; font-size: var(--type-body); }
.cal-load :deep(.ds-field) { width: 120px; min-height: 36px; }
.cal-list { display: grid; gap: 6px; margin-top: 12px; }
.cal-list li { display: grid; grid-template-columns: 24px minmax(0, 160px); align-items: center; gap: 8px; }
.cal-list :deep(.ds-field) { min-height: 36px; }
.cal-plate { position: relative; width: min(100%, 360px); aspect-ratio: 1; margin-top: 12px; border: 1px solid var(--pl-line-strong); }
.cal-plate::before { position: absolute; inset: 8%; border: 1px dashed var(--pl-line-strong); content: ''; }
.cal-place { position: absolute; display: grid; width: 104px; justify-items: center; gap: 2px; transform: translate(-50%, -50%); background: var(--pl-bg); padding: 2px; }
.cal-place > span { color: var(--pl-muted); font-size: var(--type-caption); }
.cal-place :deep(.ds-field) { min-height: 36px; padding-inline: 6px; text-align: center; }
.cal-place small { color: var(--pl-muted); font-size: var(--type-caption); }
.cal-place small[data-largest] { color: var(--pl-fg); font-weight: 600; }
@media (max-width: 767px) { .cal-place { width: 88px; } }
</style>
