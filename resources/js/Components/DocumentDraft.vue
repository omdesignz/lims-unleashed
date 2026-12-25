<script setup>
import { computed, onMounted, ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import FormPanel from '@/Components/plano/FormPanel.vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import BaseTextarea from '@/Components/base/BaseTextarea.vue'
import { shiftCalendarDay } from '@/Utils/presentation.mjs'
import { destinations, draftFilename, procedureTemplate, revisionGuard, titleOf } from '@/Support/documents.mjs'

const props = defineProps({
  origin: { type: Object, default: null },
  labId: { type: Number, default: null },
  document: { type: Object, default: null },
  version: { type: Object, default: null },
  folder: { type: String, default: null },
  folders: { type: Array, default: () => [] },
  types: { type: Array, default: () => [] },
  categories: { type: Array, default: () => [] },
})
const emit = defineEmits(['closed'])
const editing = Boolean(props.document)
const origin = props.origin?.source
const guard = editing ? revisionGuard(props.document) : { context_lab_id: props.labId }
const form = useForm({
  ...(origin ? { origin: { source_type: origin.type, source_id: origin.id, source_revision: origin.revision, reason: '', due_on: shiftCalendarDay(props.origin.today, 14) } } : {}),
  title: editing ? titleOf(props.document.name) : '', document_number: '', document_type: '', category: '',
  parent_id: props.folder, requires_review: true, text: '', change_reason: editing ? '' : 'Primeira emissão',
})
const loaded = ref(!editing)
const failed = ref(false)
const places = computed(() => destinations(props.folders))
const words = computed(() => form.text.trim().match(/\S+/gu)?.length ?? 0)
const sections = computed(() => form.text.split('\n').filter(line => /^\d+[.]\s+\S/.test(line)).slice(0, 20))

async function loadDraft() {
  failed.value = false
  try {
    const response = await fetch(route('file-manager.content', { file: props.document.id, version: guard.version_id }), { credentials: 'same-origin' })
    if (!response.ok || response.redirected) throw new Error()
    const original = new TextDecoder('utf-8', { fatal: true }).decode(await response.arrayBuffer())
    form.text = original
    form.defaults('text', original)
    loaded.value = true
  } catch { failed.value = true }
}
onMounted(() => { if (editing) loadDraft() })

function submit() {
  if (!loaded.value || form.processing) return
  form.clearErrors()
  const name = editing ? props.document.name : draftFilename(form.title)
  if (!name) return form.setError('title', 'Use um título mais curto, sem barras nem ponto inicial.')
  if (!form.text.trim() || form.text.trim() === procedureTemplate.trim()) return form.setError('text', 'Escreva o conteúdo do documento antes de guardar.')
  const file = new File([form.text], name, { type: 'text/plain' })
  if (file.size > 1_000_000) return form.setError('text', 'O editor suporta até 1 MB de texto. Use a opção de carregar ficheiro para documentos maiores.')
  form.transform(({ title, text, change_reason, ...metadata }) => ({
    ...guard, ...(!editing ? metadata : {}), file, change_reason,
  })).post(editing ? route('files.revise', props.document.id) : route('files.upload'), {
    forceFormData: true, preserveScroll: editing, onSuccess: () => emit('closed'),
  })
}
</script>

<template>
  <FormPanel :form="form" :title="editing ? 'Redigir a partir da ' + version.revision_code : 'Redigir documento'" size="wide" save="Guardar rascunho"
    :general="['context_lab_id', 'version_id', 'control_revision', 'file', 'requires_review', 'origin', 'origin.source_revision', 'origin.source_type', 'origin.source_id']" @submit="submit" @closed="emit('closed')">
    <div v-if="failed" role="alert" class="pl-banner pl-banner-bad text-sm">Não foi possível abrir o texto em UTF-8. Pode descarregar o original e carregar uma nova revisão. <button class="ds-link" type="button" @click="loadDraft">Tentar novamente</button></div>
    <p v-else-if="!loaded" role="status" class="pl-muted text-sm">A abrir a revisão…</p>
    <template v-else>
      <section v-if="origin" class="pl-form-grid">
        <p class="pl-span-2 text-sm"><strong>{{ origin.reference }} · {{ origin.name }}</strong><br>O rascunho fica na biblioteca e exige parecer independente. Este pedido só pode ser respondido depois da entrada em vigor.</p>
        <BaseTextarea v-model="form.origin.reason" label="Necessidade identificada" :rows="2" required maxlength="2000" :error="form.errors['origin.reason']" />
        <BaseInput v-model="form.origin.due_on" label="Responder até" type="date" :min="props.origin.today" required :error="form.errors['origin.due_on']" />
      </section>
      <section v-if="!editing" class="pl-form-grid">
        <BaseInput v-model="form.title" class="pl-span-2" label="Título" required maxlength="200" placeholder="Confirmação dos prazos de entrega" :error="form.errors.title" />
        <BaseInput v-model="form.document_number" label="Número" required maxlength="255" placeholder="IT-12" :error="form.errors.document_number" />
        <BaseInput v-model="form.document_type" label="Tipo" required list="draft-types" maxlength="255" placeholder="Instrução de trabalho" :error="form.errors.document_type" />
        <datalist id="draft-types"><option v-for="value in types" :key="value" :value="value" /></datalist>
        <BaseInput v-model="form.category" label="Categoria" list="draft-categories" maxlength="255" :error="form.errors.category" />
        <datalist id="draft-categories"><option v-for="value in categories" :key="value" :value="value" /></datalist>
        <RecordSelect v-if="!origin" v-model="form.parent_id" :records="places" label="Pasta" placeholder="Biblioteca, sem pasta" :error="form.errors.parent_id" />
      </section>
      <div v-else class="grid gap-1">
        <h3 class="font-semibold wrap-anywhere">{{ form.title }}</h3>
        <p class="pl-muted text-sm">O texto original fica no histórico. Guardar cria uma nova revisão em rascunho.<template v-if="document.in_force"> A {{ document.in_force.revision_code }} continua em vigor.</template></p>
      </div>
      <div class="grid gap-2">
        <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
          <button v-if="!form.text.trim()" class="ds-link" type="button" @click="form.text = procedureTemplate">Inserir estrutura de procedimento</button>
          <span v-else-if="sections.length" class="pl-muted">{{ sections.length }} secções</span>
          <span class="pl-muted ml-auto">Texto simples · {{ words }} {{ words === 1 ? 'palavra' : 'palavras' }}</span>
        </div>
        <BaseTextarea v-model="form.text" label="Conteúdo" :rows="16" maxlength="1000000" required placeholder="Escreva ou cole aqui o texto do documento." :error="form.errors.text" />
      </div>
      <BaseTextarea v-model="form.change_reason" :label="editing ? 'O que mudou' : 'Motivo da emissão'" :rows="2" required maxlength="1000" :error="form.errors.change_reason" />
      <label v-if="!editing && !origin" class="pl-choice"><CheckboxInput v-model="form.requires_review" class="ds-checkbox" /><span><strong>Parecer independente</strong><small>Exige pelo menos um revisor diferente do autor e de quem aprova, nesta e nas próximas revisões.</small></span></label>
    </template>
  </FormPanel>
</template>
