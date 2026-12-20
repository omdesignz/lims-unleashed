<script setup>
import { computed } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import { Printer, SquarePen, TriangleAlert } from '@lucide/vue'
import Journey from '@/Components/plano/Journey.vue'
import NextStepBar from '@/Components/plano/NextStepBar.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import StatusChip from '@/Components/plano/StatusChip.vue'
import { usePermission } from '@/Composables/usePermissions'
import Layout from '@/Shared/Layouts/Layout.vue'
import { stageOf, stages } from '@/Support/nonConformity.mjs'
import { describeOccurrenceEntry, nextEvidence, occurrenceJourney, occurrenceStages } from '@/Support/occurrences.mjs'
import { counted, daysUntil, formatDate } from '@/Utils/presentation.mjs'

defineOptions({ layout: Layout })

const props = defineProps({
  record: { type: Object, required: true },
  history: { type: Array, default: () => [] },
  nonConformities: { type: Array, default: () => [] },
})

const { hasPermission } = usePermission()
const occurrence = computed(() => props.record?.data ?? props.record ?? {})
const stage = computed(() => occurrenceStages[occurrence.value.stage])
const isOverdue = computed(() => occurrence.value.implementation_date_overdue)
const daysLate = computed(() => Math.abs(daysUntil(occurrence.value.implementation_date) ?? 0))
const timeline = computed(() => occurrenceJourney(occurrence.value, formatDate))
const next = computed(() => nextEvidence(occurrence.value))
const entries = computed(() => props.history.map(describeOccurrenceEntry))

const yesNo = (value, yes = 'Sim', no = 'Não') => (value === null || value === undefined ? 'Por verificar' : value ? yes : no)
const treatment = computed(() => [
  ['Causa identificada', occurrence.value.cause_corrective_actions, 'Por apurar.'],
  ['Efeito observado', occurrence.value.effect_corrective_actions],
  ['Análise', occurrence.value.analysis],
].filter(([, value, missing]) => value || missing))
const clientProcess = computed(() => [
  ['Avisado da abertura', occurrence.value.client_process_open_notification_date && formatDate(occurrence.value.client_process_open_notification_date)],
  ['Avisado do fecho', occurrence.value.client_process_close_notification_date && formatDate(occurrence.value.client_process_close_notification_date)],
  ['Aceitação', occurrence.value.client_acceptance === null || occurrence.value.client_acceptance === undefined ? null : yesNo(occurrence.value.client_acceptance, 'Aceite', 'Rejeitada')],
  ['Comentários', occurrence.value.client_acceptance_comments],
].filter(([, value]) => value))
const facts = computed(() => [
  ['Responsável', occurrence.value.user || occurrence.value.responsible_name || 'Por indicar'],
  ['Categoria', occurrence.value.category],
  ['Origem', occurrence.value.origin],
  ['Secção', occurrence.value.department],
  ['Estado interno', occurrence.value.status],
  ['Avisada em', occurrence.value.notification_date && formatDate(occurrence.value.notification_date)],
].filter(([, value]) => value))

const print = () => window.print()
</script>

<template>
  <div class="pl-page space-y-6" data-template="dossier">
    <Head :title="occurrence.occurrence_no" />
    <PageHeader :trail="[{ title: 'Ocorrências', url: route('occurrences.index') }, { title: occurrence.occurrence_no }]" :title="occurrence.occurrence_no">
      <template #badges>
        <StatusChip :tone="stage?.tone">{{ stage?.label }}</StatusChip>
      </template>
      <template #actions>
        <button type="button" class="ds-button ds-button-secondary" @click="print"><Printer aria-hidden="true" /> Imprimir</button>
        <Link v-if="hasPermission('add_occurrences') && !nonConformities.length" :href="route('vap_non_conformities.create', { occurrence: occurrence.id })" class="ds-button ds-button-secondary"><TriangleAlert aria-hidden="true" /> Abrir não conformidade</Link>
        <Link v-if="hasPermission('edit_occurrences')" :href="route('occurrences.edit', { occurrence: occurrence.id })" class="ds-button ds-button-secondary"><SquarePen aria-hidden="true" /> Editar</Link>
      </template>
    </PageHeader>

    <Journey :steps="timeline" label="Percurso da ocorrência" />

    <p v-if="isOverdue" role="status" class="pl-banner pl-banner-bad text-sm"><span><strong>Acção correctiva fora do prazo</strong> há {{ counted(daysLate, 'dia') }}. Devia estar feita a {{ formatDate(occurrence.implementation_date) }}.</span></p>
    <p v-else-if="occurrence.was_effective === false && !occurrence.date_closed" role="status" class="pl-banner pl-banner-warn text-sm"><span>A acção tomada não resultou.</span></p>

    <div class="pl-dossier-grid">
      <div class="min-w-0 space-y-6">
        <section class="pl-panel" aria-labelledby="occurrence-text">
          <div class="pl-panel-head"><h2 id="occurrence-text" class="font-semibold">O que aconteceu</h2></div>
          <p class="max-w-prose whitespace-pre-wrap p-4 leading-7 sm:p-6">{{ occurrence.issue_description || 'Sem descrição registada.' }}</p>
        </section>

        <section class="pl-panel" aria-labelledby="occurrence-cause">
          <div class="pl-panel-head"><h2 id="occurrence-cause" class="font-semibold">Análise de causa e efeito</h2></div>
          <dl>
            <div v-for="[label, value, missing] in treatment" :key="label" class="pl-prose-row"><dt>{{ label }}</dt><dd :class="{ 'text-[var(--pl-muted)]': !value }">{{ value || missing }}</dd></div>
          </dl>
        </section>

        <section class="pl-panel" aria-labelledby="occurrence-action">
          <div class="pl-panel-head"><h2 id="occurrence-action" class="font-semibold">Acção correctiva e eficácia</h2></div>
          <dl>
            <div class="pl-prose-row"><dt>Acção</dt><dd :class="{ 'text-[var(--pl-muted)]': !occurrence.corrective_action }">{{ occurrence.corrective_action || 'Por definir.' }}</dd></div>
            <div class="pl-prose-row"><dt>Prazo</dt><dd :class="{ 'font-medium text-[var(--pl-bad)]': isOverdue }">{{ occurrence.implementation_date ? formatDate(occurrence.implementation_date) : 'Por marcar' }}</dd></div>
            <div class="pl-prose-row"><dt>Resultou?</dt><dd>{{ yesNo(occurrence.was_effective, 'Sim, eficaz', 'Não resultou') }}</dd></div>
          </dl>
        </section>

        <section v-if="clientProcess.length" class="pl-panel" aria-labelledby="occurrence-client">
          <div class="pl-panel-head"><h2 id="occurrence-client" class="font-semibold">Processo com o cliente</h2></div>
          <dl>
            <div v-for="[label, value] in clientProcess" :key="label" class="pl-prose-row"><dt>{{ label }}</dt><dd>{{ value }}</dd></div>
          </dl>
        </section>

        <section v-if="occurrence.obs" class="pl-panel" aria-labelledby="occurrence-notes">
          <div class="pl-panel-head"><h2 id="occurrence-notes" class="font-semibold">Observações internas</h2></div>
          <p class="max-w-prose whitespace-pre-wrap p-4 leading-7 sm:p-6">{{ occurrence.obs }}</p>
        </section>
      </div>

      <aside class="min-w-0 space-y-6">
        <section class="pl-panel" aria-labelledby="occurrence-facts">
          <div class="pl-panel-head"><h2 id="occurrence-facts" class="font-semibold">Dados</h2></div>
          <dl class="pl-facts">
            <div v-for="[label, value] in facts" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd>{{ value }}</dd></div>
          </dl>
        </section>

        <section class="pl-panel" aria-labelledby="occurrence-controls">
          <div class="pl-panel-head"><h2 id="occurrence-controls" class="font-semibold">Controlos associados</h2></div>
          <ul class="divide-y divide-[var(--pl-line)] text-sm">
            <li v-for="[label, on] in [['Critérios de não conformidade', occurrence.has_non_conformity_terms], ['Rever matriz de risco', occurrence.update_risk_matrix], ['Orçamento de correcção', occurrence.has_risk_correction_budget]]" :key="label" class="flex items-center justify-between gap-3 px-4 py-3">
              <span>{{ label }}</span><span :class="on ? 'font-semibold' : 'text-[var(--pl-muted)]'">{{ on ? 'Sim' : 'Não' }}</span>
            </li>
          </ul>
          <p v-if="!occurrence.has_risk_correction_budget && occurrence.reason_for_no_risk_correction_budget" class="border-t border-[var(--pl-line)] px-4 py-3 text-sm leading-6 text-[var(--pl-muted)]">{{ occurrence.reason_for_no_risk_correction_budget }}</p>
        </section>

        <section v-if="nonConformities.length" class="pl-panel" aria-labelledby="occurrence-nc">
          <div class="pl-panel-head"><h2 id="occurrence-nc" class="font-semibold">Não conformidades ligadas</h2></div>
          <ul>
            <li v-for="item in nonConformities" :key="item.id" class="grid gap-1 border-b border-[var(--pl-line)] px-4 py-3 text-sm last:border-b-0">
              <Link :href="route('vap_non_conformities.show', item.id)" class="font-medium hover:text-[var(--pl-accent-text)]">{{ item.title }}</Link>
              <span class="flex items-center justify-between gap-3 text-xs text-[var(--pl-muted)]"><span class="pl-num">{{ item.nc_number }}</span><StatusChip :tone="stages[stageOf(item)]?.tone">{{ stages[stageOf(item)]?.label }}</StatusChip></span>
            </li>
          </ul>
        </section>

        <section class="pl-panel" aria-labelledby="occurrence-history">
          <div class="pl-panel-head"><h2 id="occurrence-history" class="font-semibold">Histórico</h2></div>
          <ol v-if="entries.length" class="pl-history">
            <li v-for="entry in entries" :key="entry.id" :data-tone="entry.tone">
              <h3>{{ entry.title }}</h3>
              <p class="text-xs text-[var(--pl-muted)]">{{ entry.actor || 'Sistema' }} · <time class="pl-num" :datetime="entry.at">{{ formatDate(entry.at, true) }}</time></p>
            </li>
          </ol>
          <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Sem alterações registadas.</p>
        </section>
      </aside>
    </div>

    <!-- The dossier never changes the record by itself: every step opens the form at the part that is missing. -->
    <NextStepBar v-if="hasPermission('edit_occurrences')" :label="next ? 'Próximo passo' : 'Encerrada'">
      {{ next ? next.text : 'O dossier está completo.' }}
      <template v-if="next" #actions>
        <Link :href="`${route('occurrences.edit', { occurrence: occurrence.id })}#${next.section}`" class="ds-button ds-button-primary">{{ next.action }}</Link>
      </template>
    </NextStepBar>
  </div>
</template>
