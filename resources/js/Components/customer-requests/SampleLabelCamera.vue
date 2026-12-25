<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Camera, CameraOff } from '@lucide/vue'

const props = defineProps({ disabled: Boolean })
const emit = defineEmits(['scan'])
const controls = ref(null)
const video = ref(null)
const status = ref('idle')
const error = ref('')
const guidance = ref('')
let stream
let timer
let version = 0

function stop() {
  version++
  clearTimeout(timer)
  stream?.getTracks().forEach(track => track.stop())
  stream = null
  if (video.value) video.value.srcObject = null
  status.value = 'idle'
  guidance.value = ''
}

async function start() {
  if (status.value !== 'idle' || props.disabled) return
  const current = ++version
  error.value = ''
  status.value = 'loading'
  try {
    const Detector = window.BarcodeDetector
    if (!navigator.mediaDevices?.getUserMedia || !Detector || !(await Detector.getSupportedFormats()).includes('qr_code')) {
      error.value = 'A leitura por câmara não está disponível neste navegador. Utilize o leitor de bancada ou introduza o código impresso.'
      status.value = 'idle'
      return
    }
    if (version !== current) return
    const reader = new Detector({ formats: ['qr_code'] })
    const camera = await navigator.mediaDevices.getUserMedia({ audio: false, video: { facingMode: { ideal: 'environment' } } })
    if (version !== current) {
      camera.getTracks().forEach(track => track.stop())
      return
    }
    stream = camera
    stream.getVideoTracks()[0]?.addEventListener('ended', () => { if (version === current) stop() }, { once: true })
    video.value.srcObject = stream
    await video.value.play()
    if (version !== current) return
    status.value = 'active'
    await nextTick()
    if (version !== current) return
    controls.value.scrollIntoView({ block: 'center' })
    let last = ''
    async function readFrame() {
      if (version !== current) return
      try {
        const codes = await reader.detect(video.value)
        if (version !== current) return
        guidance.value = codes.length > 1 ? 'Enquadre uma única etiqueta.' : 'Aponte a câmara para o código QR.'
        const code = codes.length === 1 ? codes[0].rawValue : ''
        if (code && code !== last) emit('scan', code)
        last = code
        timer = window.setTimeout(readFrame, 250)
      } catch {
        if (version !== current) return
        stop()
        error.value = 'A leitura foi interrompida. Volte a abrir a câmara ou utilize o código impresso.'
      }
    }
    await readFrame()
  } catch {
    if (version !== current) return
    stop()
    error.value = 'Não foi possível abrir a câmara. Verifique a permissão ou introduza o código impresso.'
  }
}

function pauseIfHidden() {
  if (document.hidden) stop()
}
watch(() => props.disabled, disabled => { if (disabled) stop() })
defineExpose({ stop })
onMounted(() => document.addEventListener('visibilitychange', pauseIfHidden))
onBeforeUnmount(() => {
  stop()
  document.removeEventListener('visibilitychange', pauseIfHidden)
})
</script>

<template>
  <div ref="controls" class="space-y-3">
    <button v-if="status === 'idle'" type="button" class="ds-button ds-button-secondary" :disabled="disabled" @click="start">
      <Camera aria-hidden="true" />Abrir câmara
    </button>
    <div v-else class="flex flex-wrap items-center justify-between gap-2">
      <p class="text-sm" role="status">{{ status === 'loading' ? 'A abrir a câmara…' : guidance }}</p>
      <button type="button" class="ds-button ds-button-secondary" @click="stop"><CameraOff aria-hidden="true" />Fechar câmara</button>
    </div>
    <slot />
    <video v-show="status === 'active'" ref="video" playsinline muted class="max-h-72 w-full bg-black object-contain" aria-label="Leitor de etiquetas QR" />
    <p v-if="error" class="ds-field-error" role="alert">{{ error }}</p>
  </div>
</template>
