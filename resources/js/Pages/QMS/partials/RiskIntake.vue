<script setup>
import { computed } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { Plus } from '@lucide/vue'
import RecordSelect from '@/Components/plano/RecordSelect.vue'
import { reviewErrors } from '@/Support/managementReviews.mjs'

const props = defineProps({
  draft: { type: Object, required: true }, risks: { type: Array, required: true },
  linked: { type: Array, required: true }, labId: { type: Number, required: true },
})
defineEmits(['create'])
const source = props.draft.source
const choices = computed(() => props.risks.filter(risk => risk.status === 'open' && !risk.closed_at && !props.linked.some(link => link.id === risk.id))
  .map(row => ({ id: row.id, name: row.title, code: row.reference, optionDetail: row.label + ' · ' + (row.owner || 'Por atribuir'), revision: row.revision })))
const form = useForm({ id: null, await_resolution: ['non_conformity', 'corrective_action'].includes(source.type) })
function link() {
  const match = choices.value.find(row => row.id === form.id)
  if (!match) return form.setError('id', 'Escolha o registo a associar.')
  form.transform(data => ({
    context_lab_id: props.labId, revision: match.revision, operation: 'link',
    source_type: source.type, source_id: source.id, source_stamp: source.stamp, await_resolution: data.await_resolution,
  })).post(route('risks.treatment', match.id), { ...reviewErrors(form) })
}
</script>

<template>
  <div class="pl-dossier-grid">
    <section class="pl-panel min-w-0 self-start">
      <header class="pl-panel-head"><h2 class="font-semibold">Registo de origem</h2><Link :href="source.url" class="ds-link text-sm">{{ source.reference }}</Link></header>
      <div class="grid gap-3 p-5 text-sm wrap-anywhere">
        <p class="pl-d3">{{ source.title }}</p><p class="text-[var(--pl-muted)]">{{ source.state }}</p>
      </div>
      <form class="grid gap-4 border-t border-[var(--pl-line)] p-5 text-sm" @submit.prevent="link">
        <template v-if="choices.length">
          <RecordSelect v-model="form.id" :records="choices" label="Associar a um registo existente" placeholder="Procurar por referência ou título" />
          <label v-if="['non_conformity','corrective_action','audit_check'].includes(source.type)" class="flex items-start gap-2">
            <CheckboxInput v-model="form.await_resolution" class="ds-checkbox mt-0.5 shrink-0" />
            Exigir a conclusão na origem antes de confirmar a eficácia ou a decisão.
          </label>
          <p v-if="form.hasErrors" role="alert" class="ds-field-error">{{ Object.values(form.errors).join(' ') }}</p>
        </template>
        <p v-else>Não há outros registos em aberto disponíveis para associação.</p>
        <div class="flex flex-wrap gap-3">
          <button v-if="choices.length" type="submit" class="ds-button ds-button-primary" :disabled="form.processing">Associar registo</button>
          <button type="button" class="ds-button" :class="choices.length ? 'ds-button-secondary' : 'ds-button-primary'" :disabled="form.processing" @click="$emit('create')"><Plus aria-hidden="true" /> Criar novo registo</button>
        </div>
      </form>
    </section>
    <aside class="pl-panel min-w-0 self-start">
      <header class="pl-panel-head"><h2 class="pl-k">Já associados · {{ linked.length }}</h2></header>
      <ul v-if="linked.length" class="divide-y divide-[var(--pl-line)] text-sm">
        <li v-for="item in linked" :key="item.id" class="grid gap-1 p-4 wrap-anywhere">
          <Link class="ds-link" :href="item.url">{{ item.reference }} · {{ item.title }}</Link>
          <p class="text-xs text-[var(--pl-muted)]">{{ item.label }} · {{ item.owner || 'Por atribuir' }}</p>
        </li>
      </ul>
      <p v-else class="p-5 text-sm text-[var(--pl-muted)]">Ainda não há riscos ou oportunidades associados a esta origem.</p>
    </aside>
  </div>
</template>
