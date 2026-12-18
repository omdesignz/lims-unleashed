<script setup>
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ArrowDown } from '@lucide/vue'
import Layout from '@/Shared/Layouts/Layout.vue'
import PageHeader from '@/Components/plano/PageHeader.vue'
import LaboratorySetupGuide from '@/Components/LaboratorySetupGuide.vue'
import { usePermission } from '@/Composables/usePermissions'
import { sampleDate as formatDate } from '@/Utils/samplePresentation'
import { expiryHint, followUpBadge, readinessBadge, statusBadge, supplierDecisions, supplierRisks } from '@/Utils/qualityPresentation'

defineOptions({ layout: Layout })

const { hasPermission } = usePermission()
const props = defineProps({
  summary: { type: Object, required: true },
  coverage: { type: Object, required: true },
  expiringQualifications: Array,
  qualificationFollowUps: Array,
  renewalReadyQualifications: Array,
  dueSupplierAssessments: Array,
  receivingNonConformities: Array,
  dueDocumentReviews: Array,
})

const priorityCards = computed(() => [
  { target: 'competencias', label: 'Competências em risco', value: props.summary.expiring_qualifications },
  { target: 'recepcoes', label: 'Recepções com desvios', value: props.summary.receiving_non_conformities_open },
  { target: 'fornecedores', label: 'Fornecedores a rever', value: props.summary.supplier_assessments_due },
  { target: 'documentos', label: 'Documentos a rever', value: props.summary.documents_due_review },
])

const indicators = computed(() => [
  ['Reclamações em aberto', props.summary.open_complaints],
  ['Não conformidades em aberto', props.summary.open_non_conformities],
  ['Revisões de gestão planeadas', props.summary.scheduled_management_reviews],
  ['Registos ambientais de hoje', props.summary.environmental_entries_today],
  ['Competências expiradas', props.summary.expired_qualifications],
  ['Prontas para revisão', props.summary.renewal_ready_qualifications],
  ['Acompanhamentos próximos ou em atraso', props.summary.qualification_followups_due],
  ['Competências sem evidência', props.summary.qualifications_missing_evidence],
  ['Responsabilidades activas', props.summary.responsibility_assignments],
  ['Fontes de incerteza activas', props.summary.uncertainty_sources],
  ['Fornecedores de alto risco', props.summary.suppliers_high_risk],
  ['Pessoas sem qualificação válida', props.coverage.staff_without_valid_qualification],
])

const qualifications = computed(() => [
  { label: 'Validade', rows: props.expiringQualifications, badge: statusBadge, field: 'monitoring_status', empty: 'Sem competências expiradas ou a vencer.' },
  { label: 'Acompanhamento', rows: props.qualificationFollowUps, badge: followUpBadge, field: 'follow_up_state', empty: 'Sem acompanhamentos agendados ou em atraso.' },
  { label: 'Renovação', rows: props.renewalReadyQualifications, badge: readinessBadge, field: 'renewal_readiness', empty: 'Sem renovações pendentes.' },
])
</script>

<template>
  <div class="pl-page space-y-6">
    <PageHeader title="Gestão da qualidade" lede="As revisões incluem prazos vencidos e os próximos 45 dias. Cada lista mostra até 12 registos.">
      <template #actions>
        <Link v-if="hasPermission('view_occurrences')" :href="route('vap_non_conformities.index')" class="ds-button ds-button-primary">Não conformidades</Link>
      </template>
    </PageHeader>

    <nav class="pl-cells" aria-label="Prioridades de qualidade">
      <a v-for="card in priorityCards" :key="card.target" :href="`#${card.target}`" class="pl-cell">
        <span class="flex items-center justify-between gap-2 text-sm font-semibold">
          {{ card.label }} <ArrowDown aria-hidden="true" class="size-4 shrink-0" />
        </span>
        <span class="pl-cell-value">{{ card.value }}</span>
      </a>
    </nav>

    <LaboratorySetupGuide :coverage="coverage" :summary="summary" />

    <section id="competencias" tabindex="-1" class="space-y-3">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-xl font-semibold">Competências</h2>
        <Link v-if="hasPermission('view_users')" :href="route('users.index')" class="ds-button ds-button-secondary">Rever pessoas</Link>
      </div>
      <div class="grid gap-4 xl:grid-cols-3">
        <article v-for="group in qualifications" :key="group.field" class="ds-card p-5">
          <h3 class="text-base font-semibold">{{ group.label }}</h3>
          <ul v-if="group.rows.length" class="divide-y divide-[var(--ds-border)]">
            <li v-for="row in group.rows" :key="row.id" class="space-y-2 py-4 text-sm wrap-anywhere">
              <p class="font-semibold">{{ row.user?.name || 'Pessoa por identificar' }}</p>
              <p>{{ row.capability }} · {{ row.department?.name || 'Sem departamento' }}</p>
              <span class="ds-badge" :class="group.badge(row[group.field]).className">{{ group.badge(row[group.field]).label }}</span>
              <p v-if="group.field === 'monitoring_status'" class="text-[var(--ds-text-muted)]">
                {{ formatDate(row.authorized_until) }} · {{ expiryHint(row) }}
              </p>
              <p v-else-if="group.field === 'follow_up_state'" class="text-[var(--ds-text-muted)]">
                Próxima acção até {{ formatDate(row.follow_up_due_at) }} · {{ readinessBadge(row.renewal_readiness).label }}
              </p>
              <p v-else class="text-[var(--ds-text-muted)]">Evidência · {{ row.training_reference || 'Não registada' }}</p>
            </li>
          </ul>
          <p v-else class="mt-2 text-sm text-[var(--ds-text-muted)]">{{ group.empty }}</p>
        </article>
      </div>
    </section>

    <div class="grid gap-4 lg:grid-cols-2">
      <section id="recepcoes" tabindex="-1" class="ds-card p-5">
        <h2 class="font-semibold">Não conformidades na recepção</h2>
        <ul v-if="receivingNonConformities.length" class="divide-y divide-[var(--ds-border)]">
          <li v-for="record in receivingNonConformities" :key="record.id" class="space-y-2 py-4 text-sm wrap-anywhere">
            <Link v-if="hasPermission('view_occurrences')" :href="route('vap_non_conformities.show', record.id)" class="font-semibold underline underline-offset-4">{{ record.nc_number }} · {{ record.title }}</Link>
            <p v-else class="font-semibold">{{ record.nc_number }} · {{ record.title }}</p>
            <p>{{ record.department?.name || 'Sem departamento' }} · Lote ou referência {{ record.batch_number || 'por registar' }}</p>
            <p>{{ formatDate(record.reported_at) }} · {{ $t(`gestlab.general.labels.vap_non_conformities.status.${record.status}`) }} · Gravidade {{ $t(`gestlab.general.labels.vap_non_conformities.severity.${record.severity}`) }}</p>
          </li>
        </ul>
        <p v-else class="mt-2 text-sm text-[var(--ds-text-muted)]">Sem não conformidades abertas na recepção.</p>
      </section>
      <section id="fornecedores" tabindex="-1" class="ds-card p-5">
        <h2 class="font-semibold">Fornecedores a rever</h2>
        <ul v-if="dueSupplierAssessments.length" class="divide-y divide-[var(--ds-border)]">
          <li v-for="assessment in dueSupplierAssessments" :key="assessment.id" class="space-y-2 py-4 text-sm wrap-anywhere">
            <p class="font-semibold">{{ assessment.supplier?.name || 'Fornecedor por identificar' }} · {{ assessment.department?.name || 'Todos os departamentos' }}</p>
            <p>{{ supplierRisks[assessment.risk_level] }} · {{ assessment.total_score }}/100 · {{ supplierDecisions[assessment.status] }}</p>
            <p>Rever até {{ formatDate(assessment.next_review_at) }}</p>
          </li>
        </ul>
        <p v-else class="mt-2 text-sm text-[var(--ds-text-muted)]">Sem avaliações com revisão prevista.</p>
        <Link v-if="hasPermission('view_isuppliers')" :href="route('supplier-assessments.index')" class="ds-button ds-button-secondary mt-4">Avaliar fornecedores</Link>
      </section>
      <section id="documentos" tabindex="-1" class="ds-card p-5 lg:col-span-2">
        <h2 class="font-semibold">Documentos a rever</h2>
        <ul v-if="dueDocumentReviews.length" class="divide-y divide-[var(--ds-border)]">
          <li v-for="document in dueDocumentReviews" :key="document.id" class="grid gap-2 py-4 text-sm wrap-anywhere sm:grid-cols-3">
            <p class="font-semibold">{{ document.name }}</p>
            <p>{{ document.owner?.name || 'Sem responsável' }}</p>
            <p>Rever até {{ formatDate(document.review_due_at) }}</p>
          </li>
        </ul>
        <p v-else class="mt-2 text-sm text-[var(--ds-text-muted)]">Sem documentos com revisão prevista.</p>
        <Link :href="route('file-manager')" class="ds-button ds-button-secondary mt-4">Abrir controlo documental</Link>
      </section>
    </div>

    <section class="ds-panel overflow-hidden">
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--ds-border)] p-5">
        <h2 class="text-base font-semibold">Indicadores do SGQ</h2>
        <div class="flex flex-wrap gap-2">
          <Link v-if="hasPermission(['view_users', 'manage_responsibilities'])" :href="route('responsibility-matrix.index')" class="ds-button ds-button-secondary">Responsabilidades</Link>
          <Link v-if="hasPermission(['view_parameters', 'manage_uncertainty_sources'])" :href="route('uncertainty-sources.index')" class="ds-button ds-button-secondary">Fontes de incerteza</Link>
        </div>
      </div>
      <dl class="grid gap-x-6 px-5 sm:grid-cols-2">
        <div v-for="[label, count] in indicators" :key="label" class="flex items-center justify-between gap-4 border-b border-[var(--ds-border)] py-3 text-sm">
          <dt>{{ label }}</dt>
          <dd class="font-semibold tabular-nums">{{ count }}</dd>
        </div>
      </dl>
      <p class="p-5 text-xs leading-5 text-[var(--ds-text-muted)]">Os indicadores reflectem os registos existentes. A ausência de ocorrências não comprova conformidade nem acreditação.</p>
    </section>
  </div>
</template>
