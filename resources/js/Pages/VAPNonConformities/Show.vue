<script setup>
import { computed, ref } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import { Archive, Check, CopyPlus, Download, FileSpreadsheet, Paperclip, RotateCcw, SquarePen } from '@lucide/vue'
import ConfirmDialog from '@/Components/confirm-dialog.vue'
import Journey from '@/Components/plano/Journey.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { useFileDownload } from '@/Composables/useFileDownload'
import { useRecordArchive } from '@/Composables/useRecordArchive'
import NonConformityLifecycle from '@/Pages/VAPNonConformities/NonConformityLifecycle.vue'
import NonConformityTriage from '@/Pages/VAPNonConformities/NonConformityTriage.vue'
import { categories, isOpen, journeyOf, readiness, recurrenceLabels, severities, stageOf, stages } from '@/Support/nonConformity.mjs'
import { counted, formatDate, laboratoryInstant, timeFromNow } from '@/Utils/presentation.mjs'

const props = defineProps({
  can: { type: Object, default: () => ({}) },
  // The laboratory's sign-off for non-conformities: with 2, verification closes the dossier.
  closureSteps: { type: Number, default: 3 },
  nonConformity: { type: Object, required: true },
  // The agent it came from, when a person did not type it in.
  agent: { type: String, default: null },
  related: { type: Array, default: () => [] },
  team: { type: Array, default: () => [] },
})

const downloads = useFileDownload()
const lifecycle = ref(null)
const triaging = ref(false)
const showDeleteModal = ref(false)
const archive = useRecordArchive({
  destroyUrl: ids => route('vap_non_conformities.destroy', ids[0]),
  restoreUrl: ids => route('vap_non_conformities.restore', ids[0]),
  onSuccess: () => { showDeleteModal.value = false },
})

const stage = computed(() => stages[stageOf(props.nonConformity)])
const severity = computed(() => severities[props.nonConformity.severity])
const journey = computed(() => journeyOf(props.nonConformity, props.closureSteps === 2, value => formatDate(value)))
const overdue = computed(() => isOpen(props.nonConformity) && props.nonConformity.due_date && laboratoryInstant(props.nonConformity.due_date) < new Date())
const actions = computed(() => props.nonConformity.actions ?? [])
const attachments = computed(() => props.nonConformity.media_attachments ?? [])
const checklist = computed(() => readiness(props.nonConformity))
const missing = computed(() => checklist.value.filter(item => !item.done))
const owner = computed(() => props.nonConformity.assigned_to_user?.name ?? props.nonConformity.assigned_to)

const narratives = computed(() => [
  { label: 'O que aconteceu', value: props.nonConformity.description },
  { label: 'Causa raiz', value: props.nonConformity.root_cause, empty: 'Por determinar.' },
  { label: 'Acções correctivas', value: props.nonConformity.corrective_actions, empty: actions.value.length ? 'Descritas no plano de acções.' : 'Por definir.' },
  { label: 'Prevenção da repetição', value: props.nonConformity.preventive_actions, empty: 'Por definir.' },
  { label: 'Observações', value: props.nonConformity.comments },
].filter(item => item.value || item.empty))

const facts = computed(() => [
  { label: 'Responsável', value: owner.value || 'Por atribuir' },
  { label: 'Prazo', value: props.nonConformity.due_date ? `${formatDate(props.nonConformity.due_date, true)} (${timeFromNow(props.nonConformity.due_date)})` : 'Por definir', bad: overdue.value },
  { label: 'Categoria', value: categories[props.nonConformity.category] },
  { label: 'Departamento', value: props.nonConformity.department?.name },
  { label: 'Área', value: props.nonConformity.occurrence_area },
  { label: 'Equipamento', value: props.nonConformity.equipment_id },
  { label: 'Lote', value: props.nonConformity.batch_number },
  { label: 'Método', value: props.nonConformity.test_method },
  { label: 'Amostra', value: props.nonConformity.sample_id },
  { label: 'Reportada por', value: `${props.nonConformity.reported_by}${props.agent ? `, com o agente ${props.agent}` : ''}, ${formatDate(props.nonConformity.reported_at, true)}` },
  { label: 'Laboratório', value: props.nonConformity.lab?.name },
].filter(fact => fact.value))

/** The one thing to do now, in the words of the person who has to do it. */
const next = computed(() => {
  const record = props.nonConformity
  if (record.deleted_at) return null
  const action = lifecycle.value?.choices?.find(choice => choice !== 'reopen')
  if (isOpen(record)) {
    if (!owner.value || !record.due_date) return { text: 'Falta um responsável e um prazo para este desvio começar a ser tratado.', triage: props.can.edit }
    const gaps = missing.value.filter(item => item.key !== 'owner').map(item => item.label.toLowerCase())
    return { text: gaps.length ? `Antes de registar a resolução, complete: ${gaps.join(', ')}.` : 'O dossier está completo. Registe a resolução com a evidência do resultado.', edit: gaps.length > 0 && props.can.edit, action }
  }
  if (stageOf(record) === 'resolved') return { text: props.closureSteps === 2 ? 'Verifique a eficácia da resolução para encerrar o dossier.' : 'Verifique se a resolução eliminou a causa.', action }
  if (stageOf(record) === 'verified') return { text: 'A eficácia está confirmada. Falta encerrar o dossier.', action }
  return null
})

function openDeleteModal() {
  showDeleteModal.value = true
}

function closeDeleteModal() {
  if (archive.processing.value) return
  showDeleteModal.value = false
}

function deleteNc() {
  archive.submit('delete', [props.nonConformity.id])
}
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <Head :title="nonConformity.nc_number" />
    <PageHeader
      :trail="[{ title: 'Não conformidades', url: route('vap_non_conformities.index') }, { title: nonConformity.nc_number }]"
      :title="nonConformity.title"
      :lede="`${nonConformity.nc_number} · registada ${timeFromNow(nonConformity.reported_at)} por ${nonConformity.reported_by}`"
    >
      <template #badges>
        <StatusChip :tone="stage.tone">{{ stage.label }}</StatusChip>
        <StatusChip :tone="severity?.tone">Severidade {{ severity?.label.toLowerCase() }}</StatusChip>
        <StatusChip v-if="overdue" tone="bad">Prazo vencido</StatusChip>
      </template>
      <template #actions>
        <button type="button" class="ds-button ds-button-ghost" :disabled="downloads.processing.value" @click="downloads.download(route('vap_non_conformities.export.details.pdf', nonConformity.id))"><Download aria-hidden="true" /> PDF</button>
        <button type="button" class="ds-button ds-button-ghost" :disabled="downloads.processing.value" @click="downloads.download(route('vap_non_conformities.export.details.excel', nonConformity.id))"><FileSpreadsheet aria-hidden="true" /> Excel</button>
        <button v-if="can.archive && !nonConformity.deleted_at" type="button" class="ds-button ds-button-ghost" @click="openDeleteModal"><Archive aria-hidden="true" /> Arquivar</button>
        <button v-if="can.restore && nonConformity.deleted_at" type="button" class="ds-button ds-button-secondary" :disabled="archive.processing.value" @click="archive.submit('restore', [nonConformity.id])"><RotateCcw aria-hidden="true" /> Restaurar</button>
        <Link v-if="can.edit && !nonConformity.deleted_at" :href="route('vap_non_conformities.edit', nonConformity.id)" class="ds-button ds-button-secondary"><SquarePen aria-hidden="true" /> {{ nonConformity.status === 'closed' ? 'Observações' : 'Editar dossier' }}</Link>
      </template>
    </PageHeader>

    <p v-if="downloads.processing.value" role="status">A preparar exportação…</p>
    <p v-if="downloads.error.value" role="alert" class="ds-alert ds-alert-danger">{{ downloads.error.value }}</p>
    <p v-if="archive.failed.value && !showDeleteModal" role="alert" class="ds-alert ds-alert-danger">{{ archive.message.value }}</p>
    <p v-if="nonConformity.deleted_at" class="pl-banner text-sm">Arquivada · Histórico preservado</p>

    <Journey :steps="journey" label="Percurso da não conformidade" />

    <div class="pl-dossier-grid">
      <div class="grid min-w-0 gap-6">
        <section class="pl-panel" aria-labelledby="nc-investigation">
          <div class="pl-panel-head"><h2 id="nc-investigation" class="font-semibold">Investigação</h2></div>
          <dl>
            <div v-for="item in narratives" :key="item.label" class="pl-prose-row">
              <dt>{{ item.label }}</dt>
              <dd :class="{ 'pl-prose-none': !item.value }">{{ item.value || item.empty }}</dd>
            </div>
          </dl>
        </section>

        <section class="pl-panel" aria-labelledby="nc-actions">
          <div class="pl-panel-head">
            <h2 id="nc-actions" class="font-semibold">Plano de acções</h2>
            <span class="text-sm text-[var(--pl-muted)]">{{ actions.length ? counted(actions.length, 'acção', 'acções') : 'Sem acções' }}</span>
          </div>
          <DataTable v-if="actions.length">
            <thead><tr><th scope="col">Correcção imediata</th><th scope="col">Acção correctiva</th><th scope="col">Prazo</th></tr></thead>
            <tbody>
              <tr v-for="action in actions" :key="action.id" :data-archived="action.deleted_at ? '' : undefined">
                <td class="!whitespace-pre-line align-top">{{ action.correction || '—' }}</td>
                <td class="!whitespace-pre-line align-top">{{ action.corrective_action || '—' }}</td>
                <td class="align-top">
                  {{ action.due_at ? formatDate(action.due_at) : 'Sem prazo' }}
                  <StatusChip v-if="action.deleted_at" class="mt-1">Retirada do plano</StatusChip>
                  <span v-else-if="action.due_at" class="block text-xs text-[var(--pl-muted)]">{{ timeFromNow(action.due_at) }}</span>
                </td>
              </tr>
            </tbody>
          </DataTable>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Ainda não há acções com prazo próprio. Acrescente-as ao editar o dossier.</p>
        </section>

        <NonConformityLifecycle ref="lifecycle" :record="nonConformity" :can="can" :closure-steps="closureSteps" />
      </div>

      <aside class="grid min-w-0 gap-6">
        <section v-if="isOpen(nonConformity)" class="pl-panel" aria-labelledby="nc-readiness">
          <div class="pl-panel-head">
            <h2 id="nc-readiness" class="font-semibold">Pronto para resolver</h2>
            <span class="pl-num text-sm text-[var(--pl-muted)]">{{ checklist.length - missing.length }}/{{ checklist.length }}</span>
          </div>
          <ul class="divide-y divide-[var(--pl-line)]">
            <li v-for="item in checklist" :key="item.key" class="flex min-h-11 items-center gap-3 px-4 text-sm" :class="{ 'text-[var(--pl-muted)]': !item.done }">
              <span class="grid size-5 shrink-0 place-items-center border" :class="item.done ? 'border-[var(--pl-ok)] text-[var(--pl-ok)]' : 'border-[var(--pl-line-strong)]'"><Check v-if="item.done" class="size-3.5" aria-hidden="true" /></span>
              {{ item.label }}<span class="sr-only">{{ item.done ? ': preenchido' : ': em falta' }}</span>
            </li>
          </ul>
        </section>

        <section class="pl-panel" aria-labelledby="nc-facts">
          <div class="pl-panel-head">
            <h2 id="nc-facts" class="font-semibold">Identificação</h2>
            <button v-if="can.edit && isOpen(nonConformity) && !nonConformity.deleted_at" type="button" class="ds-link text-sm" @click="triaging = true">{{ owner ? 'Alterar atribuição' : 'Atribuir' }}</button>
          </div>
          <dl class="pl-facts">
            <div v-for="fact in facts" :key="fact.label" class="pl-fact"><dt>{{ fact.label }}</dt><dd :class="{ 'text-[var(--pl-bad)]': fact.bad }">{{ fact.value }}</dd></div>
          </dl>
        </section>

        <section class="pl-panel" aria-labelledby="nc-evidence">
          <div class="pl-panel-head"><h2 id="nc-evidence" class="font-semibold">Evidências</h2><span class="pl-num text-sm text-[var(--pl-muted)]">{{ attachments.length }}</span></div>
          <ul v-if="attachments.length" class="divide-y divide-[var(--pl-line)]">
            <li v-for="file in attachments" :key="file.id">
              <a :href="file.url" target="_blank" rel="noopener noreferrer" class="flex min-h-12 items-center gap-3 px-4 py-2 text-sm hover:bg-[var(--pl-layer)]">
                <Paperclip class="size-4 shrink-0 text-[var(--pl-muted)]" aria-hidden="true" />
                <span class="min-w-0 flex-1 break-words">{{ file.file_name || file.name }}<span class="sr-only"> (abre noutra janela)</span></span>
                <span class="pl-num shrink-0 text-xs text-[var(--pl-muted)]">{{ file.human_readable_size }}</span>
              </a>
            </li>
          </ul>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Sem ficheiros anexados.</p>
        </section>

        <section v-if="related.length || can.create" class="pl-panel" aria-labelledby="nc-related">
          <div class="pl-panel-head">
            <h2 id="nc-related" class="font-semibold">Repetições</h2>
            <Link v-if="can.create && !nonConformity.deleted_at" :href="route('vap_non_conformities.create', { repeats: nonConformity.id })" class="ds-link inline-flex items-center gap-1.5 text-sm"><CopyPlus class="size-4" aria-hidden="true" /> Voltou a acontecer</Link>
          </div>
          <ul v-if="related.length" class="divide-y divide-[var(--pl-line)]">
            <li v-for="item in related" :key="item.id" class="grid gap-1 px-4 py-3 text-sm">
              <Link :href="route('vap_non_conformities.show', item.id)" class="font-medium hover:text-[var(--pl-accent-text)]">{{ item.title }}</Link>
              <span class="text-xs text-[var(--pl-muted)]">{{ item.nc_number }} · {{ stages[stageOf(item)].label }} · {{ timeFromNow(item.reported_at) }}</span>
              <span class="text-xs text-[var(--pl-muted)]">Mesmo: {{ item.shared.map(key => recurrenceLabels[key].toLowerCase()).join(', ') }}</span>
            </li>
          </ul>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Nos últimos 12 meses, nenhum outro registo partilha o equipamento, lote, método ou área deste.</p>
        </section>
      </aside>
    </div>

    <NextStepBar v-if="next && (next.triage || next.edit || next.action)">
      {{ next.text }}
      <template #actions>
        <button v-if="next.triage" type="button" class="ds-button ds-button-primary" @click="triaging = true">Atribuir</button>
        <template v-else>
          <button v-if="next.action" type="button" class="ds-button" :class="next.edit ? 'ds-button-secondary' : 'ds-button-primary'" @click="lifecycle.choose(next.action)">{{ lifecycle?.labels[next.action] }}</button>
          <Link v-if="next.edit" :href="route('vap_non_conformities.edit', nonConformity.id)" class="ds-button ds-button-primary">Completar dossier</Link>
        </template>
      </template>
    </NextStepBar>

    <NonConformityTriage v-if="triaging" :record="nonConformity" :team="team" @closed="triaging = false" />
    <ConfirmDialog
      v-if="showDeleteModal"
      title="Arquivar não conformidade?"
      :description="`${nonConformity.nc_number} · ${nonConformity.title}. O histórico e os anexos ficam preservados no arquivo.`"
      confirm="Arquivar"
      cancel="Cancelar"
      variant="warning"
      :keep-open-on-confirm="true"
      :disabled="archive.processing.value"
      @confirmed="deleteNc"
      @canceled="closeDeleteModal"
    >
      <p v-if="archive.failed.value" role="alert" class="ds-field-error">{{ archive.message.value }}</p>
    </ConfirmDialog>
  </div>
</template>
