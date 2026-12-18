<script setup>
import { computed, onScopeDispose, ref } from 'vue'
import { Link, useHttp } from '@inertiajs/vue3'
import { ArrowLeft, Check, CloudUpload, FileImage } from '@lucide/vue'
import PageHeader from '@/Components/plano/PageHeader.vue'

defineProps({
  formats: { type: Object, required: true },
  maxKilobytes: { type: Number, required: true },
})

const dragging = ref(false)
const upload = useHttp({ file: null })
const entries = ref([])
const completed = computed(() => entries.value.filter(item => item.id).length)
let closed = false
let next = 0

onScopeDispose(() => {
  closed = true
  upload.cancel()
})

async function addFiles(files) {
  entries.value.push(...Array.from(files, file => ({ file, name: file.name })))
  dragging.value = false
  if (upload.processing) return

  while (!closed && next < entries.value.length) {
    const item = entries.value[next++]
    upload.clearErrors()
    upload.file = item.file
    item.sending = true
    const result = await upload.post(route('media.store')).catch(() => null)
    item.sending = false
    item.file = null
    if (result?.id) {
      item.id = result.id
      item.preview = result.preview_url
    } else {
      item.error = upload.errors.file || 'Não foi possível confirmar o envio. Consulte a biblioteca antes de repetir.'
    }
  }
  upload.defaults({ file: null }).reset()
}
</script>

<template>
  <div class="pl-page">
    <PageHeader title="Carregar imagens" lede="Adicione imagens à biblioteca para usar em modelos de relatórios e propostas.">
      <template #actions>
        <Link :href="route('media.index')" class="ds-button ds-button-secondary"><ArrowLeft aria-hidden="true" />Ver biblioteca</Link>
      </template>
    </PageHeader>

    <div class="grid max-w-4xl gap-6">
      <label class="grid cursor-pointer justify-items-center gap-3 border border-dashed px-4 py-8 text-center text-sm focus-within:outline-2 focus-within:outline-offset-4 focus-within:outline-[var(--pl-accent-text)] hover:bg-[var(--pl-layer)] sm:px-6 sm:py-12"
        :class="dragging ? 'border-[var(--pl-accent-text)] bg-[var(--pl-layer)]' : 'border-[var(--pl-line-strong)]'"
        @drop.prevent="addFiles($event.dataTransfer.files)" @dragover.prevent="dragging = true" @dragleave="dragging = false">
        <CloudUpload class="pointer-events-none size-8 text-[var(--pl-accent-text)]" aria-hidden="true" />
        <span class="ds-button ds-button-primary pointer-events-none">Escolher imagens</span>
        <span class="pointer-events-none">Ou arraste os ficheiros para aqui</span>
        <span id="upload-types" class="pointer-events-none text-[var(--pl-muted)]">{{ Object.values(formats).join(', ') }} · Até {{ maxKilobytes / 1024 }} MB por imagem</span>
        <FileInput class="sr-only" name="files" multiple :accept="Object.keys(formats).join(',')" aria-describedby="upload-types"
          @change="addFiles($event.target.files); $event.target.value = ''" />
      </label>

      <section v-if="entries.length" aria-labelledby="upload-title">
        <header class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
          <h2 id="upload-title" class="pl-d3">Carregamentos</h2>
          <p role="status" class="text-sm">{{ completed }} de {{ entries.length }} guardadas</p>
        </header>
        <p v-if="upload.processing" class="mb-3 text-sm text-[var(--pl-muted)]">Mantenha esta página aberta até ao fim do envio.</p>
        <ol class="pl-panel divide-y divide-[var(--pl-line)]">
          <li v-for="(item, index) in entries" :key="index" class="flex min-w-0 items-center gap-4 p-4 text-sm">
            <img v-if="item.preview" class="size-12 shrink-0 object-contain" width="48" height="48" :src="item.preview" alt="" loading="lazy" />
            <FileImage v-else class="size-12 shrink-0 p-3 text-[var(--pl-muted)]" aria-hidden="true" />
            <div class="min-w-0 flex-1">
              <p class="wrap-anywhere font-semibold">{{ item.name }}</p>
              <p v-if="item.id" class="flex items-center gap-1 text-[var(--pl-ok)]"><Check class="size-4" aria-hidden="true" />Guardada</p>
              <p v-else-if="item.error" class="ds-field-error" role="alert">{{ item.error }}</p>
              <progress v-else-if="item.sending" class="w-full accent-[var(--pl-accent)]" :value="upload.progress?.percentage" max="100" :aria-label="'Envio de ' + item.name" />
              <span v-else class="text-[var(--pl-muted)]">A aguardar</span>
            </div>
          </li>
        </ol>
      </section>
    </div>
  </div>
</template>
