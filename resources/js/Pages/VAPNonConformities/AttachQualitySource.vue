<script setup>
import { ref } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import { Link2, Search } from '@lucide/vue'
import BaseInput from '@/Components/base/BaseInput.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import NonConformityPanel from './NonConformityPanel.vue'
import { formatDate } from '@/Utils/presentation.mjs'

const props = defineProps({
  source: { type: Object, required: true },
  records: { type: Array, required: true },
})
const selected = ref(null)
const term = ref('')
const searching = ref(false)
const searched = ref('')
const error = ref('')
const link = useForm({ source: null, request_id: '', workflow_revision: null, evidence: '', attachment_files: [] })
function search() {
  if (searching.value) return
  const candidate = term.value.trim()
  const { kind, id } = props.source
  error.value = ''
  searching.value = true
  router.get(route('vap_non_conformities.create'), { [kind]: id, candidate: candidate || undefined }, {
    only: ['linkable'], preserveState: true, preserveScroll: true, replace: true,
    onSuccess: () => { searched.value = candidate },
    onError: errors => { error.value = Object.values(errors).join(' ') },
    onHttpException: () => { error.value = 'Não foi possível consultar os dossiers.'; return false },
    onNetworkError: () => { error.value = 'Falha de ligação. Tente novamente.'; return false },
    onFinish: () => { searching.value = false },
  })
}
function preview(record) {
  const { kind, id, revision } = props.source
  link.defaults({
    source: { kind, id, revision }, request_id: crypto.randomUUID(),
    workflow_revision: record.workflow_revision, evidence: '', attachment_files: [],
  })
  link.resetAndClearErrors()
  selected.value = record
}
function submit() {
  if (link.processing || !selected.value) return
  link.post(route('vap_non_conformities.work', [selected.value.id, 'link']), {
    onSuccess: () => { selected.value = null },
    onHttpException: () => { link.setError('request', 'Reveja o dossier seleccionado. A ligação não foi confirmada.'); return false },
    onNetworkError: () => { link.setError('request', 'Ligação interrompida. Pode repetir sem duplicar o registo.'); return false },
  })
}
</script>

<template>
  <section class="pl-panel">
    <details :open="records.length > 0 || undefined">
      <summary class="cursor-pointer p-4 text-sm font-semibold">
        {{ records.length && !searched ? 'Há dossiers em aberto com a mesma amostra ou lote' : 'O desvio já foi registado? Associar a um dossier existente' }}
      </summary>
      <div class="grid gap-3 px-4 pb-4 text-sm">
        <p class="text-[var(--pl-muted)]">Procure dossiers abertos deste laboratório que ainda não têm origem de CQ. Confirme se descrevem o mesmo desvio.</p>
        <form class="flex flex-wrap items-center gap-2" role="search" @submit.prevent="search">
          <BaseInput v-model="term" type="search" class="min-w-0 flex-1" aria-label="Pesquisar dossier" placeholder="Número ou título do dossier" maxlength="160" />
          <button type="submit" class="ds-button ds-button-secondary" :disabled="searching"><Search aria-hidden="true" /> Procurar</button>
        </form>
        <p v-if="error" class="ds-field-error" role="alert">{{ error }}</p>
        <p v-else-if="searching" role="status">A procurar…</p>
        <p v-else-if="searched && !records.length" role="status">Nenhum dossier disponível para “{{ searched }}”.</p>
        <ul v-if="!searching && records.length" class="divide-y divide-[var(--pl-line)]">
          <li v-for="item in records" :key="item.id" class="flex flex-wrap items-center justify-between gap-3 py-2">
            <div class="min-w-0 flex-1 wrap-anywhere">
              <a :href="route('vap_non_conformities.show', item.id)" class="ds-link" target="_blank" rel="noopener">{{ item.nc_number }} · {{ item.title }} <span class="sr-only">(abre noutra janela)</span></a>
              <p class="text-xs text-[var(--pl-muted)]">{{ formatDate(item.reported_at) }} · {{ item.assigned_to || 'Sem responsável' }}</p>
            </div>
            <button type="button" class="ds-button ds-button-secondary" @click="preview(item)"><Link2 aria-hidden="true" /> Associar</button>
          </li>
        </ul>
        <p v-if="records.length === 8" class="text-xs text-[var(--pl-muted)]">A mostrar os oito mais recentes. Restrinja a pesquisa para ver outros resultados.</p>
      </div>
    </details>
    <NonConformityPanel v-if="selected" v-model:files="link.attachment_files" title="Confirmar ligação ao CQ" :description="source.label"
      submit-label="Confirmar ligação" :processing="link.processing" :errors="link.errors" :dirty="link.isDirty"
      :disabled="!!link.errors.source || !!link.errors.workflow_revision" @close="selected = null" @submit="submit">
      <p class="font-semibold wrap-anywhere">{{ selected.nc_number }} · {{ selected.title }}</p>
      <p class="text-sm">A ligação fica no histórico e activa o acompanhamento por acção. Um lote de CQ associado aguarda a verificação de eficácia. Os dados preenchidos para um novo dossier não serão transferidos.</p>
      <BaseTextarea v-model="link.evidence" required label="Motivo da associação" hint="Como confirmou que se trata do mesmo desvio?" maxlength="10000" :rows="4" :error="link.errors.evidence" />
    </NonConformityPanel>
  </section>
</template>
