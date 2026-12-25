import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { approvedResultCounts, sampleDate, sampleText, sampleStatusTones, sampleTypeLabels } from '../../resources/js/Utils/samplePresentation.js'

const page = readFileSync(new URL('../../resources/js/Pages/VAPSamples/Show.vue', import.meta.url), 'utf8')
const review = readFileSync(new URL('../../resources/js/Components/InternalQualityReview.vue', import.meta.url), 'utf8')
const queue = readFileSync(new URL('../../resources/js/Pages/VAPSamples/Queue.vue', import.meta.url), 'utf8')

test('queue quick view links to full record and shares safe date formatting', () => {
  assert.match(queue, /route\('vap_samples.show', selected.id\)/)
  assert.match(queue, /Abrir ficha completa/)
  assert.ok(queue.includes('sampleStatusTones[selected.status]'))
  assert.ok(queue.includes('sampleStatusTones[sample.status]'))
  assert.match(queue, /sampleDate as date/)
})

test('sample presentation handles absent values, literal text, arrays and zero', () => {
  assert.equal(sampleText(0), '0')
  assert.equal(sampleText(null), 'Não registado')
  assert.equal(sampleText({ internal: true }), 'Não registado')
  assert.equal(sampleText(['Microbiologia', null, {}, 'Química']), 'Microbiologia, Química')
  assert.equal(sampleText('<script>alert(1)</script>'), '<script>alert(1)</script>')
  assert.doesNotMatch(page, /v-html|JSON\.stringify|<pre/)
})

test('dates distinguish missing and malformed data and preserve date-only day', () => {
  assert.equal(sampleDate(null), 'Por registar')
  assert.equal(sampleDate('not-a-date'), 'Data inválida')
  assert.match(sampleDate('2026-09-27'), /27/)
  assert.match(sampleDate('2026-09-27T12:30:00', true), /12:30/)
})

test('result summary uses actual result counts, not analysis count', () => {
  assert.deepEqual(approvedResultCounts(), { approved: 0, total: 0 })
  assert.deepEqual(approvedResultCounts([{ results_summary: { approved: 2, total: 4 } }, {}, { results_summary: { approved: '1', total: '2' } }]), { approved: 3, total: 6 })
  assert.equal(sampleStatusTones.EN_PAUSA, 'wait')
  assert.equal(sampleStatusTones.COMPLETADO, 'ok')
  assert.equal(sampleTypeLabels.MATERIA_PRIMA, 'Matéria-prima')
  assert.equal(sampleTypeLabels.RAW_MATERIAL, 'Matéria-prima')
  assert.match(page, /info.quality_control_purpose/)
  assert.match(page, /info.qc_decision/)
})

test('detail follows the Plano dossier template with keyboard accessible tabs', () => {
  for (const token of ['PageHeader', 'Journey', 'pl-dossier-grid', 'pl-facts', 'NextStepBar', 'TabGroup', 'TabList', 'TabPanel']) assert.ok(page.includes(token), token)
  assert.doesNotMatch(page, /ds-card|ds-panel|font-black|transition-all|<Transition/)
  assert.match(page, /route\('vap_samples.queue'\)/)
  assert.match(page, /A análise começa aqui/)
  assert.match(page, /Nenhum descarte registado/)
})

test('quality decisions require explicit input and permission, with accessible feedback', () => {
  assert.match(page, /<InternalQualityReview v-if="isInternalQcSample"/)
  assert.match(page, /:can-edit="canEdit && workflowSummary.can_decide"/)
  assert.match(page, /hasPermission\('edit_samples'\)/)
  assert.match(review, /useForm\(\{ decision: '', notes: '', reference: '', revision: props.releaseGate.revision/)
  assert.match(review, /v-if="canEdit && releaseGate.can_change"/)
  assert.match(review, /qcDecisionForm.processing \|\| !qcDecisionForm.decision \|\| releaseDecisionBlocked/)
  assert.match(review, /aria-describedby="sample-qc-decision-help"/)
  assert.match(review, /role="alert"/)
  assert.match(review, /role="status"/)
  assert.match(review, /onSuccess: \(\) => \{[\s\S]*?qcDecisionForm.resetAndClearErrors\(\)/)
  assert.match(review, /<ConfirmDialog v-if="confirming"/)
  assert.match(page, /target="_blank" rel="noopener"/)
})

test('the dossier names its sample reference as a reference, not a bare code', () => {
  assert.match(page, /const dossierReference = computed\(\(\) => props\.workflowSummary\.linked_lab_code \|\| props\.sample\.collection_product\?\.code \|\| ''\)/)
  assert.match(page, /<abbr title="Referência" class="no-underline">Ref\.<\/abbr> \{\{ dossierReference \}\}/)
  assert.match(page, /Sem referência/)
  assert.doesNotMatch(page, /'Sem código'/)
})
