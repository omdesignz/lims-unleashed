import { computed, onScopeDispose, reactive, ref, watch } from 'vue'
import { useHttp, usePage } from '@inertiajs/vue3'
import { uploadedStudioAssetKind } from '@/Support/report-studio-media-assets.mjs'

export function useStudioMedia(assets, context, apply) {
  const page = usePage()
  const library = ref([...assets()])
  const signatures = computed(() => library.value.filter(asset => ['profile_signature', 'uploaded_signature'].includes(asset.kind)))
  const target = ref(null)
  const error = ref('')
  const read = useHttp({})
  const upload = useHttp({ file: null, studio_asset_context: context, studio_asset_kind: null })
  const busy = computed(() => upload.processing || read.processing)
  const limits = computed(() => page.props.studioUpload)
  let disposed = false

  watch(assets, items => { library.value = [...items] })
  onScopeDispose(() => {
    disposed = true
    read.cancel()
    upload.cancel()
  })

  function open(scope = 'selected-block', field = 'image_url', options = {}) {
    if (busy.value) return
    error.value = ''
    target.value = { scope, field, ...options }
  }

  function close() {
    if (busy.value) return
    error.value = ''
    target.value = null
  }

  async function choose(item, callback = apply) {
    if (busy.value) return
    error.value = ''
    if (item.studio_url && !item.pdf_url) {
      const result = await read.get(item.studio_url).catch(() => null)
      if (disposed) return
      if (result?.asset?.id !== item.id || !result?.asset?.pdf_url) {
        error.value = 'Não foi possível abrir a imagem. Verifique o acesso, o tamanho e se ainda está disponível.'
        return
      }
      item = result.asset
    }
    callback(item, target.value)
    close()
  }

  async function send(files, callback = apply) {
    if (busy.value || !limits.value || !files?.length) return
    if (files.length !== 1) {
      error.value = 'Seleccione apenas uma imagem de cada vez.'
      return
    }
    error.value = ''
    upload.clearErrors()
    upload.studio_asset_kind = uploadedStudioAssetKind(target.value || { scope: 'document-background' })
    upload.file = files[0]
    const result = await upload.post(route('media.store')).catch(() => null)
    if (disposed) return
    upload.defaults({ file: null }).reset('file')
    if (!result?.asset?.pdf_url) {
      error.value = upload.errors.file || 'Não foi possível confirmar o envio. Consulte a biblioteca antes de repetir.'
      return
    }
    library.value.unshift(result.asset)
    callback(result.asset, target.value)
    close()
  }

  return reactive({ library, signatures, target, limits, busy, error, progress: computed(() => upload.progress?.percentage), open, close, choose, send })
}
