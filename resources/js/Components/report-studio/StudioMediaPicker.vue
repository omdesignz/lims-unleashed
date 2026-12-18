<script setup>
import { computed, ref } from 'vue'
import { trans } from 'laravel-vue-i18n'
import { DialogTitle } from '@headlessui/vue'
import { ImageOff, Search, X } from '@lucide/vue'
import Modal from '@/Components/modal.vue'
import StudioChoices from './StudioChoices.vue'
import StudioImageUpload from './StudioImageUpload.vue'
import { safePreviewMediaUrl } from '@/Support/report-studio-preview-safety.mjs'

const props = defineProps({
  media: { type: Object, required: true },
  label: { type: String, required: true },
})
const search = ref('')
const kind = ref('all')
const manualUrl = ref('')
const manualError = ref('')
const unavailable = ref(new Set())
const copy = (key, values = {}) => trans(`gestlab.general.labels.vap_report_studios.studio.media_picker.${key}`, values)
const fold = value => String(value || '').normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()
const kinds = computed(() => {
  const counts = { all: props.media.library.length }
  for (const item of props.media.library) counts[item.kind] = (counts[item.kind] || 0) + 1
  return counts
})
const filtered = computed(() => {
  const query = fold(search.value.trim())
  return props.media.library.filter(asset => {
    if (kind.value !== 'all' && asset.kind !== kind.value) return false
    return !query || [asset.label, asset.source, asset.author, asset.mime_type, asset.url, copy(`kinds.${asset.kind}`)]
      .some(value => fold(value).includes(query))
  })
})

function applyUrl() {
  const url = safePreviewMediaUrl(manualUrl.value)
  if (!url) {
    manualError.value = 'Indique uma ligação válida para a imagem.'
    return
  }
  props.media.choose({ url, label: copy('manual_url_label'), source: copy('manual_source') })
}
</script>

<template>
  <Modal show max-width="6xl" :closeable="!media.busy" @close="media.close">
    <div class="flex max-h-[calc(100dvh-2rem)] flex-col sm:max-h-[calc(100dvh-8rem)]" :class="{ 'h-[42rem]': media.library.length }">
      <header class="flex items-start justify-between gap-3 border-b border-[var(--pl-line)] bg-[var(--pl-bg)] p-4 sm:p-6">
        <div class="min-w-0">
          <DialogTitle class="text-xl font-semibold">{{ copy('title') }}</DialogTitle>
          <p class="mt-1 break-words text-sm text-[var(--pl-muted)]">{{ copy('target_label', { target: label }) }}</p>
        </div>
        <button type="button" class="ds-button ds-button-secondary" :aria-label="copy('close')" :disabled="media.busy" @click="media.close">
          <X aria-hidden="true" /><span class="hidden sm:inline">{{ copy('close') }}</span>
        </button>
      </header>
      <div class="min-h-0 flex-1 space-y-4 overflow-y-auto overscroll-contain p-4 sm:p-6">
        <StudioImageUpload v-if="media.limits" :limits="media.limits" :busy="media.busy" :label="copy('add_title')" @files="media.send" />
        <details :open="!media.limits && !media.library.length">
          <summary class="cursor-pointer py-2 text-sm font-semibold text-[var(--pl-accent)]">{{ copy('manual_advanced') }}</summary>
          <form class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end" @submit.prevent="applyUrl">
            <BaseInput v-model="manualUrl" :label="copy('manual_url_label')" :error="manualError" :placeholder="copy('manual_url_placeholder')"
              inputmode="url" autocomplete="off" :disabled="media.busy" @input="manualError = ''" />
            <button type="submit" class="ds-button ds-button-primary" :disabled="!manualUrl.trim() || media.busy">{{ copy('apply_url') }}</button>
          </form>
        </details>
        <template v-if="media.library.length">
          <BaseInput v-model="search" type="search" label="Pesquisar na biblioteca" :placeholder="copy('search_placeholder')">
            <template #leading><Search aria-hidden="true" /></template>
          </BaseInput>
          <div class="flex flex-wrap gap-2" role="group" aria-label="Filtrar por tipo de imagem">
            <button v-for="(count, value) in kinds" :key="value" type="button" :aria-pressed="value === kind" @click="kind = value"
              class="ds-button h-8" :class="value === kind ? 'ds-button-primary' : 'ds-button-secondary'">
              {{ copy(`kinds.${value}`) }} <span class="tabular-nums">{{ count }}</span>
            </button>
          </div>
          <p role="status" class="sr-only">{{ filtered.length }} de {{ media.library.length }} imagens</p>
          <StudioChoices v-if="filtered.length" :key="kind + search" label="Imagens recentes" :count="filtered.length">
            <li v-for="asset in filtered" :key="asset.id">
              <button type="button" :disabled="media.busy" @click="media.choose(asset)"
                class="flex w-full min-w-0 flex-col border border-[var(--pl-line)] bg-[var(--pl-bg)] text-left text-sm hover:border-[var(--pl-accent)]">
                <span class="grid h-24 w-full place-items-center bg-[var(--pl-raised)] p-2 sm:h-32">
                  <ImageOff v-if="unavailable.has(asset.id)" aria-label="Pré-visualização indisponível" />
                  <img v-else :src="asset.url" alt="" loading="lazy" class="h-20 w-full object-contain sm:h-28" @error="unavailable.add(asset.id)" />
                </span>
                <span class="w-full p-3 [overflow-wrap:anywhere]">
                  <strong class="block font-semibold">{{ asset.label }}</strong>
                  <span class="mt-1 block text-xs text-[var(--pl-muted)]">{{ asset.source }} · {{ asset.author || copy('current_session') }}</span>
                </span>
              </button>
            </li>
          </StudioChoices>
          <p v-else role="status" class="py-4 text-sm">Nenhuma imagem corresponde à pesquisa. Experimente outro nome ou tipo.</p>
        </template>
        <p v-else class="text-sm text-[var(--pl-muted)]">{{ media.limits ? 'A biblioteca ainda não tem imagens.' : 'A biblioteca de imagens é gerida pela administração.' }}</p>
      </div>
      <p v-if="media.error" role="alert" class="border-t border-[var(--pl-line)] p-4 text-sm text-[var(--pl-bad)]">{{ media.error }}</p>
      <p v-else-if="media.busy" role="status" class="p-4 text-sm">{{ media.progress == null ? 'A preparar a imagem…' : copy('upload_progress', { progress: media.progress }) }}</p>
    </div>
  </Modal>
</template>
