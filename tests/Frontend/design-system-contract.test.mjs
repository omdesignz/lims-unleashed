import assert from 'node:assert/strict'
import { existsSync, readFileSync, readdirSync } from 'node:fs'
import test from 'node:test'
import { parse } from 'vue/compiler-sfc'
import { auditValues, revisionValue } from '../../resources/js/Pages/QualityCertificates/ISORevisions/revisionPresentation.mjs'
import { areaKeyForPath } from '../../resources/js/Support/navigationAreas.js'

test('record searches drop old filters and pagination, retain category and only offer dates when supported', () => {
  assert.match(recordsTableSource, /onCleanup\(\(\) => window.clearTimeout\(timer\)\)/)
  assert.match(recordsTableSource, /"page", "search", "filter", "trashed"/)
  assert.match(recordsTableSource, /url.searchParams.delete\(key\)/)
  assert.match(recordsTableSource, /router.get\(url.pathname \+ url.search, data/)
  assert.match(recordsTableSource, /v-if="dateFilter"/)
  assert.ok(recordsTableSource.indexOf('@click="clearQueryFilters"') < recordsTableSource.indexOf('v-if="dateFilter"'))
  assert.match(recordsTableSource, /if \(dateHint.value\) return/)
  assert.match(occurrencesIndexSource, /<RecordsTable\s+date-filter/)
  for (const register of [warehousesIndexSource, counterAnalysisIndexSource, programmedCollectionsIndexSource, tradeCertificateRegisterSource]) {
    assert.match(register, /:create-action="false"/)
    assert.doesNotMatch(register, /@create-record|date-filter/)
  }
  assert.match(warehousesIndexSource, /@saved="closeSite" @close="closeSite"/)
  assert.match(customersEditSource, /<CustomerForm :form="form" editing/)
})

test('collapsible panels never let important layout utilities override Vue visibility', () => {
  const root = new URL('../../resources/js/', import.meta.url)
  const invalid = []
  for (const file of readdirSync(root, { recursive: true }).filter(path => path.endsWith('.vue'))) {
    const source = readFileSync(new URL(file, root), 'utf8')
    if (!source.includes('v-show')) continue
    const { descriptor } = parse(source, { filename: file })
    function visit({ props = [], children = [], loc }) {
      if (props.some(prop => prop.name === 'show')) {
        const classes = props.find(prop => prop.name === 'class')?.value?.content ?? ''
        if (/(?:^|\s|:)(?:grid|inline-grid|flex|inline-flex|block|inline-block|table)(?:$|\s)/.test(classes)) {
          invalid.push([file, loc.start.line, classes])
        }
      }
      for (const child of children) visit(child)
    }
    if (descriptor.template?.ast) visit(descriptor.template.ast)
  }
  assert.deepEqual(invalid, [])
})

test('all record summaries pair terms with values and the application shell owns its main landmark', () => {
  const root = new URL('../../resources/js/', import.meta.url)
  const invalid = []
  for (const file of readdirSync(root, { recursive: true }).filter(path => path.endsWith('.vue'))) {
    const source = readFileSync(new URL(file, root), 'utf8')
    if (!/<(?:dl|dt|dd|main)\b/.test(source)) continue
    if (!file.startsWith('Pages/Public/') && !file.includes('Layout') && !file.includes('AuthExperienceShell')) {
      assert.doesNotMatch(source, /<main\b/, file)
    }
    const { descriptor, errors } = parse(source, { filename: file })
    assert.deepEqual(errors, [], file)
    function visit(element, parent, grandparent) {
      const tag = element.tag
      const grouped = parent === 'div' && grandparent === 'dl'
      if (tag !== 'template') {
        const pair = tag === 'dt' || tag === 'dd'
        if (pair ? parent !== 'dl' && !grouped : grouped || (parent === 'dl' && tag !== 'div')) {
          invalid.push([file, element.loc.start.line, tag, parent, grandparent])
        }
      }
      for (const child of element.children ?? []) {
        if (child.type !== 1) continue
        if (tag === 'template') visit(child, parent, grandparent)
        else visit(child, tag, parent)
      }
    }
    if (descriptor.template?.ast) visit(descriptor.template.ast)
  }
  assert.deepEqual(invalid, [])
})

test('empty results and inventory grids respect the heading and keyboard navigation of the page', () => {
  const read = path => readFileSync(new URL('../../resources/js/' + path + '.vue', import.meta.url), 'utf8')
  assert.doesNotMatch(read('Components/empty-state'), /<h3/)
  assert.doesNotMatch(read('Components/vap-table/table'), /<h3[^>]*>.*titles.no_records/)
  assert.match(read('Components/charts/inventory-analytics'), /aria-labelledby="analytics-history" tabindex="0"/)
  assert.match(read('Pages/VAPInventory/Reports/StockMovement'), /:tabindex="transactionRows.length \? 0 : undefined"/)
  assert.match(read('Pages/VAPInventory/Reports/Consumption'), /Distribuição dos registos por utilizador/)
})

test('interactive labels and supporting text stay legible against selected rows and previews', () => {
  const read = file => readFileSync(new URL('../../resources/js/' + file + '.vue', import.meta.url), 'utf8')
  assert.doesNotMatch(read('Pages/Exports/Index'), /--ds-text-soft/)
  assert.doesNotMatch(read('Pages/CreditNotes/Create'), /text-gray-400 mr-2">AOA/)
  assert.doesNotMatch(read('Components/report-studio/studio-workbench'), /leading-5 opacity-7[05]/)
  assert.match(appCss, /\.label-preview-empty \{ color: var\(--pl-muted\); background: var\(--pl-bg\)/)
  assert.match(read('Pages/VAPLabels/Index'), /class="label-stage h-44 p-4">\s+<LabelPreview .*:title="label.name"/)
  // A faint count on the selected (accent) segment fell to 1.2:1; the shared state cells ink it with the segment.
  assert.match(read('Pages/VAPLabels/Index'), /<StateCells v-model="filters.type" :items="typeOptions" label="Tipo de etiqueta"/)
  assert.doesNotMatch(read('Pages/VAPLabels/Index'), /class="ml-2 text-\[var\(--pl-faint\)\]"/)
  assert.match(read('Pages/VAPNonConformities/Index'), /:aria-pressed="workspaceView === view.value"/)
})

const appCss = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8')
const appBladeSource = readFileSync(new URL('../../resources/views/app.blade.php', import.meta.url), 'utf8')
const appBootstrapSource = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8')
const publicLandingSource = readFileSync(new URL('../../resources/js/Pages/Public/Landing.vue', import.meta.url), 'utf8')
const publicLandingHero = new URL('../../public/images/lims-laboratory-hero.webp', import.meta.url)
const layoutSource = readFileSync(new URL('../../resources/js/Shared/Layouts/Layout.vue', import.meta.url), 'utf8')
const navigationSource = readFileSync(new URL('../../resources/js/Support/navigationAreas.js', import.meta.url), 'utf8')
test('recovery shares the access layout and links only to permitted replacement screens', () => {
  const error = readFileSync(new URL('../../resources/js/Pages/Error.vue', import.meta.url), 'utf8')
  assert.match(error, /<AuthExperienceShell[\s\S]*copy\.description/)
  assert.match(error, /props\.status === 401.*portal\.login[\s\S]*if \(portal\.value\) return 'portal\.home'/)
  assert.match(error, /view_itransactions[\s\S]*itransactions\.index/)
  assert.match(error, /view_inventory[\s\S]*vap-inventory\.analytics\.index/)
  assert.match(error, /history\.length > 1/)
  assert.doesNotMatch(error, /v-html|props\.message|auth-sheet/)
})
const portalLayoutSource = readFileSync(new URL('../../resources/js/Shared/Layouts/PortalLayout.vue', import.meta.url), 'utf8')
const portalDashboardSource = readFileSync(new URL('../../resources/js/Pages/ClientPortal/Dashboard.vue', import.meta.url), 'utf8')
const portalServicesSource = readFileSync(new URL('../../resources/js/Pages/ClientPortal/Services/Index.vue', import.meta.url), 'utf8')
const portalProfileSource = readFileSync(new URL('../../resources/js/Pages/ClientPortal/Profile.vue', import.meta.url), 'utf8')
const portalDocumentLibrarySource = readFileSync(new URL('../../resources/js/Components/portal/PortalDocumentLibrary.vue', import.meta.url), 'utf8')
const portalInvoicesSource = readFileSync(new URL('../../resources/js/Pages/ClientPortal/Invoices/Index.vue', import.meta.url), 'utf8')
const portalReceiptsSource = readFileSync(new URL('../../resources/js/Pages/ClientPortal/Receipts/Index.vue', import.meta.url), 'utf8')
const portalCreditNotesSource = readFileSync(new URL('../../resources/js/Pages/ClientPortal/CreditNotes/Index.vue', import.meta.url), 'utf8')
const portalQuotesSource = readFileSync(new URL('../../resources/js/Pages/ClientPortal/Quotes/Index.vue', import.meta.url), 'utf8')
const portalContractGuidesSource = readFileSync(new URL('../../resources/js/Pages/ClientPortal/ContractGuides/Index.vue', import.meta.url), 'utf8')
const portalQualityCertificatesSource = readFileSync(new URL('../../resources/js/Pages/ClientPortal/QualityCertificates/Index.vue', import.meta.url), 'utf8')
const portalCollectionsSource = readFileSync(new URL('../../resources/js/Pages/ClientPortal/Collections/Index.vue', import.meta.url), 'utf8')
const portalFaqsSource = readFileSync(new URL('../../resources/js/Pages/ClientPortal/FAQs/Index.vue', import.meta.url), 'utf8')
const portalRequestsSource = readFileSync(new URL('../../resources/js/Pages/ClientPortal/Requests/Index.vue', import.meta.url), 'utf8')
const portalRequestFormSource = readFileSync(new URL('../../resources/js/Components/portal/PortalRequestForm.vue', import.meta.url), 'utf8')
const portalSecuritySource = readFileSync(new URL('../../resources/js/Pages/ClientPortal/Security.vue', import.meta.url), 'utf8')
const passkeyManagementSource = readFileSync(new URL('../../resources/js/Pages/Profile/Partials/passkey-management-form.vue', import.meta.url), 'utf8')
const profileSettingsSource = readFileSync(new URL('../../resources/js/Pages/Profile/Show.vue', import.meta.url), 'utf8')
const userHelpSource = readFileSync(new URL('../../resources/js/Pages/User/Help.vue', import.meta.url), 'utf8')
const settingsSectionSource = readFileSync(new URL('../../resources/js/Components/settings/SettingsSection.vue', import.meta.url), 'utf8')
const profileInformationSource = readFileSync(new URL('../../resources/js/Pages/Profile/Partials/update-profile-information-form.vue', import.meta.url), 'utf8')
const profilePasswordSource = readFileSync(new URL('../../resources/js/Pages/Profile/Partials/update-password-form.vue', import.meta.url), 'utf8')
const profileTwoFactorSource = readFileSync(new URL('../../resources/js/Pages/Profile/Partials/two-factor-authentication-form.vue', import.meta.url), 'utf8')
const profileSessionsSource = readFileSync(new URL('../../resources/js/Pages/Profile/Partials/logout-other-browser-sessions-form.vue', import.meta.url), 'utf8')
const deleteUserSource = readFileSync(new URL('../../resources/js/Shared/delete-user-form.vue', import.meta.url), 'utf8')
const confirmsPasswordSource = readFileSync(new URL('../../resources/js/Components/confirms-password.vue', import.meta.url), 'utf8')
const signaturePadSource = readFileSync(new URL('../../resources/js/Components/signature-pad.vue', import.meta.url), 'utf8')
const authExperienceShellSource = readFileSync(new URL('../../resources/js/Components/auth/AuthExperienceShell.vue', import.meta.url), 'utf8')
const authRegisterSource = readFileSync(new URL('../../resources/js/Pages/Auth/Register.vue', import.meta.url), 'utf8')
const passwordFormSource = readFileSync(new URL('../../resources/js/Components/auth/PasswordForm.vue', import.meta.url), 'utf8')
const verificationFormSource = readFileSync(new URL('../../resources/js/Components/auth/VerificationForm.vue', import.meta.url), 'utf8')
const twoFactorFormSource = readFileSync(new URL('../../resources/js/Components/auth/TwoFactorForm.vue', import.meta.url), 'utf8')
const authForgotPasswordSource = readFileSync(new URL('../../resources/js/Pages/Auth/ForgotPassword.vue', import.meta.url), 'utf8')
const authResetPasswordSource = readFileSync(new URL('../../resources/js/Pages/Auth/ResetPassword.vue', import.meta.url), 'utf8')
const authVerifyEmailSource = readFileSync(new URL('../../resources/js/Pages/Auth/VerifyEmail.vue', import.meta.url), 'utf8')
const authConfirmPasswordSource = readFileSync(new URL('../../resources/js/Pages/Auth/ConfirmPassword.vue', import.meta.url), 'utf8')
const authTwoFactorChallengeSource = readFileSync(new URL('../../resources/js/Pages/Auth/TwoFactorChallenge.vue', import.meta.url), 'utf8')
const inputSource = readFileSync(new URL('../../resources/js/Components/base/BaseInput.vue', import.meta.url), 'utf8')
const dateTimePickerSource = readFileSync(new URL('../../resources/js/Components/base/DateTimePicker.vue', import.meta.url), 'utf8')
const selectSource = readFileSync(new URL('../../resources/js/Components/base/BaseSelect.vue', import.meta.url), 'utf8')
const componentSelectInputSource = readFileSync(new URL('../../resources/js/Components/select-input.vue', import.meta.url), 'utf8')
const textareaSource = readFileSync(new URL('../../resources/js/Components/base/BaseTextarea.vue', import.meta.url), 'utf8')
const moduleHeroSource = readFileSync(new URL('../../resources/js/Components/base/ModuleHero.vue', import.meta.url), 'utf8')
const sideNavSource = readFileSync(new URL('../../resources/js/Shared/Navigation/side-nav.vue', import.meta.url), 'utf8')
const appSidebarSource = readFileSync(new URL('../../resources/js/Shared/Navigation/app-sidebar.vue', import.meta.url), 'utf8')
const areaBarSource = readFileSync(new URL('../../resources/js/Shared/Navigation/area-bar.vue', import.meta.url), 'utf8')
const premiumDocumentStyleSource = readFileSync(new URL('../../resources/views/PDFs/partials/premium-document-style.blade.php', import.meta.url), 'utf8')
const controlledDocumentSource = readFileSync(new URL('../../app/Support/ControlledDocument.php', import.meta.url), 'utf8')
const legacySharedLayoutSource = readFileSync(new URL('../../resources/js/Shared/Layout.vue', import.meta.url), 'utf8')
const navItemSource = readFileSync(new URL('../../resources/js/Shared/Navigation/nav-item.vue', import.meta.url), 'utf8')
const mainMenuSource = readFileSync(new URL('../../resources/js/Shared/Navigation/main-menu.vue', import.meta.url), 'utf8')
const profileDropdownSource = readFileSync(new URL('../../resources/js/Shared/Navigation/profile-dropdown.vue', import.meta.url), 'utf8')
const slideOverMenuSource = readFileSync(new URL('../../resources/js/Shared/Navigation/slide-over-menu.vue', import.meta.url), 'utf8')
const componentMenuItemSource = readFileSync(new URL('../../resources/js/Components/menu-item.vue', import.meta.url), 'utf8')
const quickStatsSource = readFileSync(new URL('../../resources/js/Components/quick-stats.vue', import.meta.url), 'utf8')
const quickMenuSource = readFileSync(new URL('../../resources/js/Components/quick-menu.vue', import.meta.url), 'utf8')
const workbenchSource = readFileSync(new URL('../../resources/js/Pages/LaboratoryWorkbench.vue', import.meta.url), 'utf8')
const metricsIndexSource = readFileSync(new URL('../../resources/js/Pages/Metrics/Index.vue', import.meta.url), 'utf8')
const systemActivitySource = readFileSync(new URL('../../resources/js/Pages/SystemActivity/Index.vue', import.meta.url), 'utf8')
const qmsIndexSource = readFileSync(new URL('../../resources/js/Pages/QMS/Index.vue', import.meta.url), 'utf8')
const [responsibilitiesSource, responsibilityFormSource, uncertaintySource, uncertaintyBudgetSource, uncertaintySourceFormSource, formPanelSource] = [
  'Pages/QMS/Responsibilities.vue', 'Pages/QMS/partials/ResponsibilityForm.vue', 'Pages/QMS/Uncertainty.vue', 'Pages/QMS/UncertaintyBudget.vue', 'Pages/QMS/partials/SourceForm.vue', 'Components/plano/FormPanel.vue',
].map(path => readFileSync(new URL(`../../resources/js/${path}`, import.meta.url), 'utf8'))
const counterAnalysisIndexSource = readFileSync(new URL('../../resources/js/Pages/CounterAnalysis/Index.vue', import.meta.url), 'utf8')
const environmentalConditionsIndexSource = ['Index', 'ReadingForm', 'PlanForm', 'PointTrend', 'DeviationQueue', 'Deviation', 'DeviationForm']
  .map(name => readFileSync(new URL('../../resources/js/Pages/EnvironmentalConditions/' + name + '.vue', import.meta.url), 'utf8')).join('\n')
const inventoryIndexSource = readFileSync(new URL('../../resources/js/Pages/Inventory/Index.vue', import.meta.url), 'utf8')
const inventoryShowSource = readFileSync(new URL('../../resources/js/Pages/Inventory/Show.vue', import.meta.url), 'utf8')
const inventoryTransactionsIndexSource = readFileSync(new URL('../../resources/js/Pages/InventoryTransactions/Index.vue', import.meta.url), 'utf8')
const inventoryTransactionsShowSource = readFileSync(new URL('../../resources/js/Pages/InventoryTransactions/Show.vue', import.meta.url), 'utf8')
const inventoryItemSuppliersIndexSource = readFileSync(new URL('../../resources/js/Pages/InventoryItemSuppliers/Index.vue', import.meta.url), 'utf8')
const inventoryItemLocationsIndexSource = readFileSync(new URL('../../resources/js/Pages/InventoryItemLocations/Index.vue', import.meta.url), 'utf8')
const inventoryItemWarehousesIndexSource = readFileSync(new URL('../../resources/js/Pages/InventoryItemWarehouses/Index.vue', import.meta.url), 'utf8')
const inventoryDeliveriesIndexSource = readFileSync(new URL('../../resources/js/Pages/InventoryDeliveries/Index.vue', import.meta.url), 'utf8')
const inventoryDeliveriesCreateSource = readFileSync(new URL('../../resources/js/Pages/InventoryDeliveries/Create.vue', import.meta.url), 'utf8')
const inventoryDeliveriesEditSource = readFileSync(new URL('../../resources/js/Pages/InventoryDeliveries/Edit.vue', import.meta.url), 'utf8')
const inventoryDeliveryFormSource = readFileSync(new URL('../../resources/js/Pages/InventoryDeliveries/InventoryDeliveryForm.vue', import.meta.url), 'utf8')
const inventoryItemTypesIndexSource = readFileSync(new URL('../../resources/js/Pages/InventoryItemTypes/Index.vue', import.meta.url), 'utf8')
const resultCategoriesIndexSource = readFileSync(new URL('../../resources/js/Pages/ResultCategories/Index.vue', import.meta.url), 'utf8')
const formulasIndexSource = readFileSync(new URL('../../resources/js/Pages/Formulas/Index.vue', import.meta.url), 'utf8')
const formulasCreateSource = readFileSync(new URL('../../resources/js/Pages/Formulas/Create.vue', import.meta.url), 'utf8')
const formulasEditSource = readFileSync(new URL('../../resources/js/Pages/Formulas/Edit.vue', import.meta.url), 'utf8')
const formulaEditorFormSource = readFileSync(new URL('../../resources/js/Components/formulas/FormulaEditorForm.vue', import.meta.url), 'utf8')
const variablesIndexSource = readFileSync(new URL('../../resources/js/Pages/Variables/Index.vue', import.meta.url), 'utf8')
const vehiclesIndexSource = readFileSync(new URL('../../resources/js/Pages/Vehicles/Index.vue', import.meta.url), 'utf8')
const faqsIndexSource = readFileSync(new URL('../../resources/js/Pages/FAQs/Index.vue', import.meta.url), 'utf8')
const faqAnswersIndexSource = readFileSync(new URL('../../resources/js/Pages/FAQAnswers/Index.vue', import.meta.url), 'utf8')
const knowledgeRegistrySource = readFileSync(new URL('../../resources/js/Pages/FAQs/KnowledgeRegistry.vue', import.meta.url), 'utf8')
const productsIndexSource = readFileSync(new URL('../../resources/js/Pages/Products/Index.vue', import.meta.url), 'utf8')
const productsCreateSource = readFileSync(new URL('../../resources/js/Pages/Products/Create.vue', import.meta.url), 'utf8')
const productsEditSource = readFileSync(new URL('../../resources/js/Pages/Products/Edit.vue', import.meta.url), 'utf8')
const productFormSource = readFileSync(new URL('../../resources/js/Pages/Products/ProductForm.vue', import.meta.url), 'utf8')
const phytosanitaryProductsIndexSource = readFileSync(new URL('../../resources/js/Pages/PhytosanitaryProducts/Index.vue', import.meta.url), 'utf8')
const proficiencyTestsIndexSource = readFileSync(new URL('../../resources/js/Pages/ProficiencyTest/Index.vue', import.meta.url), 'utf8')
const proficiencyTestsShowSource = readFileSync(new URL('../../resources/js/Pages/ProficiencyTest/Show.vue', import.meta.url), 'utf8')
const reportStudiosIndexSource = readFileSync(new URL('../../resources/js/Pages/ReportStudios/Index.vue', import.meta.url), 'utf8')
const reportStudioWorkbenchSource = readFileSync(new URL('../../resources/js/Components/report-studio/studio-workbench.vue', import.meta.url), 'utf8')
const fileManagerIndexSource = readFileSync(new URL('../../resources/js/Pages/VAPFileManager/Index.vue', import.meta.url), 'utf8')
const [fileManagerShowSource, fileManagerUploadSource, fileManagerViewerSource] = ['Show', 'partials/UploadPanel', 'partials/RevisionViewer'].map(name => readFileSync(new URL(`../../resources/js/Pages/VAPFileManager/${name}.vue`, import.meta.url), 'utf8'))
const importCertificatesIndexSource = readFileSync(new URL('../../resources/js/Pages/ImportCertificates/Index.vue', import.meta.url), 'utf8')
const exportCertificatesIndexSource = readFileSync(new URL('../../resources/js/Pages/ExportCertificates/Index.vue', import.meta.url), 'utf8')
const tradeCertificateRegisterSource = readFileSync(new URL('../../resources/js/Components/certificates/TradeCertificateRegister.vue', import.meta.url), 'utf8')
const importCertificatesShowSource = readFileSync(new URL('../../resources/js/Pages/ImportCertificates/Show.vue', import.meta.url), 'utf8')
const exportCertificatesShowSource = readFileSync(new URL('../../resources/js/Pages/ExportCertificates/Show.vue', import.meta.url), 'utf8')
const tradeCertificateDetailSource = readFileSync(new URL('../../resources/js/Components/certificates/TradeCertificateDetail.vue', import.meta.url), 'utf8')
const importCertificatesCreateSource = readFileSync(new URL('../../resources/js/Pages/ImportCertificates/Create.vue', import.meta.url), 'utf8')
const importCertificatesEditSource = readFileSync(new URL('../../resources/js/Pages/ImportCertificates/Edit.vue', import.meta.url), 'utf8')
const exportCertificatesCreateSource = readFileSync(new URL('../../resources/js/Pages/ExportCertificates/Create.vue', import.meta.url), 'utf8')
const exportCertificatesEditSource = readFileSync(new URL('../../resources/js/Pages/ExportCertificates/Edit.vue', import.meta.url), 'utf8')
const tradeCertificateFormSource = readFileSync(new URL('../../resources/js/Components/certificates/TradeCertificateForm.vue', import.meta.url), 'utf8')
const vapMaintenanceDashboardSource = readFileSync(new URL('../../resources/js/Pages/VAPMaintenance/Dashboard.vue', import.meta.url), 'utf8')
const vapMaintenanceCategoriesSource = readFileSync(new URL('../../resources/js/Pages/VAPMaintenance/Categories/Index.vue', import.meta.url), 'utf8')
const vapMaintenanceTasksIndexSource = readFileSync(new URL('../../resources/js/Pages/VAPMaintenance/Tasks/Index.vue', import.meta.url), 'utf8')
const vapMaintenanceTasksCreateSource = readFileSync(new URL('../../resources/js/Pages/VAPMaintenance/Tasks/Create.vue', import.meta.url), 'utf8')
const vapMaintenanceTasksShowSource = readFileSync(new URL('../../resources/js/Pages/VAPMaintenance/Tasks/Show.vue', import.meta.url), 'utf8')
const vapSamplesIndexSource = readFileSync(new URL('../../resources/js/Pages/VAPSamples/Index.vue', import.meta.url), 'utf8')
const sampleRegistrySource = readFileSync(new URL('../../resources/js/Pages/Samples/Index.vue', import.meta.url), 'utf8')
const internalQualityReviewSource = readFileSync(new URL('../../resources/js/Components/InternalQualityReview.vue', import.meta.url), 'utf8')
const vapSamplesShowSource = readFileSync(new URL('../../resources/js/Pages/VAPSamples/Show.vue', import.meta.url), 'utf8')
const vapSamplesReportsSource = readFileSync(new URL('../../resources/js/Pages/VAPSamples/Reports.vue', import.meta.url), 'utf8')
const analysisIndexSource = readFileSync(new URL('../../resources/js/Pages/Analysis/Index.vue', import.meta.url), 'utf8')
const analysisResultsWorkflowSource = readFileSync(new URL('../../resources/js/Pages/Analysis/ResultsWorkflow.vue', import.meta.url), 'utf8')
const analysisInsertResultSource = readFileSync(new URL('../../resources/js/Components/results/InsertResultComponent.vue', import.meta.url), 'utf8')
const analysisVerifyResultSource = readFileSync(new URL('../../resources/js/Components/results/VerifyResultComponent.vue', import.meta.url), 'utf8')
const analysisApproveResultSource = readFileSync(new URL('../../resources/js/Components/results/ApproveResultComponent.vue', import.meta.url), 'utf8')
const analysisResultReviewSource = readFileSync(new URL('../../resources/js/Components/results/ResultReviewSurface.vue', import.meta.url), 'utf8')
const analysisResultItemSource = readFileSync(new URL('../../resources/js/Components/results/ResultItem.vue', import.meta.url), 'utf8')
const analysisIndividualResultSource = readFileSync(new URL('../../resources/js/Components/results/IndividualResultEntry.vue', import.meta.url), 'utf8')
const analysisCalculationEntrySource = readFileSync(new URL('../../resources/js/Components/results/CalculationResultEntry.vue', import.meta.url), 'utf8')
const calculationModalSource = readFileSync(new URL('../../resources/js/Components/results/CalculationModal.vue', import.meta.url), 'utf8')
const worksheetsIndexSource = readFileSync(new URL('../../resources/js/Pages/Worksheets/Index.vue', import.meta.url), 'utf8')
const worksheetsEditSource = readFileSync(new URL('../../resources/js/Pages/Worksheets/Edit.vue', import.meta.url), 'utf8')
const customerRequestsIndexSource = readFileSync(new URL('../../resources/js/Pages/CustomerRequests/Index.vue', import.meta.url), 'utf8')
const customerRequestsCreateSource = readFileSync(new URL('../../resources/js/Pages/CustomerRequests/Create.vue', import.meta.url), 'utf8')
const customerRequestsEditSource = readFileSync(new URL('../../resources/js/Pages/CustomerRequests/Edit.vue', import.meta.url), 'utf8')
const customerRequestFormSource = readFileSync(new URL('../../resources/js/Components/customer-requests/CustomerRequestForm.vue', import.meta.url), 'utf8')
const customersIndexSource = readFileSync(new URL('../../resources/js/Pages/Customers/Index.vue', import.meta.url), 'utf8')
const customersCreateSource = readFileSync(new URL('../../resources/js/Pages/Customers/Create.vue', import.meta.url), 'utf8')
const customersEditSource = readFileSync(new URL('../../resources/js/Pages/Customers/Edit.vue', import.meta.url), 'utf8')
const customersShowSource = readFileSync(new URL('../../resources/js/Pages/Customers/Show.vue', import.meta.url), 'utf8')
const customerTaxIdentificationSource = readFileSync(new URL('../../resources/js/Pages/Customers/TaxIdentification.vue', import.meta.url), 'utf8')
const customerFormSource = readFileSync(new URL('../../resources/js/Components/customers/CustomerForm.vue', import.meta.url), 'utf8')
const customerSiteEditorSource = readFileSync(new URL('../../resources/js/Pages/Warehouses/warehouse-component.vue', import.meta.url), 'utf8')
const warehousesIndexSource = readFileSync(new URL('../../resources/js/Pages/Warehouses/Index.vue', import.meta.url), 'utf8')
const warehousesShowSource = readFileSync(new URL('../../resources/js/Pages/Warehouses/Show.vue', import.meta.url), 'utf8')
const notificationAdminHeaderSource = readFileSync(new URL('../../resources/js/Components/notifications/NotificationAdminHeader.vue', import.meta.url), 'utf8')
const notificationPresentationSource = readFileSync(new URL('../../resources/js/Composables/useNotificationPresentation.js', import.meta.url), 'utf8')
const notificationDashboardSource = readFileSync(new URL('../../resources/js/Pages/Admin/Notifications/Dashboard.vue', import.meta.url), 'utf8')
const notificationIndexSource = readFileSync(new URL('../../resources/js/Pages/Admin/Notifications/Index.vue', import.meta.url), 'utf8')
const notificationCreateSource = readFileSync(new URL('../../resources/js/Pages/Admin/Notifications/Create.vue', import.meta.url), 'utf8')
const notificationShowSource = readFileSync(new URL('../../resources/js/Pages/Admin/Notifications/Show.vue', import.meta.url), 'utf8')
const notificationAnalyticsSource = readFileSync(new URL('../../resources/js/Pages/Admin/Notifications/Analytics.vue', import.meta.url), 'utf8')
const personalNotificationInboxSource = readFileSync(new URL('../../resources/js/Pages/Notifications/Index.vue', import.meta.url), 'utf8')
const messagesIndexSource = readFileSync(new URL('../../resources/js/Pages/Messages/Index.vue', import.meta.url), 'utf8')
const messagesCreateSource = readFileSync(new URL('../../resources/js/Pages/Messages/Create.vue', import.meta.url), 'utf8')
const messagesEditSource = readFileSync(new URL('../../resources/js/Pages/Messages/Edit.vue', import.meta.url), 'utf8')
const paidServicesIndexSource = readFileSync(new URL('../../resources/js/Pages/PaidServices/Index.vue', import.meta.url), 'utf8')
const paidServicesCreateSource = readFileSync(new URL('../../resources/js/Pages/PaidServices/Create.vue', import.meta.url), 'utf8')
const paidServicesEditSource = readFileSync(new URL('../../resources/js/Pages/PaidServices/Edit.vue', import.meta.url), 'utf8')
const paidServiceFormSource = readFileSync(new URL('../../resources/js/Components/paid-services/PaidServiceForm.vue', import.meta.url), 'utf8')
const customerCategoriesIndexSource = readFileSync(new URL('../../resources/js/Pages/CustomerCategories/Index.vue', import.meta.url), 'utf8')
const contactCategoriesIndexSource = readFileSync(new URL('../../resources/js/Pages/ContactCategories/Index.vue', import.meta.url), 'utf8')
const customerRequestCategoriesIndexSource = readFileSync(new URL('../../resources/js/Pages/CustomerRequestCategories/Index.vue', import.meta.url), 'utf8')
const standardsIndexSource = readFileSync(new URL('../../resources/js/Pages/Standards/Index.vue', import.meta.url), 'utf8')
const standardsCreateSource = readFileSync(new URL('../../resources/js/Pages/Standards/Create.vue', import.meta.url), 'utf8')
const standardsEditSource = readFileSync(new URL('../../resources/js/Pages/Standards/Edit.vue', import.meta.url), 'utf8')
const standardFormSource = readFileSync(new URL('../../resources/js/Components/standards/StandardForm.vue', import.meta.url), 'utf8')
const referenceCatalogManagerSource = readFileSync(new URL('../../resources/js/Components/catalogs/ReferenceCatalogManager.vue', import.meta.url), 'utf8')
const analysisCategoriesIndexSource = readFileSync(new URL('../../resources/js/Pages/AnalysisCategories/Index.vue', import.meta.url), 'utf8')
const protocolsIndexSource = readFileSync(new URL('../../resources/js/Pages/Protocols/Index.vue', import.meta.url), 'utf8')
const nwpsIndexSource = readFileSync(new URL('../../resources/js/Pages/NormativeWorkProcedures/Index.vue', import.meta.url), 'utf8')
const unitsIndexSource = readFileSync(new URL('../../resources/js/Pages/Units/Index.vue', import.meta.url), 'utf8')
const occurrenceStatusesIndexSource = readFileSync(new URL('../../resources/js/Pages/OccurrenceStatuses/Index.vue', import.meta.url), 'utf8')
const temperaturesIndexSource = readFileSync(new URL('../../resources/js/Pages/Temperatures/Index.vue', import.meta.url), 'utf8')
const equipmentCategoriesIndexSource = readFileSync(new URL('../../resources/js/Pages/EquipmentCategories/Index.vue', import.meta.url), 'utf8')
const inventoryTransactionTypesIndexSource = readFileSync(new URL('../../resources/js/Pages/InventoryTransactionTypes/Index.vue', import.meta.url), 'utf8')
const faqCategoriesIndexSource = readFileSync(new URL('../../resources/js/Pages/FAQCategories/Index.vue', import.meta.url), 'utf8')
const discountCategoriesIndexSource = readFileSync(new URL('../../resources/js/Pages/DiscountCategories/Index.vue', import.meta.url), 'utf8')
const taxExemptionsIndexSource = readFileSync(new URL('../../resources/js/Pages/TaxExemptions/Index.vue', import.meta.url), 'utf8')
const operationalReferenceCatalogSources = [
  'InvoiceCategories',
  'ItemCategories',
  'CollectionReasons',
  'ItemStatuses',
  'TransportCategories',
  'CollectionEndResults',
  'InventoryUnits',
  'OccurrenceCategories',
  'PaymentCategories',
  'OccurrenceOrigins',
  'Countries',
  'PackagingCategories',
  'CollectionCollaborations',
  'TaxTypes',
  'Currencies',
].map((page) => readFileSync(new URL(`../../resources/js/Pages/${page}/Index.vue`, import.meta.url), 'utf8'))
const vapLabSources = ['Index', 'Create', 'Edit', 'Show', 'LabForm']
  .map((page) => readFileSync(new URL(`../../resources/js/Pages/VAPLabs/${page}.vue`, import.meta.url), 'utf8'))
const parametersIndexSource = readFileSync(new URL('../../resources/js/Pages/Parameters/Index.vue', import.meta.url), 'utf8')
const parametersCreateSource = readFileSync(new URL('../../resources/js/Pages/Parameters/Create.vue', import.meta.url), 'utf8')
const parametersEditSource = readFileSync(new URL('../../resources/js/Pages/Parameters/Edit.vue', import.meta.url), 'utf8')
const parameterFormSource = readFileSync(new URL('../../resources/js/Components/parameters/ParameterForm.vue', import.meta.url), 'utf8')
const parameterFormDataSource = readFileSync(new URL('../../resources/js/Components/parameters/parameterFormData.js', import.meta.url), 'utf8')
const profilesIndexSource = readFileSync(new URL('../../resources/js/Pages/Profiles/Index.vue', import.meta.url), 'utf8')
const usersIndexSource = readFileSync(new URL('../../resources/js/Pages/Users/Index.vue', import.meta.url), 'utf8')
const usersEditSource = readFileSync(new URL('../../resources/js/Pages/Users/Edit.vue', import.meta.url), 'utf8')
const departmentsIndexSource = readFileSync(new URL('../../resources/js/Pages/Departments/Index.vue', import.meta.url), 'utf8')
const permissionsIndexSource = readFileSync(new URL('../../resources/js/Pages/Permissions/Index.vue', import.meta.url), 'utf8')
const rolesIndexSource = readFileSync(new URL('../../resources/js/Pages/Roles/Index.vue', import.meta.url), 'utf8')
const rolesEditSource = readFileSync(new URL('../../resources/js/Pages/Roles/Edit.vue', import.meta.url), 'utf8')
const occurrencesIndexSource = readFileSync(new URL('../../resources/js/Pages/Occurrences/Index.vue', import.meta.url), 'utf8')
const occurrenceImportFormSource = readFileSync(new URL('../../resources/js/Pages/Occurrences/occurrences-import-form.vue', import.meta.url), 'utf8')
const occurrenceCreateSource = readFileSync(new URL('../../resources/js/Pages/Occurrences/Create.vue', import.meta.url), 'utf8')
const occurrenceEditSource = readFileSync(new URL('../../resources/js/Pages/Occurrences/Edit.vue', import.meta.url), 'utf8')
const occurrenceFormSource = readFileSync(new URL('../../resources/js/Pages/Occurrences/OccurrenceForm.vue', import.meta.url), 'utf8')
const occurrenceShowSource = readFileSync(new URL('../../resources/js/Pages/Occurrences/Show.vue', import.meta.url), 'utf8')
const complaintsIndexSource = readFileSync(new URL('../../resources/js/Pages/Complaints/Index.vue', import.meta.url), 'utf8')
const managementReviewsIndexSource = readFileSync(new URL('../../resources/js/Pages/ManagementReviews/Index.vue', import.meta.url), 'utf8')
const applicationEventsIndexSource = readFileSync(new URL('../../resources/js/Pages/Admin/Notifications/Templates.vue', import.meta.url), 'utf8')
const archivedDocumentsIndexSource = readFileSync(new URL('../../resources/js/Pages/ArchivedDocument/Index.vue', import.meta.url), 'utf8')
const archivedDocumentsCreateSource = readFileSync(new URL('../../resources/js/Pages/ArchivedDocument/Create.vue', import.meta.url), 'utf8')
const archivedDocumentsEditSource = readFileSync(new URL('../../resources/js/Pages/ArchivedDocument/Edit.vue', import.meta.url), 'utf8')
const archivedDocumentFormSource = readFileSync(new URL('../../resources/js/Pages/ArchivedDocument/ArchivedDocumentForm.vue', import.meta.url), 'utf8')
const contractGuidesIndexSource = readFileSync(new URL('../../resources/js/Pages/ContractGuides/Index.vue', import.meta.url), 'utf8')
const contractGuidesCreateSource = readFileSync(new URL('../../resources/js/Pages/ContractGuides/Create.vue', import.meta.url), 'utf8')
const contractGuidesEditSource = readFileSync(new URL('../../resources/js/Pages/ContractGuides/Edit.vue', import.meta.url), 'utf8')
const contractGuideFormSource = readFileSync(new URL('../../resources/js/Pages/ContractGuides/ContractGuideForm.vue', import.meta.url), 'utf8')
const profilesCreateSource = readFileSync(new URL('../../resources/js/Pages/Profiles/Create.vue', import.meta.url), 'utf8')
const profilesEditSource = readFileSync(new URL('../../resources/js/Pages/Profiles/Edit.vue', import.meta.url), 'utf8')
const profilesShowSource = readFileSync(new URL('../../resources/js/Pages/Profiles/Show.vue', import.meta.url), 'utf8')
const profileFormSource = readFileSync(new URL('../../resources/js/Components/profiles/ProfileForm.vue', import.meta.url), 'utf8')
const profileFormDataSource = readFileSync(new URL('../../resources/js/Components/profiles/profileFormData.js', import.meta.url), 'utf8')
const matrixesIndexSource = readFileSync(new URL('../../resources/js/Pages/Matrixes/Index.vue', import.meta.url), 'utf8')
const matrixesCreateSource = readFileSync(new URL('../../resources/js/Pages/Matrixes/Create.vue', import.meta.url), 'utf8')
const matrixesEditSource = readFileSync(new URL('../../resources/js/Pages/Matrixes/Edit.vue', import.meta.url), 'utf8')
const matrixesShowSource = readFileSync(new URL('../../resources/js/Pages/Matrixes/Show.vue', import.meta.url), 'utf8')
const matrixFormSource = readFileSync(new URL('../../resources/js/Components/matrixes/MatrixForm.vue', import.meta.url), 'utf8')
const matrixFormDataSource = readFileSync(new URL('../../resources/js/Components/matrixes/matrixFormData.js', import.meta.url), 'utf8')
const toggleFieldSource = readFileSync(new URL('../../resources/js/Components/base/ToggleField.vue', import.meta.url), 'utf8')
const recordsTableSource = readFileSync(new URL('../../resources/js/Components/records-table.vue', import.meta.url), 'utf8')
const vapTableSource = readFileSync(new URL('../../resources/js/Components/vap-table/table.vue', import.meta.url), 'utf8')
const vapTableHeaderSource = readFileSync(new URL('../../resources/js/Components/vap-table/table-header.vue', import.meta.url), 'utf8')
const vapTableBodySource = readFileSync(new URL('../../resources/js/Components/vap-table/table-body.vue', import.meta.url), 'utf8')
const dataTableShellSource = readFileSync(new URL('../../resources/js/Components/tables/DataTableShell.vue', import.meta.url), 'utf8')
const dataTableSource = readFileSync(new URL('../../resources/js/Components/tables/DataTable.vue', import.meta.url), 'utf8')
const comboboxSource = readFileSync(new URL('../../resources/js/Components/combobox.vue', import.meta.url), 'utf8')
const breadcrumbsSource = readFileSync(new URL('../../resources/js/Components/breadcrumbs.vue', import.meta.url), 'utf8')
const inventoryAnalyticsSource = readFileSync(new URL('../../resources/js/Components/charts/inventory-analytics.vue', import.meta.url), 'utf8')
const vapInventoryAnalyticsIndexSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Analytics/Index.vue', import.meta.url), 'utf8')
const vapInventoryItemsIndexSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Items/Index.vue', import.meta.url), 'utf8')
const vapInventoryItemsShowSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Items/Show.vue', import.meta.url), 'utf8')
const inventoryItemFormSurfaceSource = readFileSync(new URL('../../resources/js/Components/vap-inventory/InventoryItemFormSurface.vue', import.meta.url), 'utf8')
const inventoryOrderFormSurfaceSource = readFileSync(new URL('../../resources/js/Components/vap-inventory/InventoryOrderFormSurface.vue', import.meta.url), 'utf8')
const adjustStockModalSource = readFileSync(new URL('../../resources/js/Components/vap-inventory/AdjustStockModal.vue', import.meta.url), 'utf8')
const transferStockModalSource = readFileSync(new URL('../../resources/js/Components/vap-inventory/TransferStockModal.vue', import.meta.url), 'utf8')
const consumeReagentModalSource = readFileSync(new URL('../../resources/js/Components/vap-inventory/ConsumeReagentModal.vue', import.meta.url), 'utf8')
const recordCalibrationModalSource = readFileSync(new URL('../../resources/js/Components/vap-inventory/RecordCalibrationModal.vue', import.meta.url), 'utf8')
const mobileScannerSource = readFileSync(new URL('../../resources/js/Components/vap-inventory/mobile-scanner.vue', import.meta.url), 'utf8')
const dashSummarySource = readFileSync(new URL('../../resources/js/Components/vap-inventory/dash-summary.vue', import.meta.url), 'utf8')
const batchLabelGeneratorSource = readFileSync(new URL('../../resources/js/Components/vap-inventory/batch-label-generator.vue', import.meta.url), 'utf8')
const batchSelectionSource = readFileSync(new URL('../../resources/js/Components/vap-inventory/batch-selection.vue', import.meta.url), 'utf8')
const vapInventoryItemsCreateSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Items/Create.vue', import.meta.url), 'utf8')
const vapInventoryItemsEditSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Items/Edit.vue', import.meta.url), 'utf8')
const vapInventoryNeedsIndexSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Needs/Index.vue', import.meta.url), 'utf8')
const vapInventoryNeedsCreateSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Needs/Create.vue', import.meta.url), 'utf8')
const vapInventoryNeedsShowSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Needs/Show.vue', import.meta.url), 'utf8')
const vapInventoryOrdersIndexSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Orders/Index.vue', import.meta.url), 'utf8')
const vapInventoryOrdersShowSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Orders/Show.vue', import.meta.url), 'utf8')
const vapInventoryOrdersCreateSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Orders/Create.vue', import.meta.url), 'utf8')
const vapInventoryOrdersEditSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Orders/Edit.vue', import.meta.url), 'utf8')
const vapInventoryTransfersIndexSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Transfers/Index.vue', import.meta.url), 'utf8')
const vapInventoryTransfersCreateSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Transfers/Create.vue', import.meta.url), 'utf8')
const vapInventoryTransfersShowSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Transfers/Show.vue', import.meta.url), 'utf8')
const vapInventoryLowStockReportSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Reports/LowStock.vue', import.meta.url), 'utf8')
const vapInventoryValueReportSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Reports/InventoryValue.vue', import.meta.url), 'utf8')
const vapInventoryConsumptionReportSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Reports/Consumption.vue', import.meta.url), 'utf8')
const vapInventoryStockMovementReportSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Reports/StockMovement.vue', import.meta.url), 'utf8')
const vapInventoryExpiryReportSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Reagents/ExpiryReport.vue', import.meta.url), 'utf8')
const vapInventoryCalibrationScheduleSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Calibration/Schedule.vue', import.meta.url), 'utf8')
const vapInventoryReagentConsumptionSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Reagents/Consumption.vue', import.meta.url), 'utf8')
const vapInventoryReagentConsumptionCreateSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Reagents/CreateConsumption.vue', import.meta.url), 'utf8')
const vapInventoryReagentConsumptionShowSource = readFileSync(new URL('../../resources/js/Pages/VAPInventory/Reagents/ShowConsumption.vue', import.meta.url), 'utf8')
const vapNonConformitiesIndexSource = readFileSync(new URL('../../resources/js/Pages/VAPNonConformities/Index.vue', import.meta.url), 'utf8')
const vapNonConformitiesCreateSource = readFileSync(new URL('../../resources/js/Pages/VAPNonConformities/Create.vue', import.meta.url), 'utf8')
const vapNonConformitiesEditSource = readFileSync(new URL('../../resources/js/Pages/VAPNonConformities/Edit.vue', import.meta.url), 'utf8')
const vapNonConformitiesShowSource = readFileSync(new URL('../../resources/js/Pages/VAPNonConformities/Show.vue', import.meta.url), 'utf8')
const vapNonConformityFormSource = readFileSync(new URL('../../resources/js/Pages/VAPNonConformities/NonConformityForm.vue', import.meta.url), 'utf8')
const systemSettingsSource = readFileSync(new URL('../../resources/js/Pages/SystemSettings/Index.vue', import.meta.url), 'utf8')
const settingsFieldSource = readFileSync(new URL('../../resources/js/Components/settings/SettingsField.vue', import.meta.url), 'utf8')
const directCollectionsIndexSource = readFileSync(new URL('../../resources/js/Pages/DirectCollections/Index.vue', import.meta.url), 'utf8')
const directCollectionsShowSource = readFileSync(new URL('../../resources/js/Pages/DirectCollections/Show.vue', import.meta.url), 'utf8')
const programmedCollectionsIndexSource = readFileSync(new URL('../../resources/js/Pages/ProgrammedCollections/Index.vue', import.meta.url), 'utf8')
const directCollectionsEditSource = readFileSync(new URL('../../resources/js/Pages/DirectCollections/Edit.vue', import.meta.url), 'utf8')
const programmedCollectionsEditSource = readFileSync(new URL('../../resources/js/Pages/ProgrammedCollections/Edit.vue', import.meta.url), 'utf8')
const collectionAccessionFormSource = readFileSync(new URL('../../resources/js/Components/collections/CollectionAccessionForm.vue', import.meta.url), 'utf8')
const supplierAssessmentsIndexSource = readFileSync(new URL('../../resources/js/Pages/SupplierAssessments/Index.vue', import.meta.url), 'utf8')
const supplierAssessmentFormSource = readFileSync(new URL('../../resources/js/Pages/SupplierAssessments/SupplierAssessmentForm.vue', import.meta.url), 'utf8')
const labelPrintSettingsSource = readFileSync(new URL('../../resources/js/Components/LabelPrintSettings.vue', import.meta.url), 'utf8')
const backupsPageSource = readFileSync(new URL('../../resources/js/Pages/Backups/Index.vue', import.meta.url), 'utf8')
const vapLabelsIndexSource = readFileSync(new URL('../../resources/js/Pages/VAPLabels/Index.vue', import.meta.url), 'utf8')
const vapLabelsCreateSource = readFileSync(new URL('../../resources/js/Pages/VAPLabels/Create.vue', import.meta.url), 'utf8')
const vapLabelsShowSource = readFileSync(new URL('../../resources/js/Pages/VAPLabels/Show.vue', import.meta.url), 'utf8')
const vapLabelTemplatesIndexSource = readFileSync(new URL('../../resources/js/Pages/VAPLabelTemplates/Index.vue', import.meta.url), 'utf8')
const vapLabelTemplateFormSource = readFileSync(new URL('../../resources/js/Pages/VAPLabelTemplates/LabelTemplateForm.vue', import.meta.url), 'utf8')
const vapProposalsIndexSource = readFileSync(new URL('../../resources/js/Pages/VAPProposals/Index.vue', import.meta.url), 'utf8')
const vapProposalsCreateSource = readFileSync(new URL('../../resources/js/Pages/VAPProposals/Create.vue', import.meta.url), 'utf8')
const proposalEditorSource = readFileSync(new URL('../../resources/js/Components/documents/ProposalEditor.vue', import.meta.url), 'utf8')
const vapProposalsEditSource = readFileSync(new URL('../../resources/js/Pages/VAPProposals/Edit.vue', import.meta.url), 'utf8')
const vapProposalsShowSource = readFileSync(new URL('../../resources/js/Pages/VAPProposals/Show.vue', import.meta.url), 'utf8')
const vapProposalTemplatesIndexSource = readFileSync(new URL('../../resources/js/Pages/VAPProposalTemplates/Index.vue', import.meta.url), 'utf8')
const vapProposalTemplatesCreateSource = readFileSync(new URL('../../resources/js/Pages/VAPProposalTemplates/Create.vue', import.meta.url), 'utf8')
const vapProposalTemplatesEditSource = readFileSync(new URL('../../resources/js/Pages/VAPProposalTemplates/Edit.vue', import.meta.url), 'utf8')
const vapProposalTemplatesShowSource = readFileSync(new URL('../../resources/js/Pages/VAPProposalTemplates/Show.vue', import.meta.url), 'utf8')
const proposalTemplateStudioSource = readFileSync(new URL('../../resources/js/Components/proposal-template/studio-workbench.vue', import.meta.url), 'utf8')
const invoicesIndexSource = readFileSync(new URL('../../resources/js/Pages/Invoices/Index.vue', import.meta.url), 'utf8')
const quotesIndexSource = readFileSync(new URL('../../resources/js/Pages/Quotes/Index.vue', import.meta.url), 'utf8')
const creditNotesIndexSource = readFileSync(new URL('../../resources/js/Pages/CreditNotes/Index.vue', import.meta.url), 'utf8')
const receiptsIndexSource = readFileSync(new URL('../../resources/js/Pages/Receipts/Index.vue', import.meta.url), 'utf8')
const invoicesCreateSource = readFileSync(new URL('../../resources/js/Pages/Invoices/Create.vue', import.meta.url), 'utf8')
const quotesCreateSource = readFileSync(new URL('../../resources/js/Pages/Quotes/Create.vue', import.meta.url), 'utf8')
const creditNotesCreateSource = readFileSync(new URL('../../resources/js/Pages/CreditNotes/Create.vue', import.meta.url), 'utf8')
const receiptsCreateSource = readFileSync(new URL('../../resources/js/Pages/Receipts/Create.vue', import.meta.url), 'utf8')
const commercialDocumentSurfaceSource = readFileSync(new URL('../../resources/js/Pages/CommercialDocumentSurface.css', import.meta.url), 'utf8')
const commercialDocumentOptionsSource = readFileSync(new URL('../../resources/js/Composables/useCommercialDocumentOptions.js', import.meta.url), 'utf8')
const invoicesEditSource = readFileSync(new URL('../../resources/js/Pages/Invoices/Edit.vue', import.meta.url), 'utf8')
const quotesEditSource = readFileSync(new URL('../../resources/js/Pages/Quotes/Edit.vue', import.meta.url), 'utf8')
const creditNotesEditSource = readFileSync(new URL('../../resources/js/Pages/CreditNotes/Edit.vue', import.meta.url), 'utf8')
const receiptsEditSource = readFileSync(new URL('../../resources/js/Pages/Receipts/Edit.vue', import.meta.url), 'utf8')
const validationSignatureSource = readFileSync(new URL('../../resources/js/Components/document-validation-signature.vue', import.meta.url), 'utf8')
const qualityCertificatesIndexSource = readFileSync(new URL('../../resources/js/Pages/QualityCertificates/Index.vue', import.meta.url), 'utf8')
const qualityCertificatesShowSource = readFileSync(new URL('../../resources/js/Pages/QualityCertificates/Show.vue', import.meta.url), 'utf8')
const qualityCertificatesEditSource = readFileSync(new URL('../../resources/js/Pages/QualityCertificates/Edit.vue', import.meta.url), 'utf8')
const validationModalSource = readFileSync(new URL('../../resources/js/Pages/QualityCertificates/validation-modal.vue', import.meta.url), 'utf8')
const isoRevisionIndexSource = readFileSync(new URL('../../resources/js/Pages/QualityCertificates/ISORevisions/Index.vue', import.meta.url), 'utf8')
const isoRevisionCreateSource = readFileSync(new URL('../../resources/js/Pages/QualityCertificates/ISORevisions/Create.vue', import.meta.url), 'utf8')
const isoRevisionShowSource = readFileSync(new URL('../../resources/js/Pages/QualityCertificates/ISORevisions/Show.vue', import.meta.url), 'utf8')
const isoRevisionCompareSource = readFileSync(new URL('../../resources/js/Pages/QualityCertificates/ISORevisions/Compare.vue', import.meta.url), 'utf8')
const isoRevisionAuditTrailSource = readFileSync(new URL('../../resources/js/Pages/QualityCertificates/ISORevisions/AuditTrail.vue', import.meta.url), 'utf8')
const isoRevisionRestoreModalSource = readFileSync(new URL('../../resources/js/Pages/QualityCertificates/ISORevisions/Partials/RestoreRevisionModal.vue', import.meta.url), 'utf8')
const progressTrackerSource = readFileSync(new URL('../../resources/js/Components/progress-tracker.vue', import.meta.url), 'utf8')
const loginFormSource = readFileSync(new URL('../../resources/js/Components/auth/LoginForm.vue', import.meta.url), 'utf8')
const staffLoginSource = readFileSync(new URL('../../resources/js/Pages/Auth/Login.vue', import.meta.url), 'utf8')
const portalLoginSource = readFileSync(new URL('../../resources/js/Pages/PortalAuth/Login.vue', import.meta.url), 'utf8')
const portalForgotPasswordSource = readFileSync(new URL('../../resources/js/Pages/PortalAuth/ForgotPassword.vue', import.meta.url), 'utf8')
const portalResetPasswordSource = readFileSync(new URL('../../resources/js/Pages/PortalAuth/ResetPassword.vue', import.meta.url), 'utf8')
const portalVerifyEmailSource = readFileSync(new URL('../../resources/js/Pages/PortalAuth/VerifyEmail.vue', import.meta.url), 'utf8')
const portalConfirmPasswordSource = readFileSync(new URL('../../resources/js/Pages/PortalAuth/ConfirmPassword.vue', import.meta.url), 'utf8')
const portalTwoFactorChallengeSource = readFileSync(new URL('../../resources/js/Pages/PortalAuth/TwoFactorChallenge.vue', import.meta.url), 'utf8')
const boardsIndexSource = readFileSync(new URL('../../resources/js/Pages/Boards/Index.vue', import.meta.url), 'utf8')
const iconPickerSource = readFileSync(new URL('../../resources/js/Components/icon-picker.vue', import.meta.url), 'utf8')
const boardsShowSource = readFileSync(new URL('../../resources/js/Pages/Boards/Show.vue', import.meta.url), 'utf8')
const boardNameFormSource = readFileSync(new URL('../../resources/js/Pages/Boards/BoardNameForm.vue', import.meta.url), 'utf8')
const cardListSource = readFileSync(new URL('../../resources/js/Pages/Boards/CardList.vue', import.meta.url), 'utf8')
const cardListCreateFormSource = readFileSync(new URL('../../resources/js/Pages/Boards/CardListCreateForm.vue', import.meta.url), 'utf8')
const cardListItemSource = readFileSync(new URL('../../resources/js/Pages/Boards/CardListItem.vue', import.meta.url), 'utf8')
const cardListItemCreateFormSource = readFileSync(new URL('../../resources/js/Pages/Boards/CardListItemCreateForm.vue', import.meta.url), 'utf8')
const cardListItemModalSource = readFileSync(new URL('../../resources/js/Pages/Boards/CardListItemModal.vue', import.meta.url), 'utf8')

const legacyWarmPalettePattern = /#143d37|#d9b05f|#fffaf0|#ded3bf|#1f7a68|#07110f|#25443c|#15231f|#f7f1e7|bg-gradient-to-r/
const legacyExpressiveSurfacePattern = /#143d37|#d9b05f|#fffaf0|#ded3bf|#1f7a68|#07110f|#25443c|#15231f|#f7f1e7|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[/

function collectFiles(directoryUrl) {
  return readdirSync(directoryUrl, { withFileTypes: true }).flatMap((entry) => {
    const entryUrl = new URL(entry.name + (entry.isDirectory() ? '/' : ''), directoryUrl)

    return entry.isDirectory() ? collectFiles(entryUrl) : [entryUrl]
  })
}

const vueFiles = collectFiles(new URL('../../resources/js/', import.meta.url)).filter((file) => file.pathname.endsWith('.vue'))

test('defines a semantic product design contract for shared application surfaces', () => {
  for (const token of [
    '--ds-canvas',
    '--ds-panel',
    '--ds-panel-raised',
    '--ds-border',
    '--ds-text',
    '--ds-focus',
    '--lims-critical',
    '--lims-hold',
    '--lims-release',
    '--lims-instrument',
  ]) {
    assert.match(appCss, new RegExp(token))
  }

  for (const className of [
    '.ds-app-canvas',
    '.ds-panel',
    '.ds-card',
    '.ds-field',
    '.ds-badge',
    '.ds-button-primary',
    '.ds-modal-panel',
    '.ds-sidebar-panel',
    '.ds-nav-item',
    '.ds-settings-tab',
    '.ds-command-palette',
    '.ds-command-palette-item',
    '.ds-combobox-control',
    '.ds-floating-panel',
    '.ds-table-shell',
    '.ds-pagination',
    '.lims-status-strip',
    '.lims-dashboard-hero',
    '.lims-brand-mark',
  ]) {
    assert.match(appCss, new RegExp(className.replace('.', '\\.')))
  }

  for (const token of ['--vap-navy: var\\(--ink\\)', '--vap-blue: var\\(--action\\)', '--vap-action: var\\(--action\\)', '--ds-stage', '--ds-nav-active']) {
    assert.match(appCss, new RegExp(token))
  }

  // Plano: area bar, area column, page header, state cells, pager and the next-step bar.
  for (const className of ['.pl-top', '.pl-area', '.pl-side', '.pl-side-link', '.pl-page-head', '.pl-cells', '.pl-pager', '.pl-nextbar', '.pl-bench-title', '.pl-today-head', '.ds-button-ghost']) {
    assert.match(appCss, new RegExp(className.replace('.', '\\.')))
  }

  for (const retired of ['.app-sheet', '.app-rail', '.app-column', '.app-work', '.app-rail-pill']) {
    assert.doesNotMatch(appCss, new RegExp(`\\${retired}\\b`))
  }

  assert.match(appCss, /font-family: "TASA Orbiter"/)
  assert.match(appCss, /font-family: "Geist Mono"/)
  assert.match(appCss, /--pl-sans: 'TASA Orbiter'/)
  assert.match(appCss, /--paper: #ffffff;[\s\S]*--ink: #061f46;[\s\S]*--action: #0757b5;/)
  assert.match(appCss, /:root\[data-theme='dark'\],\n\.dark \{\n  --pl-bg: var\(--ink\);/)
  assert.match(appCss, /--ds-radius-card: 0;/)
  assert.match(appCss, /--shadow-md: none;/)
  assert.match(appCss, /\*,\n  \*::before,\n  \*::after \{\n    border-radius: 0 !important;/)
  assert.doesNotMatch(appCss, /fonts\.bunny\.net|fonts\.googleapis\.com|DM Sans|Manrope|IBM Plex|font-family: "Inter"|JetBrains Mono/)
  assert.match(appCss, /\.ds-button:active:not\(:disabled\) \{\s*scale: 0\.97;/)
  assert.doesNotMatch(appCss, /transition: all/)
  const buttonStyle = appCss.split('\n.ds-button {')[1].split('}')[0]
  assert.doesNotMatch(buttonStyle, /transition:[^;]*(?:background-color|(?:,|\s)color\s)/)
  assert.doesNotMatch(appCss, /#143d37|#d9b05f|#fffaf0|#ded3bf|#1f7a68/)
  assert.doesNotMatch(appCss, /radial-gradient\(circle/)
})

test('semantic badges expose consistent operational states', () => {
  for (const className of [
    '.ds-badge-neutral',
    '.ds-badge-info',
    '.ds-badge-success',
    '.ds-badge-warning',
    '.ds-badge-danger',
  ]) {
    assert.match(appCss, new RegExp(className.replace('.', '\\.')))
  }
})

test('shared form controls expose explicit selection and picker states', () => {
  assert.match(appCss, /\.ds-checkbox:checked/)
  assert.match(appCss, /\.ds-checkbox:indeterminate/)
  assert.match(appCss, /background-image: url\("data:image\/svg\+xml/)
  assert.match(appCss, /input\[type="checkbox"\]:not\(\.peer\):not\(\.sr-only\):checked/)

  assert.match(dateTimePickerSource, /dialog\.value\.showModal\(\)/)
  assert.match(dateTimePickerSource, /role="grid"[\s\S]*@keydown="navigate"/)
  assert.match(dateTimePickerSource, /@keydown.alt.down.prevent="openCalendar"/)
  assert.match(dateTimePickerSource, /PageUp: -1, PageDown: 1/)
  assert.match(dateTimePickerSource, /\['date', 'datetime-local', 'time'\]/)
  assert.match(dateTimePickerSource, /v-model="clock\[0\]".*minutes\.slice\(0, 24\)/)
  assert.match(dateTimePickerSource, /length: 60[\s\S]*v-model="clock\[1\]".*:options="minutes"/)
  assert.match(dateTimePickerSource, /@keydown.enter.prevent/)
  assert.match(dateTimePickerSource, /@keydown.esc="resetDraft"/)
  assert.match(dateTimePickerSource, /setCustomValidity\(invalid\.value\)/)
  assert.match(dateTimePickerSource, /timeZone: laboratoryTimeZone/)
  assert.match(dateTimePickerSource, /laboratoryDate\(props\.modelValue, withTime\.value\)/)
  assert.match(dateTimePickerSource, /!laboratoryInstant\(value\)/)
  assert.match(inputSource, /const isDateTimeField = computed/)
  assert.ok(inputSource.includes("['date', 'datetime-local'].includes(props.type)"))
  assert.match(dateTimePickerSource, /<BaseInput\s+v-if="type === 'time'"[\s\S]*type="time"/)
  assert.doesNotMatch(dateTimePickerSource, /date.setHours\(/)
  assert.match(inputSource, /<DateTimePicker/)
  assert.match(appBootstrapSource, /\.component\("DateTimePicker", defineAsyncComponent\(\{\s*loader: \(\) => import\('\.\/Components\/base\/DateTimePicker\.vue'\),\s*delay: 0,\s*loadingComponent:/)
  assert.match(appBootstrapSource, /class: 'ds-field-group', 'aria-busy': true/)
  assert.doesNotMatch(inputSource, /defineAsyncComponent/)

  assert.match(componentSelectInputSource, /ds-combobox-control/)
  assert.match(componentSelectInputSource, /ds-floating-panel/)
  assert.match(componentSelectInputSource, /aria-describedby/)
  assert.match(selectSource, /<Listbox/)
  assert.match(selectSource, /extractOptions\(slots\.default/)
  assert.match(selectSource, /:multiple="multiple"/)
  assert.match(appBootstrapSource, /\.component\("BaseSelect", BaseSelect\)/)

  assert.match(appBootstrapSource, /\.component\("ColorInput", defineAsyncComponent\(\(\) => import\('\.\/Components\/base\/ColorInput\.vue'\)\)\)/)
  for (const componentName of ['BaseInput', 'CheckboxInput', 'FileInput', 'RadioInput', 'RangeInput']) {
    assert.match(appBootstrapSource, new RegExp(`\\.component\\("${componentName}", ${componentName}\\)`))
  }

  const nativeInputPrimitivePaths = [
    '/Components/base/BaseInput.vue',
    '/Components/base/ColorInput.vue',
    '/Components/base/BaseSelect.vue',
    '/Components/base/CheckboxInput.vue',
    '/Components/base/DateTimePicker.vue',
    '/Components/base/FileInput.vue',
    '/Components/base/RadioInput.vue',
    '/Components/base/RangeInput.vue',
    '/Components/base/ToggleField.vue',
  ]

  // These surfaces keep native controls on purpose: their behaviour tests exercise the
  // browser's own labelling, read-only and file-selection semantics. They still wear ds-field.
  const nativeControlExceptionPaths = [
    '/Components/catalogs/ReferenceCatalogManager.vue',
    '/Components/vap-inventory/InventoryItemFormSurface.vue',
    '/Pages/Occurrences/occurrences-import-form.vue',
    '/Pages/VAPInventory/Items/Index.vue',
    '/Pages/VAPMaintenance/Tasks/Import.vue',
  ]

  for (const file of vueFiles) {
    const source = readFileSync(file, 'utf8')

    if (!nativeControlExceptionPaths.some((path) => file.pathname.endsWith(path))) {
      assert.doesNotMatch(source, /<select(?=[\s>])/i, `Native select remains in ${file.pathname}`)
    }

    if (![...nativeInputPrimitivePaths, ...nativeControlExceptionPaths].some((path) => file.pathname.endsWith(path))) {
      for (const match of source.matchAll(/<input\b[^>]*>/gi)) {
        assert.match(match[0], /\btype=["']hidden["']/i, `Native user-facing input remains in ${file.pathname}`)
      }
    }
  }
})

test('analysis tables use semantic selection and data-density controls', () => {
  for (const source of [vapTableSource, vapTableHeaderSource, vapTableBodySource]) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /#ded3bf|#d8cbb8|#25443c|#315149|#fffdf7|#f7f1e7|#07110f|#10231f|#15231f|#143d37|rounded-\[/)
  }

  assert.match(dataTableShellSource, /class="ds-table-shell"/)
  assert.match(dataTableSource, /<table ref="table" class="ds-data-table" :data-stack="stackable \|\| undefined">/)
  assert.match(appBootstrapSource, /\.component\("DataTable", DataTable\)/)
  assert.match(vapTableSource, /<DataTableShell/)
  assert.match(recordsTableSource, /<section class="pl-panel"/)
  assert.match(vapTableHeaderSource, /class="ds-checkbox"/)
  assert.match(vapTableBodySource, /class="ds-checkbox"/)
  assert.match(analysisIndexSource, /<VapTable/)

  for (const file of vueFiles) {
    if (file.pathname.endsWith('/Components/tables/DataTable.vue')) {
      continue
    }

    assert.doesNotMatch(readFileSync(file, 'utf8'), /<table(?=[\s>])/i, `Raw table remains in ${file.pathname}`)
  }
})

test('report studio editor chrome no longer uses the legacy warm workspace palette', () => {
  const editorTemplate = reportStudioWorkbenchSource.split('<template>')[1]?.split('<style>')[0] ?? ''
  const editorCss = reportStudioWorkbenchSource.split('<style>')[1] ?? ''

  assert.match(editorCss, /--studio-border: var\(--ds-border\)/)
  assert.match(editorCss, /--studio-surface: var\(--ds-panel-raised\)/)
  assert.doesNotMatch(editorCss, /#ded3bf|#eadfca|#d8cbb8|#25443c|#29483f|#315149|#15231f|#475a53|#6b7b74|#f8f4ea|#f7f1e7|#fffdf7|#fffaf0|#07110f|#10231f|#143d37|#d9b05f|#b98a34|#9a6e23|#efc76f|#f1d89e|#e9e0d1|#e7dece/)
  assert.doesNotMatch(editorTemplate, /(?:text|bg|border|ring|shadow)-\[?#(?:ded3bf|eadfca|25443c|29483f|15231f|475a53|6b7b74|f7f1e7|fffdf7|fffaf0|07110f|10231f|143d37|d9b05f)/)
  assert.match(reportStudioWorkbenchSource, /v-model="props\.form\.is_default" type="checkbox" class="ds-checkbox"/)
  assert.match(reportStudiosIndexSource, /focus-visible:ring-\[rgb\(var\(--primary-500-rgb\)\)\]/)
  assert.match(reportStudiosIndexSource, /<nav class="grid grid-cols-2 [^"]*sm:flex" aria-label="Áreas do estúdio documental">/)
})

test('shared shell and primitives consume semantic design classes', () => {
  assert.match(layoutSource, /class="lims-app-shell pl-shell"/)
  assert.match(layoutSource, /<area-bar/)
  assert.match(layoutSource, /<aside id="area-column" class="pl-side"/)
  assert.match(layoutSource, /<main ref="stageContent" class="pl-main"/)
  assert.match(layoutSource, /<nav class="pl-bottom" aria-label="Áreas">/)
  assert.match(layoutSource, /const phoneAreas = computed\(\(\) => bottomBarAreas\(navAreas\.value, activeAreaKey\.value\)\)/)
  assert.match(navigationSource, /const areaDefinitions = \[/)
  assert.match(navigationSource, /key: 'commercial', label: 'Comercial'/)
  assert.doesNotMatch(navigationSource, /key: 'customers'/)
  assert.match(navigationSource, /key: 'calibration', label: 'Calibração'/)
  assert.equal((navigationSource.match(/key: '[a-z]+', label: '/g) ?? []).length, 9)
  assert.match(navigationSource, /key: 'admin', label: 'Admin'/)
  assert.doesNotMatch(layoutSource, /motion-v|animate\(element|translateY\(4px\)/)
  assert.match(layoutSource, /watch\(\(\) => page\.component/)
  assert.match(layoutSource, /main\.focus\(\{ preventScroll: true \}\)/)
  assert.match(appCss, /@media \(prefers-reduced-motion: reduce\) \{\s*:is\(\.ds-button, \.ds-icon-button\).*scale: none;/)
  assert.match(layoutSource, /class="ds-command-palette/)
  assert.match(layoutSource, /const openCommandPalette = \(\) =>/)
  assert.match(layoutSource, /const visitCommand = \(command\) =>/)
  assert.match(layoutSource, /@open-command-palette="openCommandPalette"/)
  assert.match(layoutSource, /@keydown\.enter\.prevent="activateCommandPaletteResult"/)
  assert.match(layoutSource, /@keydown\.down\.prevent="moveCommandSelection\(1\)"/)
  assert.match(layoutSource, /:areas="navAreas"/)
  assert.match(layoutSource, /:active-area-key="activeAreaKey"/)
  assert.match(layoutSource, /const filteredCommandGroups = computed/)
  assert.match(layoutSource, /window\.addEventListener\('keydown', handleCommandPaletteShortcut\)/)
  assert.match(layoutSource, /isThemeShortcut\(event\)/)
  assert.match(layoutSource, /gestlab\.menu\.qms.*route\('qms\.index'\).*view_activity_log/)
  assert.match(layoutSource, /gestlab\.menu\.labs.*route\('vap-labs\.labs\.index'\).*view_departments/)
  assert.match(layoutSource, /gestlab\.menu\.responsibility_matrix.*view_users/)
  // Everybody reads the documents opened to the laboratory; the library itself shows each person only theirs.
  assert.match(layoutSource, /gestlab\.menu\.document_manager', href: route\('file-manager'\), show: true/)
  assert.match(layoutSource, /navigationAreas\(navigation\.value/)
  assert.doesNotMatch(layoutSource, /href: '#'/)
  assert.match(layoutSource, /gestlab\.menu\.inventory_analytics/)
  assert.doesNotMatch(layoutSource, /items\.slice\(0, 8\)|\.slice\(0, 8\)|brandingCssVariables/)
  assert.match(layoutSource, /const normalizeSearchValue = \(value\)/)
  assert.match(layoutSource, /\.normalize\('NFD'\)/)
  assert.doesNotMatch(layoutSource, /clockTime|operationalStatus|lims-status-strip/)
  for (const path of ['/qualitycertificates', '/import-certificates', '/export-certificates', '/report-studios']) {
    assert.equal(areaKeyForPath(path), 'certificates', path)
  }
  assert.doesNotMatch(layoutSource, /bg-gradient-to-b from-primary-500\/12 to-transparent/)
  assert.match(inputSource, /class="ds-field/)
  assert.match(inputSource, /aria-describedby/)
  assert.match(inputSource, /const generatedId = useId\(\)/)
  assert.match(selectSource, /const generatedId = useId\(\)/)
  assert.match(textareaSource, /const generatedId = useId\(\)/)
  assert.match(selectSource, /`field-\$\{generatedId\}`/)
  assert.match(textareaSource, /`field-\$\{generatedId\}`/)
  assert.match(moduleHeroSource, /<PageHeader :trail="eyebrow \? \[\{ title: eyebrow \}, \{ title \}\] : \[\]" :title="title" :lede="description">/)
  assert.match(sideNavSource, /defineEmits\(\['open-command-palette', 'navigate'\]\)/)
  assert.doesNotMatch(sideNavSource, /motion-v|AnimatePresence|:exit=|:animate=/)
  assert.match(sideNavSource, /:aria-controls="`\$\{groupId\}-\$\{section.key\}`"/)
  assert.match(sideNavSource, /v-show="isOpen\(section\)" :id="`\$\{groupId\}-\$\{section.key\}`"/)
  assert.match(sideNavSource, /:aria-expanded="isOpen\(section\)"/)
  assert.match(sideNavSource, /:aria-current="activeHref === item\.href \? 'page' : undefined"/)
  assert.match(appCss, /\.pl-side-link\[aria-current="page"\] \{[^}]*inset 3px 0 var\(--pl-accent-text\)[^}]*transition: none;/)
  assert.match(appSidebarSource, /class="pl-lab"/)
  assert.match(appSidebarSource, /labMarkStyle\(activeLab\)/)
  assert.match(appSidebarSource, /<side-nav :area="activeArea"/)
  assert.doesNotMatch(appSidebarSource, /app-rail|app-column|AnimatedIcon/)
  assert.match(areaBarSource, /class="pl-top"/)
  assert.match(areaBarSource, /:aria-current="area\.key === props\.activeAreaKey \? 'page' : undefined"/)
  assert.match(appCss, /\.pl-area\[aria-current="page"\]::after \{[^}]*border-bottom: 2px solid var\(--pl-accent-text\)/)
  assert.match(areaBarSource, /emit\('open-command-palette'\)/)
  assert.match(areaBarSource, /<kbd class="pl-kbd">⇧D<\/kbd>/)
  assert.match(areaBarSource, /from '@lucide\/vue'/)
})

test('shared navigation uses the LIMS application contract', () => {
  assert.match(legacySharedLayoutSource, /<AppLayout :auth="page\.props\.auth"/)
  assert.match(legacySharedLayoutSource, /import AppLayout from '@\/Shared\/Layouts\/Layout\.vue'/)
  assert.doesNotMatch(legacySharedLayoutSource, /Popover|radial-gradient|linear-gradient/)

  for (const source of [
    navItemSource,
    mainMenuSource,
    profileDropdownSource,
    slideOverMenuSource,
    componentMenuItemSource,
  ]) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, legacyExpressiveSurfacePattern)
  }

  assert.match(navItemSource, /ds-nav-item-active/)
  assert.match(mainMenuSource, /class="ds-command-palette overflow-hidden p-2"/)
  assert.match(profileDropdownSource, /class="ds-floating-panel/)
  assert.match(slideOverMenuSource, /class="ds-sidebar-panel/)
  assert.match(componentMenuItemSource, /class="ds-command-palette-item"/)
})

test('calendar and reduced-motion behavior are part of the visual contract', () => {
  assert.match(appCss, /\.ds-calendar \[role="gridcell"\] button:hover:enabled \{ background: var\(--pl-layer\)/)
  assert.match(appCss, /\.ds-calendar \[role="row"\].*repeat\(7/)
  assert.match(dateTimePickerSource, /role="gridcell"[^>]*:aria-selected=/)
  assert.match(appCss, /@media \(prefers-reduced-motion: reduce\)/)
  assert.doesNotMatch(appCss, /\.form-select\s*\{\s*composes:/)
})

test('high-frequency data controls use the shared visual language', () => {
  assert.match(recordsTableSource, /<DataTable v-if="record\.data\.length" class="pl-stack-table">/)
  assert.match(recordsTableSource, /<Pagination\s+v-if="props\.record\.data\.length"/)
  assert.doesNotMatch(recordsTableSource, /ds-command-surface|ds-kicker/)
  assert.match(recordsTableSource, /class="pl-filter-input"/)
  assert.doesNotMatch(recordsTableSource, /color="blue"/)

  assert.match(comboboxSource, /class="ds-combobox-control/)
  assert.match(comboboxSource, /class="ds-floating-panel/)
  assert.match(comboboxSource, /defineOptions\(\{ inheritAttrs: false \}\)/)
  assert.match(comboboxSource, /:class="\$attrs\.class"/)
  assert.match(comboboxSource, /:id="\$attrs\.id"/)
  assert.match(comboboxSource, /class="ds-chip"/)
  assert.match(comboboxSource, /:multiple="props.multiple"/)
  assert.match(comboboxSource, /:aria-label="'Remover ' \+ option\.label"/)
  assert.match(readFileSync('resources/js/Components/vap-table/table.vue', 'utf8'), /<Combobox[^>]+:multiple="column\.type === 'remote_select_multiple'"/)
  assert.match(breadcrumbsSource, /gestlab\.general\.navigation\.breadcrumb/)
  assert.doesNotMatch(breadcrumbsSource, /<span class="sr-only">Home<\/span>/)
  assert.match(dateTimePickerSource, /ds-field pl-10 pr-10/)
  assert.doesNotMatch(dateTimePickerSource, /<style>/)
})

test('analytics charts share product surfaces and tolerate partial API payloads', () => {
  // PlanoChart replaced the ApexCharts wrappers; they are gone, not kept beside it.
  assert.equal(existsSync(new URL('../../resources/js/Components/apex-chart/', import.meta.url)), false)
  assert.equal(existsSync(new URL('../../resources/js/Components/charts/inventory-dashboard.vue', import.meta.url)), false)
  // Plano: one filter row, one metrics strip of facts, charts and lists in plain panels.
  assert.match(inventoryAnalyticsSource, /<form class="pl-filter" role="search"/)
  assert.match(inventoryAnalyticsSource, /<dl class="pl-panel pl-facts pl-facts-2"/)
  assert.match(inventoryAnalyticsSource, /<slot name="areas" \/>/)
  assert.match(inventoryAnalyticsSource, /class="pl-panel-head"/)
  assert.match(inventoryAnalyticsSource, /<DataTable>/)
  assert.match(inventoryAnalyticsSource, /<BaseSelect/)
  assert.match(inventoryAnalyticsSource, /<PlanoChart kind="column" label="Registos de consumo por dia"/)
  assert.match(inventoryAnalyticsSource, /<PlanoChart kind="bar" label="Posições com existências por categoria"/)
  assert.match(inventoryAnalyticsSource, /:reference="\{ value: 90, label: 'Meta 90%' \}" format="percent"/)
  assert.doesNotMatch(inventoryAnalyticsSource, /<apexchart/)
  assert.match(inventoryAnalyticsSource, /function normalizeData/)
  assert.match(inventoryAnalyticsSource, /metrics: data\.metrics \?\? \{\}/)
  assert.match(inventoryAnalyticsSource, /return Array\.isArray\(value\) \? value : \[\]/)
  assert.match(inventoryAnalyticsSource, /fetch\(`\$\{route\('vap-inventory\.analytics\.data'\)\}/)
  assert.match(inventoryAnalyticsSource, /router\.post\(route\('vap-inventory\.analytics\.restock'/)
  assert.match(inventoryAnalyticsSource, /role="alert"/)
  assert.doesNotMatch(inventoryAnalyticsSource, /SimpleSelect|DatePickerEnhanced|Operational metrics|Analytical workspace|Supply assurance|Reagent stewardship|ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-xl|rounded-lg|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|emerald-|amber-|rose-|violet-|shadow-sm|ds-command-surface|ds-kicker|ds-table-shell|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log/)
})

test('VAP inventory analytics hub uses decision-oriented assurance surfaces', () => {
  assert.match(vapInventoryAnalyticsIndexSource, /<div class="pl-page" data-template="page">/)
  assert.match(vapInventoryAnalyticsIndexSource, /<PageHeader/)
  assert.match(vapInventoryAnalyticsIndexSource, /\{ title: 'Inventário', url: route\('vap-inventory\.items\.index'\) \}/)
  assert.match(vapInventoryAnalyticsIndexSource, /<template #actions>[\s\S]*?Gerar relatório/)
  assert.match(vapInventoryAnalyticsIndexSource, /<InventoryAnalytics/)
  assert.match(vapInventoryAnalyticsIndexSource, /<template #areas>[\s\S]*?class="pl-row"/)
  assert.match(vapInventoryAnalyticsIndexSource, /Áreas que exigem acompanhamento/)
  assert.match(vapInventoryAnalyticsIndexSource, /class="ds-modal-panel/)
  assert.match(vapInventoryAnalyticsIndexSource, /const assuranceQueues = computed/)
  assert.match(vapInventoryAnalyticsIndexSource, /function openReportModal/)
  assert.match(vapInventoryAnalyticsIndexSource, /fetch\(route\('vap-inventory\.analytics\.report'/)
  assert.match(vapInventoryAnalyticsIndexSource, /response\.blob\(\)/)
  assert.match(vapInventoryAnalyticsIndexSource, /role="alert"/)
  assert.doesNotMatch(vapInventoryAnalyticsIndexSource, /ConfirmationModal|Inventory intelligence|'Audit'|const summaryCards|ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-xl|rounded-lg|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|emerald-|amber-|rose-|violet-|shadow-sm|ds-command-surface|ds-kicker|ds-table-shell|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log/)
})

test('VAP inventory item index uses the Plano queue template', () => {
  assert.match(vapInventoryItemsIndexSource, /<div class="pl-page" data-template="queue">/)
  assert.match(vapInventoryItemsIndexSource, /<PageHeader :crumbs="crumbs" :title="listTitle" :lede="lede">/)
  // What needs action comes first and filters the register; the search and the filters sit on the list itself.
  assert.match(vapInventoryItemsIndexSource, /<StateCells v-model="localFilters\.attention" :items="attentionCells"/)
  assert.match(vapInventoryItemsIndexSource, /<form class="pl-filter[^"]*" role="search"/)
  assert.match(vapInventoryItemsIndexSource, /class="pl-filter-input"/)
  assert.match(vapInventoryItemsIndexSource, /<section class="pl-panel[^"]*"/)
  assert.match(vapInventoryItemsIndexSource, /class="pl-selection"/)
  assert.match(vapInventoryItemsIndexSource, /<StatusChip/)
  assert.match(vapInventoryItemsIndexSource, /class="ds-button ds-button-primary"/)
  assert.match(vapInventoryItemsIndexSource, /class="ds-table-action ds-table-action-danger"/)
  assert.match(vapInventoryItemsIndexSource, /:aria-label="`Modificar \$\{item\.name\}`"/)
  assert.match(vapInventoryItemsIndexSource, /const itemRows = computed/)
  assert.match(vapInventoryItemsIndexSource, /window\.location\.assign/)
  // The stat strip did not filter and the side panels repeated the area navigation.
  assert.doesNotMatch(vapInventoryItemsIndexSource, /statsCards|quickActions|quickAlerts|Estado geral|Acções rapidas|ds-command-surface|ds-card/)
  assert.doesNotMatch(vapInventoryItemsIndexSource, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-|from-blue-|from-gray-50|to-gray-100|border-gray-300|bg-slate|border-slate|text-slate|shadow-|bg-white|emerald-|amber-|rose-|window\.open/)
})

test('VAP inventory item dossier uses the Plano dossier template', () => {
  assert.match(vapInventoryItemsShowSource, /<div class="pl-page" data-template="dossier">/)
  assert.match(vapInventoryItemsShowSource, /<PageHeader/)
  assert.match(vapInventoryItemsShowSource, /class="pl-dossier-grid"/)
  assert.match(vapInventoryItemsShowSource, /<TabList class="pl-tabs mb-6"/)
  assert.match(vapInventoryItemsShowSource, /<dl class="pl-facts">/)
  assert.equal((vapInventoryItemsShowSource.match(/<NextStepBar\b/g) ?? []).length, 1)
  assert.match(vapInventoryItemsShowSource, /<NextStepBar v-if="!equipment">/)
  assert.equal((vapInventoryItemsShowSource.match(/<EquipmentPanel v-else-if="equipment"/g) ?? []).length, 1)
  assert.match(vapInventoryItemsShowSource, /<EquipmentInterventions :record="equipment"/)
  assert.match(vapInventoryItemsShowSource, /<EquipmentTimeline :record="equipment"/)
  assert.match(vapInventoryItemsShowSource, /class="ds-button ds-button-primary/)
  assert.match(vapInventoryItemsShowSource, /title="Arquivar documento"/)
  assert.match(vapInventoryItemsShowSource, /useRecordArchive/)
  assert.match(vapInventoryItemsShowSource, /v-if="canEdit && document.archived"/)
  assert.match(vapInventoryItemsShowSource, /const overviewFields = computed/)
  assert.match(vapInventoryItemsShowSource, /const identificationFields = computed/)
  assert.match(vapInventoryItemsShowSource, /const technicalSpecFields = computed/)
  assert.match(vapInventoryItemsShowSource, /const nextStep = computed/)
  for (const modal of ['AdjustStockModal', 'TransferStockModal', 'ConsumeReagentModal', 'RecordCalibrationModal']) {
    assert.match(vapInventoryItemsShowSource, new RegExp(`<${modal}\\n`))
  }
  assert.match(vapInventoryItemsShowSource, /window\.location\.assign\(route\('vap-inventory\.items\.attachments\.download-single'/)
  assert.doesNotMatch(vapInventoryItemsShowSource, /apexchart|statusChipClasses|Acções rápidas|ds-command-surface|ds-card/)
  assert.doesNotMatch(vapInventoryItemsShowSource, /commercialDocumentThemeClasses|v-motion|bg-gradient-to|rounded-|from-blue-|from-gray-50|to-gray-100|border-gray-300|bg-slate|border-slate|text-slate|shadow-|bg-white|emerald-|amber-|rose-|#[0-9a-fA-F]{6}\b|window\.open/)
})

test('VAP inventory item forms share a sectioned operational workflow', () => {
  for (const source of [
    inventoryItemFormSurfaceSource,
    vapInventoryItemsCreateSource,
    vapInventoryItemsEditSource,
  ]) {
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|v-motion|bg-gradient-to|rounded-3xl|rounded-2xl|from-blue-|from-gray-50|to-gray-100|border-gray-300|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf/)
    assert.doesNotMatch(source, /console\.error|console\.log/)
  }

  assert.match(inventoryItemFormSurfaceSource, /<form class="pl-page" data-template="form" @submit\.prevent="emit\('submit'\)">/)
  assert.match(inventoryItemFormSurfaceSource, /<PageHeader :crumbs="crumbs" :title="title" :lede="description" \/>/)
  assert.match(inventoryItemFormSurfaceSource, /<section class="pl-form-section">/)
  assert.match(inventoryItemFormSurfaceSource, /<div class="pl-form-grid">/)
  assert.doesNotMatch(inventoryItemFormSurfaceSource, /xl:grid-cols-3|ds-command-surface|ds-card|Validação do registo|Controlos aplicáveis/)
  // One submit, inside the single next-step bar.
  assert.equal((inventoryItemFormSurfaceSource.match(/type="submit"/g) ?? []).length, 1)
  assert.match(inventoryItemFormSurfaceSource, /<NextStepBar>[\s\S]*<button type="submit" class="ds-button ds-button-primary" :disabled="form\.processing">[\s\S]*<\/NextStepBar>/)
  assert.match(inventoryItemFormSurfaceSource, /class="ds-table-action ds-table-action-danger"/)
  assert.match(inventoryItemFormSurfaceSource, /Existências por armazém/)
  assert.match(inventoryItemFormSurfaceSource, /Documentação técnica/)
  assert.match(inventoryItemFormSurfaceSource, /Calibração e metrologia/)
  assert.match(inventoryItemFormSurfaceSource, /const selectedCategory = defineModel\('selectedCategory'\)/)
  assert.match(inventoryItemFormSurfaceSource, /emit\('delete-attachment'/)
  assert.match(inventoryItemFormSurfaceSource, /:has-error="Boolean\(errorFor\('category_id'\)\)"/)
  assert.match(inventoryItemFormSurfaceSource, /:has-error="Boolean\(warehouseErrors\[index\]\?\.id\)"/)

  assert.match(vapInventoryItemsCreateSource, /<InventoryItemFormSurface/)
  assert.match(vapInventoryItemsCreateSource, /mode="create"/)
  assert.match(vapInventoryItemsCreateSource, /v-model:selected-category="selectedCategory"/)
  assert.match(vapInventoryItemsCreateSource, /form\.post\(route\('vap-inventory\.items\.store'\)/)
  assert.match(vapInventoryItemsEditSource, /<InventoryItemFormSurface/)
  assert.match(vapInventoryItemsEditSource, /mode="edit"/)
  assert.match(vapInventoryItemsEditSource, /@delete-attachment="deleteAttachment"/)
  assert.match(vapInventoryItemsEditSource, /form\.put\(route\('vap-inventory\.items\.update'/)
  assert.match(vapInventoryItemsEditSource, /const category = props\.categories\.find/)
  assert.match(vapInventoryItemsCreateSource, /:crumbs="\[\{ title: 'Inventário' \}, \{ title: isEquipment \? 'Equipamentos' : 'Itens', url: catalogue \}, \{ title: isEquipment \? 'Registar equipamento' : 'Novo item' \}\]"/)
  assert.match(vapInventoryItemsCreateSource, /route\('vap-inventory\.items\.index', isEquipment\.value \? \{ inventory_type: 'equipment' \} : \{\}\)/)
  assert.match(vapInventoryItemsCreateSource, /open_equipment: isEquipment\.value/)
  assert.match(vapInventoryItemsEditSource, /\{ title: item\.name, url: route\('vap-inventory\.items\.show', item\.id\) \}, \{ title: 'Modificar' \}/)
  assert.match(vapInventoryItemsEditSource, /<template #notice>[\s\S]*documentFailed \? 'alert' : 'status'/)
})

test('VAP inventory item action widgets use operational modal and scanner surfaces', () => {
  for (const source of [
    adjustStockModalSource,
    transferStockModalSource,
    consumeReagentModalSource,
    recordCalibrationModalSource,
    mobileScannerSource,
    dashSummarySource,
    batchLabelGeneratorSource,
    batchSelectionSource,
  ]) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|confirm\(|alert\(|axios|console\.error|console\.log|window\.open/)
  }

  assert.match(adjustStockModalSource, /route\('vap-inventory\.items\.adjust-stock'/)
  assert.match(transferStockModalSource, /route\('vap-inventory\.transfers\.store'/)
  assert.match(consumeReagentModalSource, /route\('vap-inventory\.reagents\.consume'/)
  assert.match(recordCalibrationModalSource, /route\('vap-inventory\.calibration\.record'/)
  assert.match(mobileScannerSource, /async function requestJson/)
  assert.match(mobileScannerSource, /fetch\(url/)
  assert.match(dashSummarySource, /const cards = computed/)
  assert.match(batchLabelGeneratorSource, /window\.location\.assign\(route\('printBatchLabels'/)
  assert.match(batchSelectionSource, /class="ds-card p-5"/)
})

const procurementPlanoForbidden = /ModuleHero|ModuleCard|commercialDocumentThemeClasses|ds-command-surface|ds-kicker|lims-status-dot|<apexchart|bg-gradient|bg-white|shadow-|rounded-|emerald-|amber-|rose-|#[0-9a-fA-F]{3,8}\b|v-motion|<style|confirm\(|alert\(|console\.error|console\.log|Procurement|Inventory intelligence/

test('VAP inventory needs index uses the Plano queue template', () => {
  assert.match(vapInventoryNeedsIndexSource, /<div class="pl-page" data-template="queue">/)
  assert.match(vapInventoryNeedsIndexSource, /<PageHeader :crumbs="\[\{ title: 'Inventário' \}, \{ title: 'Necessidades' \}\]"/)
  assert.match(vapInventoryNeedsIndexSource, /<StateCells/)
  assert.match(vapInventoryNeedsIndexSource, /stats\?\.by_status/)
  assert.match(vapInventoryNeedsIndexSource, /<form class="pl-filter" role="search"/)
  assert.match(vapInventoryNeedsIndexSource, /<DataTable v-if="needs\.data\.length">/)
  assert.match(vapInventoryNeedsIndexSource, /<Pagination/)
  assert.match(vapInventoryNeedsIndexSource, /procurementQueue/)
  assert.match(vapInventoryNeedsIndexSource, /const readinessTone =/)
  assert.match(vapInventoryNeedsIndexSource, /localFilters\.department_id/)
  assert.match(vapInventoryNeedsIndexSource, /router\.get\(route\('vap-inventory\.needs\.index'\)/)
  assert.match(vapInventoryNeedsIndexSource, /route\('vap-inventory\.needs\.create'\)/)
  assert.doesNotMatch(vapInventoryNeedsIndexSource, procurementPlanoForbidden)
})

test('VAP inventory need dossier keeps the approval and conversion flow', () => {
  assert.match(vapInventoryNeedsShowSource, /<div class="pl-page" data-template="dossier">/)
  assert.match(vapInventoryNeedsShowSource, /<PageHeader/)
  assert.match(vapInventoryNeedsShowSource, /<Journey v-if="journey\.length"/)
  assert.match(vapInventoryNeedsShowSource, /class="pl-dossier-grid"/)
  assert.match(vapInventoryNeedsShowSource, /<NextStepBar>/)
  assert.match(vapInventoryNeedsShowSource, /const traceabilityFields = computed/)
  assert.match(vapInventoryNeedsShowSource, /const decisionHistory = computed/)
  assert.match(vapInventoryNeedsShowSource, /<SupplierNotice :supplier="selectedSupplier" editing/)
  assert.match(vapInventoryNeedsShowSource, /v-if="canApprove"/)
  assert.match(vapInventoryNeedsShowSource, /v-if="canConvertToOrder"/)
  assert.match(vapInventoryNeedsShowSource, /route\('vap-inventory\.needs\.pdf', need\.id\)/)
  assert.match(vapInventoryNeedsShowSource, /actionForm\.post\(route\('vap-inventory\.needs\.approve'/)
  assert.match(vapInventoryNeedsShowSource, /actionForm\.post\(route\('vap-inventory\.needs\.reject'/)
  assert.match(vapInventoryNeedsShowSource, /conversionForm\.post\(route\('vap-inventory\.needs\.convert-to-order'/)
  assert.doesNotMatch(vapInventoryNeedsShowSource, procurementPlanoForbidden)
})

test('VAP inventory need intake uses the Plano form template', () => {
  assert.match(vapInventoryNeedsCreateSource, /<form class="pl-page" data-template="form" @submit\.prevent="submit">/)
  assert.match(vapInventoryNeedsCreateSource, /<PageHeader/)
  assert.match(vapInventoryNeedsCreateSource, /<section class="pl-form-section">/)
  assert.match(vapInventoryNeedsCreateSource, /class="pl-form-grid/)
  assert.match(vapInventoryNeedsCreateSource, /<NextStepBar>/)
  assert.equal((vapInventoryNeedsCreateSource.match(/type="submit"/g) || []).length, 1)
  assert.match(vapInventoryNeedsCreateSource, /class="ds-table-action ds-table-action-danger"/)
  assert.match(vapInventoryNeedsCreateSource, /<Combobox/)
  assert.match(vapInventoryNeedsCreateSource, /const itemOptions = computed/)
  assert.match(vapInventoryNeedsCreateSource, /const nextStepMessage = computed/)
  assert.match(vapInventoryNeedsCreateSource, /const estimatedValue = computed/)
  assert.match(vapInventoryNeedsCreateSource, /function newNeedItem/)
  assert.match(vapInventoryNeedsCreateSource, /form\.transform\(\(data\) =>/)
  assert.match(vapInventoryNeedsCreateSource, /\.post\(route\('vap-inventory\.needs\.store'/)
  assert.doesNotMatch(vapInventoryNeedsCreateSource, procurementPlanoForbidden)
  assert.doesNotMatch(vapInventoryNeedsCreateSource, /axios/)
})

test('VAP inventory orders index uses the Plano queue template', () => {
  assert.match(vapInventoryOrdersIndexSource, /<div class="pl-page" data-template="queue">/)
  assert.match(vapInventoryOrdersIndexSource, /<PageHeader :crumbs="\[\{ title: 'Inventário' \}, \{ title: 'Pedidos de compra' \}\]"/)
  assert.match(vapInventoryOrdersIndexSource, /<StateCells/)
  assert.match(vapInventoryOrdersIndexSource, /stats\?\.by_status/)
  assert.match(vapInventoryOrdersIndexSource, /<form class="pl-filter" role="search"/)
  assert.match(vapInventoryOrdersIndexSource, /<DataTable v-if="orderRows\.length">/)
  assert.match(vapInventoryOrdersIndexSource, /<Pagination/)
  assert.match(vapInventoryOrdersIndexSource, /function statusTone/)
  assert.match(vapInventoryOrdersIndexSource, /supplierRiskLabel/)
  assert.match(vapInventoryOrdersIndexSource, /reception_non_conformity_summary/)
  assert.match(vapInventoryOrdersIndexSource, /function canEdit/)
  assert.match(vapInventoryOrdersIndexSource, /function canReceive/)
  assert.match(vapInventoryOrdersIndexSource, /filters\.get\(route\('vap-inventory\.orders\.index'\)/)
  assert.doesNotMatch(vapInventoryOrdersIndexSource, procurementPlanoForbidden)
})

test('VAP inventory order dossier keeps receipts, cancellation and export', () => {
  assert.match(vapInventoryOrdersShowSource, /<div class="pl-page" data-template="dossier">/)
  assert.match(vapInventoryOrdersShowSource, /<PageHeader/)
  assert.match(vapInventoryOrdersShowSource, /<Journey v-if="journey\.length"/)
  assert.match(vapInventoryOrdersShowSource, /class="pl-dossier-grid"/)
  assert.match(vapInventoryOrdersShowSource, /class="pl-tabs" role="tablist"/)
  assert.equal((vapInventoryOrdersShowSource.match(/<NextStepBar>/g) || []).length, 1)
  assert.match(vapInventoryOrdersShowSource, /class="ds-modal-panel/)
  assert.match(vapInventoryOrdersShowSource, /const orderDetailFields = computed/)
  assert.match(vapInventoryOrdersShowSource, /const receptionBreakdown = computed/)
  assert.match(vapInventoryOrdersShowSource, /function itemStatusTone/)
  assert.match(vapInventoryOrdersShowSource, /function openCancelModal/)
  assert.match(vapInventoryOrdersShowSource, /router\.post\(route\('vap-inventory\.orders\.cancel'/)
  assert.match(vapInventoryOrdersShowSource, /receiptError\.value/)
  assert.match(vapInventoryOrdersShowSource, /role="alert">\{\{ receiptError \}\}/)
  assert.match(vapInventoryOrdersShowSource, /router\.post\(route\('vap-inventory\.orders\.receive'/)
  assert.match(vapInventoryOrdersShowSource, /route\('vap-inventory\.orders\.edit', order\.id\)/)
  assert.match(vapInventoryOrdersShowSource, /window\.location\.assign\(route\('vap-inventory\.orders\.export-pdf'/)
  assert.doesNotMatch(vapInventoryOrdersShowSource, procurementPlanoForbidden)
  assert.doesNotMatch(vapInventoryOrdersShowSource, /window\.open/)
})

test('VAP inventory order forms share the Plano form template', () => {
  for (const source of [
    inventoryOrderFormSurfaceSource,
    vapInventoryOrdersCreateSource,
    vapInventoryOrdersEditSource,
  ]) {
    assert.doesNotMatch(source, procurementPlanoForbidden)
  }

  assert.match(inventoryOrderFormSurfaceSource, /<form class="pl-page" data-template="form" @submit\.prevent="submit">/)
  assert.match(inventoryOrderFormSurfaceSource, /<PageHeader :crumbs="crumbs"/)
  assert.match(inventoryOrderFormSurfaceSource, /<section class="pl-form-section">/)
  assert.match(inventoryOrderFormSurfaceSource, /class="pl-form-grid/)
  assert.match(inventoryOrderFormSurfaceSource, /<NextStepBar>/)
  assert.equal((inventoryOrderFormSurfaceSource.match(/type="submit"/g) || []).length, 1)
  assert.match(inventoryOrderFormSurfaceSource, /class="ds-field"/)
  assert.match(inventoryOrderFormSurfaceSource, /const orderTotals = computed/)
  assert.match(inventoryOrderFormSurfaceSource, /<SupplierNotice :supplier="selectedSupplier" editing/)
  assert.match(inventoryOrderFormSurfaceSource, /function validateItems/)
  assert.match(inventoryOrderFormSurfaceSource, /function saveAsDraft/)
  assert.match(inventoryOrderFormSurfaceSource, /form\.post\(route\('vap-inventory\.orders\.store'\)/)
  assert.match(inventoryOrderFormSurfaceSource, /form\.put\(route\('vap-inventory\.orders\.update'/)

  assert.match(vapInventoryOrdersCreateSource, /<InventoryOrderFormSurface/)
  assert.match(vapInventoryOrdersCreateSource, /mode="create"/)
  assert.match(vapInventoryOrdersEditSource, /<InventoryOrderFormSurface/)
  assert.match(vapInventoryOrdersEditSource, /mode="edit"/)
})

test('VAP inventory transfer queue uses the Plano queue template', () => {
  assert.match(vapInventoryTransfersIndexSource, /<div class="pl-page" data-template="queue">/)
  assert.match(vapInventoryTransfersIndexSource, /<PageHeader[\s\S]*?:crumbs="\[\{ title: 'Inventário'/)
  assert.match(vapInventoryTransfersIndexSource, /<StateCells v-model="localFilters\.status"/)
  assert.match(vapInventoryTransfersIndexSource, /\{ key: 'sent', label: 'Em trânsito', value: props\.stats\?\.in_transit/)
  assert.match(vapInventoryTransfersIndexSource, /\{ key: 'received', label: 'Recebidas', value: props\.stats\?\.received/)
  assert.match(vapInventoryTransfersIndexSource, /<form class="pl-filter" role="search"/)
  assert.match(vapInventoryTransfersIndexSource, /<section class="pl-panel" aria-label="Transferências registadas">\s*<DataTable/)
  assert.match(vapInventoryTransfersIndexSource, /<Pagination/)
  assert.match(vapInventoryTransfersIndexSource, /class="ds-modal-panel/)
  assert.match(vapInventoryTransfersIndexSource, /function statusTone/)
  assert.match(vapInventoryTransfersIndexSource, /router\.get\(route\('vap-inventory\.transfers\.index'\)/)
  assert.match(vapInventoryTransfersIndexSource, /:aria-label="`Receber transferência \$\{transfer\.id\}`"/)
  assert.doesNotMatch(vapInventoryTransfersIndexSource, /ds-command-surface|ds-command-toolbar|ds-table-shell|statCards|workflowSteps|rounded-|bg-white|emerald-|amber-|rose-|cyan-/)
  assert.match(vapInventoryTransfersIndexSource, /function openReceiveModal/)
  assert.match(vapInventoryTransfersIndexSource, /function openCancelModal/)
  assert.match(vapInventoryTransfersIndexSource, /receiveForm\.post\(route\('vap-inventory\.transfers\.receive'/)
  assert.match(vapInventoryTransfersIndexSource, /cancelForm\.post\(route\('vap-inventory\.transfers\.cancel'/)
  assert.doesNotMatch(vapInventoryTransfersIndexSource, /ModuleHero|ModuleCard|ConfirmationModal|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log/)
})

test('VAP inventory transfer form uses the Plano form template', () => {
  assert.match(vapInventoryTransfersCreateSource, /<form class="pl-page" data-template="form" @submit\.prevent="submit">/)
  assert.match(vapInventoryTransfersCreateSource, /<PageHeader/)
  assert.equal((vapInventoryTransfersCreateSource.match(/class="pl-form-section"/g) || []).length, 3)
  assert.match(vapInventoryTransfersCreateSource, /class="pl-form-grid"/)
  assert.match(vapInventoryTransfersCreateSource, /class="ds-field/)
  assert.match(vapInventoryTransfersCreateSource, /<NextStepBar>[\s\S]*?type="submit" class="ds-button ds-button-primary"[\s\S]*?<\/NextStepBar>/)
  assert.equal((vapInventoryTransfersCreateSource.match(/type="submit"/g) || []).length, 1)
  assert.match(vapInventoryTransfersCreateSource, /min="0\.0001"\s+step="0\.0001"/)
  assert.doesNotMatch(vapInventoryTransfersCreateSource, /ds-command-surface|ds-table-shell|ds-card|readinessSteps|rounded-|bg-white|emerald-|amber-|rose-|cyan-/)
  assert.match(vapInventoryTransfersCreateSource, /const warehouseStockRows = computed/)
  assert.match(vapInventoryTransfersCreateSource, /async function fetchRealTimeStock/)
  assert.match(vapInventoryTransfersCreateSource, /fetch\(route\('vap-inventory\.transfers\.item-stock-all'/)
  assert.match(vapInventoryTransfersCreateSource, /form\.transform\(\(data\) =>/)
  assert.match(vapInventoryTransfersCreateSource, /\.post\(route\('vap-inventory\.transfers\.store'/)
  assert.doesNotMatch(vapInventoryTransfersCreateSource, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log/)
})

test('VAP inventory transfer dossier uses the Plano dossier template with receipt dialogs', () => {
  assert.match(vapInventoryTransfersShowSource, /<div class="pl-page" data-template="dossier">/)
  assert.match(vapInventoryTransfersShowSource, /<PageHeader/)
  assert.match(vapInventoryTransfersShowSource, /<div class="pl-dossier-grid">/)
  assert.match(vapInventoryTransfersShowSource, /<Journey :steps="journeySteps"/)
  assert.match(vapInventoryTransfersShowSource, /Linha transferida/)
  assert.match(vapInventoryTransfersShowSource, /<aside class="grid min-w-0 gap-6">[\s\S]*?class="pl-facts"/)
  assert.equal((vapInventoryTransfersShowSource.match(/<NextStepBar>/g) || []).length, 1)
  assert.match(vapInventoryTransfersShowSource, /<button v-if="canReceive" type="button" class="ds-button ds-button-primary" @click="openReceiveModal">/)
  assert.match(vapInventoryTransfersShowSource, /<button v-if="canCancel"/)
  assert.match(vapInventoryTransfersShowSource, /route\('vap-inventory\.reports\.stock-movement'/)
  assert.match(vapInventoryTransfersShowSource, /class="ds-modal-panel/)
  assert.doesNotMatch(vapInventoryTransfersShowSource, /apexchart|charts|ds-command-surface|summaryCards|MutationObserver|rounded-|bg-white|emerald-|amber-|rose-|cyan-/)
  assert.match(vapInventoryTransfersShowSource, /function openReceiveModal/)
  assert.match(vapInventoryTransfersShowSource, /function openCancelModal/)
  assert.match(vapInventoryTransfersShowSource, /receiveForm\.transform\(\(data\) =>/)
  assert.match(vapInventoryTransfersShowSource, /cancelForm\.post\(route\('vap-inventory\.transfers\.cancel'/)
  assert.doesNotMatch(vapInventoryTransfersShowSource, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log/)
})

test('VAP low-stock report uses replenishment assurance surfaces', () => {
  assert.match(vapInventoryLowStockReportSource, /<div class="pl-page" data-template="page">/)
  assert.match(vapInventoryLowStockReportSource, /<PageHeader/)
  assert.match(vapInventoryLowStockReportSource, /<template #actions>\s*<InventoryReportExportButton report-type="low_stock" :filters="filters" \/>/)
  assert.match(vapInventoryLowStockReportSource, /<form class="pl-filter" role="search"/)
  assert.match(vapInventoryLowStockReportSource, /<dl class="pl-panel pl-facts pl-facts-2/)
  assert.match(vapInventoryLowStockReportSource, /<section class="pl-panel min-w-0"/)
  assert.match(vapInventoryLowStockReportSource, /<DataTable/)
  assert.match(vapInventoryLowStockReportSource, /<Pagination/)
  assert.match(vapInventoryLowStockReportSource, /const summaryCards = computed/)
  assert.match(vapInventoryLowStockReportSource, /const activeFilterPills = computed/)
  assert.match(vapInventoryLowStockReportSource, /router\.get\(route\('vap-inventory\.reports\.low-stock'/)
  assert.match(vapInventoryLowStockReportSource, /class="ds-button ds-button-primary/)
  assert.match(vapInventoryLowStockReportSource, /<PlanoChart kind="bar" label="Itens por severidade"/)
  assert.match(vapInventoryLowStockReportSource, /<PlanoChart kind="donut" label="Itens em falta por armazém"/)
  assert.match(vapInventoryLowStockReportSource, /const recommendedOrders = computed/)
  assert.match(vapInventoryLowStockReportSource, /function statusTone/)
  assert.match(vapInventoryLowStockReportSource, /function stockPercentage/)
  assert.match(vapInventoryLowStockReportSource, /router\.visit\(route\('vap-inventory\.orders\.create'/)
  assert.match(vapInventoryLowStockReportSource, /:last_page="inventory\.last_page"/)
  // Phase 1: downloads go through the validated, permission-scoped export button.
  assert.match(vapInventoryLowStockReportSource, /<InventoryReportExportButton report-type="low_stock" :filters="filters" \/>/)
  assert.doesNotMatch(vapInventoryLowStockReportSource, /window\.open|ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-xl|rounded-lg|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|emerald-|amber-|rose-|violet-|shadow-sm|ds-command-surface|ds-kicker|ds-table-shell|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log/)
})

test('VAP inventory-value report uses reconciliation and financial-control surfaces', () => {
  assert.match(vapInventoryValueReportSource, /<div class="pl-page" data-template="page">/)
  assert.match(vapInventoryValueReportSource, /<PageHeader/)
  assert.match(vapInventoryValueReportSource, /<template #actions>\s*<InventoryReportExportButton report-type="inventory_value" :filters="filters" \/>/)
  assert.match(vapInventoryValueReportSource, /<form class="pl-filter" role="search"/)
  assert.match(vapInventoryValueReportSource, /<dl class="pl-panel pl-facts pl-facts-2/)
  assert.match(vapInventoryValueReportSource, /<section class="pl-panel min-w-0"/)
  assert.match(vapInventoryValueReportSource, /<DataTable/)
  assert.match(vapInventoryValueReportSource, /<Pagination/)
  assert.match(vapInventoryValueReportSource, /const summaryCards = computed/)
  assert.match(vapInventoryValueReportSource, /const activeFilterPills = computed/)
  assert.match(vapInventoryValueReportSource, /router\.get\(route\('vap-inventory\.reports\.inventory-value'/)
  assert.match(vapInventoryValueReportSource, /<PlanoChart kind="bar" label="Valor por categoria"/)
  assert.match(vapInventoryValueReportSource, /<PlanoChart kind="donut" label="Exposição por armazém"/)
  assert.match(vapInventoryValueReportSource, /function unitCost\(position\)/)
  assert.match(vapInventoryValueReportSource, /sort_by: 'qty_available'/)
  // Phase 1: downloads go through the validated, permission-scoped export button.
  assert.match(vapInventoryValueReportSource, /<InventoryReportExportButton report-type="inventory_value" :filters="filters" \/>/)
  assert.doesNotMatch(vapInventoryValueReportSource, /window\.open|ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-xl|rounded-lg|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|emerald-|amber-|rose-|violet-|shadow-sm|ds-command-surface|ds-kicker|ds-table-shell|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log/)
})

test('VAP consumption report uses reagent-stewardship and traceability surfaces', () => {
  assert.match(vapInventoryConsumptionReportSource, /<div class="pl-page" data-template="page">/)
  assert.match(vapInventoryConsumptionReportSource, /<PageHeader/)
  assert.match(vapInventoryConsumptionReportSource, /<template #actions>\s*<InventoryReportExportButton report-type="consumption" :filters="filters" \/>/)
  assert.match(vapInventoryConsumptionReportSource, /<form class="pl-filter" role="search"/)
  assert.match(vapInventoryConsumptionReportSource, /<dl class="pl-panel pl-facts pl-facts-2/)
  assert.match(vapInventoryConsumptionReportSource, /<section class="pl-panel min-w-0"/)
  assert.match(vapInventoryConsumptionReportSource, /<DataTable/)
  assert.match(vapInventoryConsumptionReportSource, /<Pagination/)
  assert.match(vapInventoryConsumptionReportSource, /const summaryCards = computed/)
  assert.match(vapInventoryConsumptionReportSource, /const activeFilterPills = computed/)
  assert.match(vapInventoryConsumptionReportSource, /router\.get\(route\('vap-inventory\.reports\.consumption'/)
  assert.match(vapInventoryConsumptionReportSource, /<Combobox/)
  assert.match(vapInventoryConsumptionReportSource, /<PlanoChart kind="bar" :label="singleItem \? 'Quantidade consumida'/)
  assert.match(vapInventoryConsumptionReportSource, /<PlanoChart kind="donut" label="Registos de consumo por utilizador"/)
  assert.match(vapInventoryConsumptionReportSource, /<PlanoChart :kind="singleItem \? 'area' : 'column'"/)
  assert.match(vapInventoryConsumptionReportSource, /function selectItem/)
  // Phase 1: downloads go through the validated, permission-scoped export button.
  assert.match(vapInventoryConsumptionReportSource, /<InventoryReportExportButton report-type="consumption" :filters="filters" \/>/)
  assert.doesNotMatch(vapInventoryConsumptionReportSource, /window\.open|ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-xl|rounded-lg|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|emerald-|amber-|rose-|violet-|shadow-sm|ds-command-surface|ds-kicker|ds-table-shell|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log/)
})

test('VAP stock-movement report uses audit-trail and reconciliation surfaces', () => {
  assert.match(vapInventoryStockMovementReportSource, /<div class="pl-page" data-template="page">/)
  assert.match(vapInventoryStockMovementReportSource, /<PageHeader/)
  assert.match(vapInventoryStockMovementReportSource, /<template #actions>\s*<InventoryReportExportButton report-type="stock_movement" :filters="filters" \/>/)
  assert.match(vapInventoryStockMovementReportSource, /<form class="pl-filter" role="search"/)
  assert.match(vapInventoryStockMovementReportSource, /<dl class="pl-panel pl-facts pl-facts-2/)
  assert.match(vapInventoryStockMovementReportSource, /<section class="pl-panel min-w-0"/)
  assert.match(vapInventoryStockMovementReportSource, /<DataTable/)
  assert.match(vapInventoryStockMovementReportSource, /<Pagination/)
  assert.match(vapInventoryStockMovementReportSource, /const summaryCards = computed/)
  assert.match(vapInventoryStockMovementReportSource, /const activeFilterPills = computed/)
  assert.match(vapInventoryStockMovementReportSource, /router\.get\(route\('vap-inventory\.reports\.stock-movement'/)
  assert.match(vapInventoryStockMovementReportSource, /<Combobox/)
  assert.match(vapInventoryStockMovementReportSource, /<PlanoChart kind="bar" label="Movimentos por tipo"/)
  assert.match(vapInventoryStockMovementReportSource, /<PlanoChart v-if="singleItem" kind="column" label="Entradas, saídas e saldo"/)
  assert.match(vapInventoryStockMovementReportSource, /<PlanoChart kind="line" :label="singleItem \? 'Quantidades movimentadas por dia'/)
  assert.match(vapInventoryStockMovementReportSource, /role="tablist" aria-label="Modo do relatório"/)
  assert.match(vapInventoryStockMovementReportSource, /function setView/)
  assert.match(vapInventoryStockMovementReportSource, /function quantityLabel/)
  // Phase 1: downloads go through the validated, permission-scoped export button.
  assert.match(vapInventoryStockMovementReportSource, /<InventoryReportExportButton report-type="stock_movement" :filters="filters" \/>/)
  assert.doesNotMatch(vapInventoryStockMovementReportSource, /window\.open|ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-xl|rounded-lg|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|emerald-|amber-|rose-|violet-|shadow-sm|ds-command-surface|ds-kicker|ds-table-shell|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log/)
})

test('VAP reagent expiry report uses the Plano page template with FEFO state cells', () => {
  assert.match(vapInventoryExpiryReportSource, /<div class="pl-page" data-template="page">/)
  assert.match(vapInventoryExpiryReportSource, /<PageHeader/)
  assert.match(vapInventoryExpiryReportSource, /<StateCells v-model="filters\.status"/)
  assert.match(vapInventoryExpiryReportSource, /\{ key: 'expired', label: 'Expirados', value: props\.stats\?\.expired/)
  assert.match(vapInventoryExpiryReportSource, /<form class="pl-filter" role="search"/)
  assert.match(vapInventoryExpiryReportSource, /<section class="pl-panel"[^>]*>\s*<DataTable/)
  assert.match(vapInventoryExpiryReportSource, /<Pagination/)
  assert.match(vapInventoryExpiryReportSource, /v-if="exportError"[^>]*role="alert"/)
  assert.doesNotMatch(vapInventoryExpiryReportSource, /ds-command-surface|ds-table-shell|summaryCards|expiryWindows|rounded-|bg-white|emerald-|amber-|rose-|violet-|cyan-|Replacement planning/)
  assert.match(vapInventoryExpiryReportSource, /function daysToExpiry/)
  assert.match(vapInventoryExpiryReportSource, /function shelfLifePercentage/)
  assert.match(vapInventoryExpiryReportSource, /router\.get\(route\('vap-inventory\.items\.reagents\.expiry'/)
  assert.match(vapInventoryExpiryReportSource, /fetch\(route\('vap-inventory\.analytics\.report'/)
  assert.doesNotMatch(vapInventoryExpiryReportSource, /markAllExpired|markDisposed|sendExpiryAlerts|ConfirmationModal|ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log/)
})

test('VAP calibration schedule uses the Plano queue template with due-date state cells', () => {
  assert.match(vapInventoryCalibrationScheduleSource, /<div class="pl-page" data-template="queue">/)
  assert.match(vapInventoryCalibrationScheduleSource, /<PageHeader/)
  assert.match(vapInventoryCalibrationScheduleSource, /<StateCells v-model="filters\.status"/)
  assert.match(vapInventoryCalibrationScheduleSource, /\{ key: 'overdue', label: 'Atrasados', value: props\.stats\?\.total_due/)
  assert.match(vapInventoryCalibrationScheduleSource, /\{ key: 'due_soon', label: 'Até 30 dias'/)
  assert.match(vapInventoryCalibrationScheduleSource, /\{ key: 'upcoming', label: 'Após 30 dias'/)
  assert.match(vapInventoryCalibrationScheduleSource, /\{ key: 'pending', label: 'Por regularizar'/)
  assert.match(vapInventoryCalibrationScheduleSource, /v-if="item\.pending"[^>]*>Validade por confirmar/)
  assert.match(vapInventoryCalibrationScheduleSource, /item\.is_metrologically_ready \? 'Uso permitido.*: 'Uso bloqueado'/)
  assert.match(vapInventoryCalibrationScheduleSource, /<form class="pl-filter" role="search"/)
  assert.match(vapInventoryCalibrationScheduleSource, /<section class="pl-panel"[^>]*>\s*<DataTable/)
  assert.match(vapInventoryCalibrationScheduleSource, /<Pagination/)
  assert.doesNotMatch(vapInventoryCalibrationScheduleSource, /ds-command-surface|ds-table-shell|summaryCards|calibrationWindows|rounded-|bg-white|emerald-|amber-|rose-|violet-|cyan-|Metrology assurance|Calibration windows|Planning links/)
  assert.match(vapInventoryCalibrationScheduleSource, /function daysToCalibration/)
  assert.match(vapInventoryCalibrationScheduleSource, /function calibrationUtilization/)
  assert.match(vapInventoryCalibrationScheduleSource, /route\('vap-inventory\.items\.calibration\.schedule'/)
  assert.match(vapInventoryCalibrationScheduleSource, /route\('vap-maintenance\.tasks\.create'/)
  assert.doesNotMatch(vapInventoryCalibrationScheduleSource, /scheduleCalibrations|recordCalibration|rescheduleCalibration|sendCalibrationAlerts|generateCalibrationReport|prompt\(|window\.open|alert\(|ConfirmationModal|ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|axios|console\.error|console\.log/)
})

test('VAP inventory reagent consumption register uses the Plano queue template', () => {
  assert.match(vapInventoryReagentConsumptionSource, /<div class="pl-page" data-template="queue">/)
  assert.match(vapInventoryReagentConsumptionSource, /<PageHeader/)
  assert.match(vapInventoryReagentConsumptionSource, /<dl class="pl-panel pl-facts pl-facts-2 mb-10"/)
  assert.match(vapInventoryReagentConsumptionSource, /<form class="pl-filter" role="search" @submit\.prevent="applyFilters">/)
  assert.match(vapInventoryReagentConsumptionSource, /<section class="pl-panel"[^>]*>\s*<DataTable/)
  assert.match(vapInventoryReagentConsumptionSource, /<Pagination/)
  assert.match(vapInventoryReagentConsumptionSource, /class="ds-button ds-button-primary"/)
  assert.match(vapInventoryReagentConsumptionSource, /class="ds-table-action ds-table-action-danger"/)
  assert.match(vapInventoryReagentConsumptionSource, /:aria-label="`Reverter consumo de \$\{consumption\.reagent_name\}`"/)
  assert.doesNotMatch(vapInventoryReagentConsumptionSource, /ds-command-surface|ds-table-shell|ds-card|summaryCards|lims-status-dot|rounded-|bg-white|emerald-|amber-|rose-|red-/)
  assert.match(vapInventoryReagentConsumptionSource, /const activeFilterCount = computed/)
  assert.match(vapInventoryReagentConsumptionSource, /filters\.get\(route\('vap-inventory\.reagents\.consumption\.index'\)/)
  assert.match(vapInventoryReagentConsumptionSource, /<InventoryReportExportButton report-type="consumption" :filters="filters.data\(\)"/)
  assert.match(vapInventoryReagentConsumptionSource, /useConsumptionReversal/)
  assert.doesNotMatch(vapInventoryReagentConsumptionSource, /consumption\.destroy|router\.delete/)
  assert.match(vapInventoryReagentConsumptionSource, /<confirm-dialog/)
  assert.doesNotMatch(vapInventoryReagentConsumptionSource, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|confirm\(|alert\(|axios|console\.error|console\.log/)
})

test('VAP inventory reagent consumption form and dossier use the Plano templates', () => {
  for (const source of [
    vapInventoryReagentConsumptionCreateSource,
    vapInventoryReagentConsumptionShowSource,
  ]) {
    assert.match(source, /class="pl-page" data-template="(form|dossier)"/)
    assert.match(source, /<PageHeader/)
    assert.equal((source.match(/<NextStepBar>/g) || []).length, 1)
    assert.match(source, /<confirm-dialog/)
    assert.doesNotMatch(source, /ds-command-surface|ds-card|ds-kicker|lims-status-dot|rounded-|bg-white|emerald-|amber-|rose-|red-/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log/)
  }

  assert.match(vapInventoryReagentConsumptionCreateSource, /<form class="pl-page" data-template="form" @submit\.prevent="submit">/)
  assert.equal((vapInventoryReagentConsumptionCreateSource.match(/class="pl-form-section"/g) || []).length, 2)
  assert.equal((vapInventoryReagentConsumptionCreateSource.match(/type="submit"/g) || []).length, 1)
  assert.match(vapInventoryReagentConsumptionCreateSource, /form\.post\(route\('vap-inventory\.reagents\.consumption\.store'\)/)
  assert.match(vapInventoryReagentConsumptionCreateSource, /router\.visit\(props\.backUrl \|\| route\('dashboard'\)\)/)

  assert.match(vapInventoryReagentConsumptionShowSource, /<div class="pl-dossier-grid">/)
  assert.match(vapInventoryReagentConsumptionShowSource, /<aside class="grid min-w-0 gap-6">[\s\S]*?class="pl-facts"/)
  assert.match(vapInventoryReagentConsumptionShowSource, /<NextStepBar>[\s\S]*?class="ds-button ds-button-danger"[\s\S]*?@click="reversal\.open\(consumption\)"[\s\S]*?<\/NextStepBar>/)
  assert.match(vapInventoryReagentConsumptionShowSource, /v-if="consumption\.reversal" class="pl-banner pl-banner-ok/)
  assert.match(vapInventoryReagentConsumptionShowSource, /reverseUrl: id => route\('vap-inventory\.reagents\.consumption\.reverse', id\)/)
  assert.doesNotMatch(vapInventoryReagentConsumptionShowSource, /consumption\.destroy/)
})

test('VAP nonconformity CAPA workflow uses quality dossier surfaces', () => {
  const capaWorkflowSources = [
    vapNonConformitiesIndexSource,
    vapNonConformitiesCreateSource,
    vapNonConformitiesEditSource,
    vapNonConformitiesShowSource,
    vapNonConformityFormSource,
  ]

  for (const source of capaWorkflowSources) {
    if (source !== vapNonConformityFormSource) assert.match(source, /<div class="pl-page space-y-6"/)
    assert.match(source, /ds-|pl-/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-|font-black|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open/)
  }

  // The list opens on the board; the same filters feed the register and the trends.
  assert.match(vapNonConformitiesIndexSource, /<PageHeader title="Não conformidades" :lede="lede">/)
  assert.match(vapNonConformitiesIndexSource, /<StateCells v-if="!filters\.archived" v-model="scope" :items="scopeCells"/)
  assert.match(vapNonConformitiesIndexSource, /<LaneBoard v-if="workspaceView === 'board'"/)
  assert.match(vapNonConformitiesIndexSource, /const workspaceView = ref\(props\.filters\.archived \? 'register' : 'board'\)/)
  assert.match(vapNonConformitiesIndexSource, /<PlanoChart kind="column" label="Não conformidades relatadas por mês"/)
  assert.match(vapNonConformitiesIndexSource, /<PlanoChart kind="bar" label="Não conformidades por severidade"/)
  assert.match(vapNonConformitiesIndexSource, /<PlanoChart kind="bar" label="Não conformidades por categoria"/)
  assert.match(vapNonConformitiesIndexSource, /Onde se repetem/)
  assert.match(vapNonConformitiesIndexSource, /<NonConformityTriage v-if="triaging"/)
  assert.match(vapNonConformitiesIndexSource, /<ConfirmDialog/)
  assert.match(vapNonConformitiesIndexSource, /router\.get\(route\('vap_non_conformities\.index'/)
  assert.match(vapNonConformitiesIndexSource, /useRecordArchive/)
  assert.match(vapNonConformitiesIndexSource, /archive\.submit\('delete'/)
  assert.match(vapNonConformitiesIndexSource, /downloads\.download/)

  assert.match(vapNonConformitiesCreateSource, /<NonConformityForm/)
  assert.match(vapNonConformitiesCreateSource, /\.\.\.props\.prefill/)
  assert.match(vapNonConformitiesCreateSource, /:is-editing="false"/)
  assert.match(vapNonConformitiesEditSource, /<NonConformityForm/)
  assert.match(vapNonConformitiesEditSource, /:is-editing="true"/)

  // Show transferred environmental and traceability evidence and reveal the investigation on validation errors.
  assert.match(vapNonConformityFormSource, /class="pl-form-section"/)
  assert.match(vapNonConformityFormSource, /const investigating = ref\(props\.isEditing \|\| \(\['supplier', 'supplier_order', 'supplier_task', 'environmental_condition', 'calibration_trace', 'proficiency_test'\]\.includes\(props\.source\?\.kind\)\s+&& Boolean\(form\.comments \|\| form\.root_cause \|\| form\.corrective_actions\)\)\)/)
  assert.match(vapNonConformityFormSource, /source\.kind === 'calibration_trace'/)
  assert.match(vapNonConformityFormSource, /Verifique o tratamento do problema de rastreabilidade/)
  assert.match(vapNonConformityFormSource, /investigating\.value = true/)
  assert.match(vapNonConformityFormSource, /async function focusFirstErrorSection/)
  assert.match(vapNonConformityFormSource, /severityGuidance\[key\]/)
  assert.match(vapNonConformityFormSource, /Usar os cinco porquês/)
  assert.match(vapNonConformityFormSource, /class="ds-field"/)
  assert.match(vapNonConformityFormSource, /class="ds-button ds-button-primary"/)
  assert.match(vapNonConformityFormSource, /function cloneInitialActions/)
  assert.match(vapNonConformityFormSource, /form\.post\(route\('vap_non_conformities\.store'/)
  assert.match(vapNonConformityFormSource, /route\('vap_non_conformities\.update'/)

  assert.match(vapNonConformitiesShowSource, /:title="nonConformity\.title"/)
  assert.match(vapNonConformitiesShowSource, /<Journey :steps="journey"/)
  assert.match(vapNonConformitiesShowSource, /<NextStepBar v-if="next/)
  assert.match(vapNonConformitiesShowSource, /<ConfirmDialog/)
  assert.match(vapNonConformitiesShowSource, /const narratives = computed/)
  assert.match(vapNonConformitiesShowSource, /route\('vap_non_conformities\.create', \{ repeats: nonConformity\.id \}\)/)
  assert.match(vapNonConformitiesShowSource, /route\('vap_non_conformities\.export\.details\.pdf'/)
  assert.match(vapNonConformitiesShowSource, /useRecordArchive/)
  assert.match(vapNonConformitiesShowSource, /archive\.submit\('delete'/)
  assert.match(vapNonConformitiesShowSource, /archive\.submit\('restore'/)
})

test('operational settings and backup monitoring use semantic product surfaces', () => {
  assert.match(systemSettingsSource, /class="ds-panel overflow-hidden"/)
  assert.match(systemSettingsSource, /class="ds-settings-tab group/)
  assert.match(systemSettingsSource, /ds-settings-tab-active/)
  assert.match(systemSettingsSource, /class="pl-nextbar pl-nextbar-inline"/)
  assert.match(systemSettingsSource, /<SettingsField/)
  assert.match(systemSettingsSource, /form\.post\(route\('generalsettings\.update'\)/)
  assert.match(systemSettingsSource, /Assinatura e validação documental/)
  assert.match(systemSettingsSource, /Correio electrónico e notificações/)
  assert.doesNotMatch(systemSettingsSource, /commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|from-blue-|from-gray-50|to-gray-100|border-gray-300|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf/)

  assert.match(settingsFieldSource, /<BaseInput [^>]*:label="label"/)
  assert.match(settingsFieldSource, /<BaseTextarea [^>]*:label="label"/)
  assert.equal((settingsFieldSource.match(/:error="error"/g) || []).length, 2)
  assert.match(settingsFieldSource, /:autocomplete="monospace \? 'off' : undefined"/)
  assert.match(settingsFieldSource, /<dt [^>]*>{{ label }}/)
  const swatch = readFileSync('resources/js/Components/base/ColorInput.vue', 'utf8')
  assert.match(swatch, /<input type="color" :value="colour"/)
  assert.match(swatch, /emit\('update:modelValue', \$event.target.value\)/)
  assert.doesNotMatch(swatch + systemSettingsSource, /vue3-colorpicker|ColorPicker/)
  assert.doesNotMatch(settingsFieldSource, /rounded-3xl|rounded-2xl|bg-slate|border-slate|text-slate|shadow-sm/)

  assert.match(labelPrintSettingsSource, /<BaseSelect :model-value="settings\.page_size"/)
  assert.match(labelPrintSettingsSource, /class="ds-checkbox"/)
  assert.match(labelPrintSettingsSource, /:error="errors\.margin"/)

  assert.equal((backupsPageSource.match(/<DataTable aria-labelledby=/g) || []).length, 2)
  assert.equal((backupsPageSource.match(/role="region" aria-labelledby="\w+" tabindex="0"/g) || []).length, 2)
  assert.match(backupsPageSource, /usePoll\(30000, refresh\)/)
  assert.match(backupsPageSource, /only: \['monitor', 'canManage'\]/)
  assert.match(backupsPageSource, /onBefore: .*busy\.value.*decision\.value.*creating\.value/)
  assert.match(backupsPageSource, /onHttpException: interrupted/)
  assert.match(backupsPageSource, /onNetworkError: interrupted/)
  assert.match(backupsPageSource, /target\.reachable[\s\S]*!target\.amount[\s\S]*!target\.healthy/)
  assert.match(backupsPageSource, /v-if="canManage && monitor\.disks\.length"/)
  assert.match(backupsPageSource, /<BaseSelect id="backup-disk"[\s\S]*:model-value="monitor\.disk"[\s\S]*@update:model-value="selectDisk"/)
  assert.match(backupsPageSource, /route\('systembackups\.download', \{ disk: monitor\.disk, path: file\.path \}\)/)
  assert.match(backupsPageSource, /'Descarregar ' \+ file\.path/)
  assert.match(backupsPageSource, /'Eliminar ' \+ file\.path/)
  assert.match(backupsPageSource, /if \(!await ask\([\s\S]*form\.delete\(route\('systembackups\.destroy'/)
  assert.match(backupsPageSource, /form\.post\(route\('systembackups\.create'/)
  assert.match(backupsPageSource, /id: 'only-db'/)
  assert.match(backupsPageSource, /id: 'only-files'/)
  assert.match(backupsPageSource, /timeZone: laboratoryTimeZone/)
  assert.doesNotMatch(backupsPageSource, /gestlab\.general\.labels\.backups|setInterval|fetch\(|from-primary-950/)
  assert.doesNotMatch(backupsPageSource, /ModuleHero|commercialDocumentThemeClasses|setModalVisibility|axios|<svg|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|bg-white|bg-slate|border-slate|text-slate|shadow-sm|console\.log|alert\(|confirm\(/)
})

test('VAP label index shows each label as it prints, with shared components and translated copy', () => {
  assert.match(vapLabelsIndexSource, /<PageHeader/)
  assert.match(vapLabelsIndexSource, /<BaseInput/)
  assert.match(vapLabelsIndexSource, /<section class="pl-panel">/)
  assert.match(vapLabelsIndexSource, /<LabelPreview :label="label"/)
  assert.match(vapLabelsIndexSource, /<StateCells v-model="filters\.type" :items="typeOptions" label="Tipo de etiqueta"/)
  assert.match(vapLabelsIndexSource, /class="pl-selection" role="status"/)
  assert.match(vapLabelsIndexSource, /<LabelSheetPreview :entries="entries" :settings="settings"/)
  assert.match(vapLabelsIndexSource, /<confirm-dialog/)
  assert.match(vapLabelsIndexSource, /route\('vap_labels\.label-templates\.index'\)/)
  assert.doesNotMatch(vapLabelsIndexSource, /visibleGalleryLabels\.length/)
  assert.doesNotMatch(vapLabelsIndexSource, /confirm\(/)
  assert.doesNotMatch(vapLabelsIndexSource, /border-\[#ded3bf\]|bg-\[#fffdf7\]|text-\[#15231f\]/)
})

test('VAP label editor puts the label at the centre with shared form primitives', () => {
  assert.match(vapLabelsCreateSource, /<PageHeader/)
  assert.match(vapLabelsCreateSource, /<BaseInput/)
  assert.match(vapLabelsCreateSource, /<BaseSelect/)
  assert.match(vapLabelsCreateSource, /<BaseTextarea/)
  assert.match(vapLabelsCreateSource, /class="pl-panel/)
  assert.match(vapLabelsCreateSource, /vap_labels\.editor\.traceability_title/)
  assert.match(vapLabelsCreateSource, /const stageWidth = ref\(0\)/)
  assert.match(vapLabelsCreateSource, /<LabelPreview v-if="stageWidth" :label="form" :values="previewValues" :scale="stageScale"/)
  assert.match(vapLabelsCreateSource, /only: \['sourcePreview'\]/)
  assert.doesNotMatch(vapLabelsCreateSource, /<style scoped>/)
  assert.doesNotMatch(vapLabelsCreateSource, /border-\[#ded3bf\]|bg-\[#fffdf7\]|text-\[#15231f\]/)
})

test('VAP label show and print workflow use semantic surfaces and modal confirmations', () => {
  assert.match(vapLabelsShowSource, /<PageHeader/)
  assert.match(vapLabelsShowSource, /<LabelPreview v-if="stageWidth" :label="label"/)
  assert.match(vapLabelsShowSource, /<BaseInput/)
  assert.match(vapLabelsShowSource, /<BaseTextarea/)
  assert.match(vapLabelsShowSource, /<LabelPrintSettings/)
  assert.match(vapLabelsShowSource, /<confirm-dialog/)
  assert.match(vapLabelsShowSource, /class="pl-panel"/)
  assert.match(vapLabelsShowSource, /<LabelSheetPreview :entries="entries" :settings="settings"/)
  assert.match(vapLabelsShowSource, /const \{ print, processing, errors \} = useLabelPrinting\(\)/)
  assert.doesNotMatch(vapLabelsShowSource, /confirm\(/)
  assert.doesNotMatch(vapLabelsShowSource, /<style scoped>/)
  assert.doesNotMatch(vapLabelsShowSource, /border-\[#ded3bf\]|bg-\[#fffdf7\]|text-\[#15231f\]/)
})

test('Label Studio keeps lab assignment fixed and system presets read-only', () => {
  assert.match(vapLabelsCreateSource, /labsList\[0\]\?\.name/)
  assert.doesNotMatch(vapLabelsCreateSource, /v-model="form\.lab_id"/)
  assert.match(vapLabelTemplatesIndexSource, /Modelo do sistema/)
  assert.match(vapLabelTemplatesIndexSource, /v-if="!template\.is_system"/)
  assert.match(vapLabelTemplateFormSource, /onMounted\(\(\) =>/)
  assert.match(vapLabelTemplateFormSource, /labs\[0\]\?\.name/)
  assert.match(vapLabelTemplateFormSource, /role="status"/)
  assert.match(vapLabelTemplateFormSource, /role="alert"/)
  assert.match(vapLabelTemplateFormSource, /Tentar novamente/)
  assert.doesNotMatch(vapLabelTemplateFormSource, /v-model="selectedLab"/)
})

test('VAP label template index uses shared surfaces and safe destructive actions', () => {
  assert.match(vapLabelTemplatesIndexSource, /<PageHeader/)
  assert.match(vapLabelTemplatesIndexSource, /<BaseInput/)
  assert.match(vapLabelTemplatesIndexSource, /<BaseSelect/)
  assert.match(vapLabelTemplatesIndexSource, /<confirm-dialog/)
  assert.match(vapLabelTemplatesIndexSource, /<section class="pl-panel">/)
  assert.match(vapLabelTemplatesIndexSource, /<LabelPreview :label="templateLabel\(template\)"/)
  assert.match(vapLabelTemplatesIndexSource, /vap_labels\.templates\.usage_note/)
  assert.match(vapLabelTemplatesIndexSource, /router\.delete/)
  assert.doesNotMatch(vapLabelTemplatesIndexSource, /confirm\(/)
  assert.doesNotMatch(vapLabelTemplatesIndexSource, /<style scoped>/)
  assert.doesNotMatch(vapLabelTemplatesIndexSource, /border-\[#ded3bf\]|bg-\[#fffdf7\]|text-\[#15231f\]|bg-gradient-to-r/)

  assert.match(vapLabelTemplateFormSource, /const sections = \[/)
  assert.match(vapLabelTemplateFormSource, /aria-label="Etapas do modelo de etiqueta"/)
  assert.match(vapLabelTemplateFormSource, /<BaseInput/)
  assert.match(vapLabelTemplateFormSource, /<BaseSelect/)
  assert.match(vapLabelTemplateFormSource, /<BaseTextarea/)
  assert.match(vapLabelTemplateFormSource, /form\.post\(route\('vap_labels\.label-templates\.store'\)/)
  assert.match(vapLabelTemplateFormSource, /form\.put\(route\('vap_labels\.label-templates\.update'/)
  assert.doesNotMatch(vapLabelTemplateFormSource, /commercialDocumentThemeClasses|bg-gradient-to|confirm\(|alert\(/)
})

test('VAP proposal template library uses shared studio surfaces', () => {
  assert.match(vapProposalTemplatesIndexSource, /<ModuleHero/)
  assert.doesNotMatch(selectSource, /label \? 'mt-2'/)
  assert.match(vapProposalTemplatesIndexSource, /:aria-expanded="showFilters"/)
  assert.match(vapProposalTemplatesIndexSource, /<BaseInput/)
  assert.match(vapProposalTemplatesIndexSource, /<BaseSelect/)
  assert.match(vapProposalTemplatesIndexSource, /<confirm-dialog/)
  assert.match(vapProposalTemplatesIndexSource, /<Modal/)
  assert.match(vapProposalTemplatesIndexSource, /class="ds-command-surface/)
  assert.match(vapProposalTemplatesIndexSource, /class="ds-table-shell"/)
  assert.match(vapProposalTemplatesIndexSource, /vap_proposal_templates\.list\.summary/)
  const catalogue = readFileSync(new URL('../../resources/js/Components/proposal-template/catalogue.js', import.meta.url), 'utf8')
  assert.match(vapProposalTemplatesIndexSource, /getCategoryLabel\(template\.category\)/)
  assert.match(catalogue, /return trans\(translationKeys\[category\] \|\| translationKeys\.general\)/)
  assert.match(vapProposalTemplatesIndexSource, /useRecordArchive\(\{/)
  assert.match(vapProposalTemplatesIndexSource, /destroyUrl: \(\[id\]\) => route\('vap-proposals\.templates\.destroy', id\)/)
  assert.match(vapProposalTemplatesIndexSource, /archive\.submit\('delete', \[selected\.id\]\)/)
  assert.match(vapProposalTemplatesIndexSource, /acceptanceRate\(totals\.accepted, totals\.proposals\)/)
  assert.doesNotMatch(vapProposalTemplatesIndexSource, /usage_report|\.data\.reduce\(/)
  assert.doesNotMatch(vapProposalTemplatesIndexSource, /<style scoped>/)
  assert.doesNotMatch(vapProposalTemplatesIndexSource, /v-motion|\$refs|ConfirmationModal/)
  assert.doesNotMatch(vapProposalTemplatesIndexSource, /commercialDocumentThemeClasses|categories\.\$\{key\}|border-\[#|bg-\[#|text-\[#|bg-gradient-to-r/)
})

test('VAP proposal workspace uses the operational LIMS design system', () => {
  assert.match(vapProposalsIndexSource, /data-template="queue"/)
  assert.match(vapProposalsIndexSource, /<StateCells/)
  assert.match(vapProposalsIndexSource, /<DataTable/)
  assert.match(vapProposalsShowSource, /data-template="dossier"/)
  assert.match(vapProposalsShowSource, /<NextStepBar>/)
  assert.match(vapProposalsShowSource, /laboratoryDossier/)
  assert.match(vapProposalsShowSource, /props\.proposal\.unique_hash \? route\('vap-proposals\.public\.show'/)

  for (const source of [vapProposalsIndexSource, vapProposalsCreateSource, vapProposalsEditSource, proposalEditorSource, vapProposalsShowSource]) {
    assert.doesNotMatch(source, /commercialDocumentThemeClasses/)
  }

  for (const source of [vapProposalsIndexSource, vapProposalsShowSource]) {
    assert.doesNotMatch(source, /#143d37|#c79a43|#ded2bb|#fbfaf6|#f7f1e6|bg-\[radial-gradient|rounded-\[(?:2|3)\dpx\]/)
  }
})

test('VAP proposal template routes keep application chrome on semantic surfaces', () => {
  assert.match(vapProposalTemplatesShowSource, /class="ds-panel overflow-hidden"/)
  assert.match(vapProposalTemplatesShowSource, /gestlab\.general\.buttons\.copied/)
  assert.match(proposalTemplateStudioSource, /class="ds-panel overflow-clip"/)
  assert.match(proposalTemplateStudioSource, /\.proposal-sheet-tools\s*\{\s*position:\s*sticky;\s*top:\s*var\(--topbar-height\)/)
  assert.match(proposalTemplateStudioSource, /class="ds-button ds-button-primary"/)

  for (const source of [vapProposalTemplatesIndexSource, vapProposalTemplatesCreateSource, vapProposalTemplatesEditSource, vapProposalTemplatesShowSource]) {
    assert.doesNotMatch(source, /commercialDocumentThemeClasses/)
  }

  assert.doesNotMatch(vapProposalTemplatesShowSource, /#143d37|#c79a43|#ded2bb|#fbfaf6|#f7f1e6|bg-\[radial-gradient|rounded-\[(?:2|3)\dpx\]/)
  assert.doesNotMatch(proposalTemplateStudioSource, /class="overflow-hidden rounded-\[2rem\]|class="rounded-\[30px\] border border-\[#ded2bb\]/)
})

test('both proposal routes render the same semantic editor and preserve separate server actions', () => {
  for (const page of [vapProposalsCreateSource, vapProposalsEditSource]) {
    assert.match(page, /import ProposalEditor from '@\/Components\/documents\/ProposalEditor\.vue'/)
    assert.match(page, /<ProposalEditor v-bind="\$props" \/>/)
    assert.match(page, /defineProps\(\['proposalDate', 'templates', 'units', 'standards'/)
  }
  assert.match(vapProposalsCreateSource, /'customers', 'departments', 'selectedTemplateId'/)
  assert.match(vapProposalsEditSource, /'proposal', 'revision'/)
  for (const id of ['warehouses', 'lab-codes', 'matrixes', 'parameters', 'lab-code-parameters']) {
    assert.ok(proposalEditorSource.includes("'vap-proposals.options." + id + "'"))
  }
  assert.match(proposalEditorSource, /useCustomerSiteOptions\(form, 'customer_id', 'warehouse_id'/)
  assert.match(proposalEditorSource, /loadSelectOptions\(route\(source\), query, set/)
  assert.match(proposalEditorSource, /form\.transform\(proposalPayload\)/)
  assert.match(proposalEditorSource, /proposalPreview\(form\.items\)/)
  assert.match(proposalEditorSource, /form\.post\(route\('vap-proposals\.store'\)/)
  assert.match(proposalEditorSource, /form\.put\(route\('vap-proposals\.update', record\.id\)/)
  assert.match(proposalEditorSource, /v-model="form\.revision_reason"/)
  assert.match(proposalEditorSource, /vap_proposals\.form\.update_error/)
  assert.match(proposalEditorSource, /<DocumentPreview/)
  assert.match(proposalEditorSource, /class="ds-panel overflow-hidden"/)
  assert.match(proposalEditorSource, /data-template="form"/)
  assert.match(proposalEditorSource, /<PageHeader/)
  assert.match(proposalEditorSource, /<NextStepBar>/)
  assert.doesNotMatch(proposalEditorSource, /saveDraft|quickItems|nextProposalNo \}\}/)
  assert.match(proposalEditorSource, /class="ds-field"/)
  assert.match(proposalEditorSource, /class="ds-checkbox"/)
  assert.match(proposalEditorSource, /class="ds-table-action/)
  assert.match(proposalEditorSource, /vap_proposals\.form\.save_error/)
  assert.match(proposalEditorSource, /import \{ trans \} from 'laravel-vue-i18n'/)
  assert.doesNotMatch(proposalEditorSource, /proposal-editor-shell|<style scoped>|v-motion/)
  assert.doesNotMatch(proposalEditorSource, /border-\[#|bg-\[#|text-\[#|focus:ring-\[#|focus:border-\[#|bg-gradient-to-r/)
  assert.doesNotMatch(proposalEditorSource, /Resposta inválida|Não foi possível|Cópia|Clique novamente|A proposta deve|Preencha os campos/)
})

test('commercial document indexes use shared hero surfaces and localized copy', () => {
  const commercialIndexes = [
    invoicesIndexSource,
    quotesIndexSource,
    creditNotesIndexSource,
    receiptsIndexSource,
  ]

  for (const source of commercialIndexes) {
    assert.match(source, /<ModuleHero/)
    assert.match(source, /<div class="pl-page space-y-6" :class="commercialDocumentThemeClasses">/)
    assert.match(source, /<records-table/)
    // Plano: the header carries no stat strip.
    assert.doesNotMatch(source, /commercial_documents\.(records|flow)/)
    assert.doesNotMatch(source, /bg-\[radial-gradient|bg-gradient-to-r|border-slate|bg-slate|text-slate/)
    assert.doesNotMatch(source, />Comercial<|>Tesouraria<|>Registos<|>Fluxo<|>Facturação<|>Propostas<|>Crédito<|>Cobrança</)
    assert.doesNotMatch(source, /<br>/)
  }

  const payment = readFileSync(new URL('../../resources/js/Components/documents/InvoicePaymentDialog.vue', import.meta.url), 'utf8')
  assert.match(invoicesIndexSource, /<InvoicePaymentDialog v-if="paymentRecord"/)
  assert.match(payment, /Components\/combobox\.vue/)
  assert.match(payment, /<Combobox [^>]*title-label="Forma de pagamento"/)
  assert.match(invoicesIndexSource, /class="ds-table-action"/)
  assert.match(invoicesIndexSource, /const invoiceFilterOptions =/)
  assert.match(invoicesIndexSource, /id: 'unpaid'/)
  assert.match(invoicesIndexSource, /id: 'paid'/)
  assert.match(invoicesIndexSource, /:filter-options="invoiceFilterOptions"/)
  assert.match(recordsTableSource, /filterOptions:/)
  assert.match(recordsTableSource, /:model-value="query\.filter"/)
  assert.match(quotesIndexSource, /class="ds-table-action"/)
})

test('commercial document create screens use the compact LIMS form language', () => {
  assert.match(invoicesCreateSource, /<CommercialDocumentForm invoice :categories="categories"/)
  assert.match(quotesCreateSource, /<CommercialDocumentForm :copy="copy"/)
  const sharedForm = readFileSync(new URL('../../resources/js/Components/documents/CommercialDocumentForm.vue', import.meta.url), 'utf8')
  const picker = readFileSync('resources/js/Components/documents/OpenInvoicePicker.vue', 'utf8')
  const commercialCreateScreens = [
    sharedForm,
    creditNotesCreateSource,
    receiptsCreateSource,
  ]

  for (const source of commercialCreateScreens) {
    assert.match(source, /class="pl-page commercial-document-page commercial-document-create space-y-5"/)
    if (source === sharedForm) assert.match(source, /<PageHeader :trail=.*route\(section \+ '\.index'\).+:title="title"/)
    else assert.match(source, /<PageHeader :trail="\[\{ title: '[^']+', url: route\('\w+\.index'\) \}, \{ title: 'Novo documento' \}\]"/)
    assert.match(source, /class="ds-panel commercial-document-section/)
    if (source === sharedForm) {
      assert.match(source, /<aside [^>]+aria-labelledby="amount-heading"/)
      assert.match(source, /<button type="submit"[^>]+:disabled="!!missing \|\| busy \|\| \(saved && !form.isDirty\)"/)
    } else if (source === receiptsCreateSource) {
      assert.match(source, /<aside [^>]+aria-labelledby="receipt-summary"/)
      assert.match(source, /<button type="submit"[^>]+:disabled="!!missing \|\| form.processing"/)
      assert.match(source, /receiptPreview\(form.items\)/)
      assert.match(picker, /:load-options="loadInvoices"/)
      assert.match(source, /receiptPayload/)
      assert.doesNotMatch(source, /getInvoiceData|parseFloat|toFixed|form.put\(/)
    } else {
      assert.match(source, /<aside [^>]+aria-labelledby="credit-summary"/)
      assert.match(source, /<button type="submit"[^>]+:disabled="!!missing \|\| form.processing"/)
      assert.match(source, /creditPreview\(invoice.value, form\)/)
      assert.match(source, /creditPayload/)
      assert.match(source, /invoice.can_cancel/)
      assert.doesNotMatch(source, /getInvoiceData|parseFloat|toFixed|form.put\(/)
    }
    assert.match(source, /class="ds-field/)
    assert.match(source, /class="ds-button ds-button-primary/)
    if (source === sharedForm) assert.match(source, /useCommercialDocumentOptions/)
    else {
      assert.match(source, /<OpenInvoicePicker .*:form="form"/)
      assert.match(picker, /useCustomerSiteOptions\(form\)/)
      assert.match(picker, /'receipts.create' : 'creditnotes.create'/)
    }
    // Options come from the shared loader; only approved quote lines are prepared from source results.
    assert.doesNotMatch(source, /results\.map\((?!prepareQuoteLine\))/)
    assert.doesNotMatch(source, /bg-white rounded-xl shadow-sm|rounded-2xl|space-y-8/)
  }

  assert.match(commercialDocumentSurfaceSource, /background: var\(--ds-panel-raised\)/)
  assert.match(commercialDocumentSurfaceSource, /border-radius: 0;/)
  assert.doesNotMatch(commercialDocumentSurfaceSource, /transition-property:[^;]*\bcolor\b/)
  assert.doesNotMatch(commercialDocumentSurfaceSource, /border-radius: 0\.\d/)
  assert.doesNotMatch(commercialDocumentSurfaceSource, /#fffdf7|#ded3bf|0 18px 55px|border-radius: 1rem/)
  assert.match(commercialDocumentOptionsSource, /Array\.isArray\(payload\?\.data\)/)
  assert.match(commercialDocumentOptionsSource, /Array\.isArray\(payload\?\.items\)/)
})

test('commercial document edit screens avoid legacy motion and native field styling', () => {
  const financialObservationSource = readFileSync(new URL('../../resources/js/Components/documents/FinancialObservationForm.vue', import.meta.url), 'utf8')
  const quoteEditor = readFileSync(new URL('../../resources/js/Components/documents/CommercialDocumentForm.vue', import.meta.url), 'utf8')
  assert.match(quotesEditSource, /<CommercialDocumentForm v-else :key="record.id" :record="record"/)
  assert.doesNotMatch(quotesEditSource, /fetch|useForm|v-model/)
  const commercialEditScreens = [
    quoteEditor,
    financialObservationSource,
  ]

  for (const source of [invoicesEditSource, creditNotesEditSource, receiptsEditSource]) {
    assert.match(source, /<FinancialObservationForm/)
    assert.doesNotMatch(source, /v-model|items|total|customer_id/)
  }

  for (const source of commercialEditScreens) {
    assert.match(source, /class="ds-field/)
    assert.match(source, /class="ds-field-label"|<BaseInput [^>]+label=/)
    assert.match(source, /class="ds-button ds-button-primary/)
    assert.doesNotMatch(source, /v-motion|focus:ring-ft-orange|focus:border-ft-orange|focus:border-indigo|focus:ring-orange|focus:ring-blue/)
    assert.doesNotMatch(source, /Registrar Item|>Registrar<|observações sobre o artigo|Itens associados à factura:/)
    assert.doesNotMatch(source, /class="block w-full rounded-md border-0 py-1\.5|class="block w-full border-0/)
  }
  assert.match(quoteEditor, /<PageHeader/)
  assert.match(quoteEditor, /:aria-label="'Remover artigo '/)
  assert.match(quoteEditor, /Adicionar artigo/)
  assert.match(quoteEditor, /:aria-label="'Corrigir metadados do artigo '/)
})

test('quality certificate release workflow uses controlled dossier surfaces', () => {
  const certificateWorkflowSources = [
    qualityCertificatesIndexSource,
    qualityCertificatesShowSource,
    qualityCertificatesEditSource,
    validationModalSource,
  ]

  for (const source of certificateWorkflowSources) {
    assert.match(source, /pl-|<PageHeader|<StateCells/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open/)
  }

  // The queue: state cells, bounded search, archive behind a confirmation with real verbs.
  assert.match(qualityCertificatesIndexSource, /<PageHeader/)
  assert.match(qualityCertificatesIndexSource, /<StateCells/)
  assert.match(qualityCertificatesIndexSource, /v-else-if="certificate.withdrawn"/)
  assert.match(qualityCertificatesShowSource, /v-if="!release.withdrawn"/)
  assert.equal(qualityCertificatesShowSource.match(/v-if="pdfUrl" :href="pdfUrl"/g)?.length, 2)
  assert.match(qualityCertificatesIndexSource, /<confirm-dialog/)
  assert.match(qualityCertificatesIndexSource, /method: restoring \? "patch" : "delete"/)
  assert.doesNotMatch(qualityCertificatesIndexSource, /qualitycertificates\.create/)

  // The dossier shows the same release rule the validation enforces.
  assert.match(qualityCertificatesShowSource, /data-template="dossier"/)
  assert.match(qualityCertificatesShowSource, /release: \{ type: Object/)
  assert.match(qualityCertificatesShowSource, /<NextStepBar>/)
  assert.match(qualityCertificatesShowSource, /route\(['"]qualitycertificates\.getApprove['"]/)
  assert.match(qualityCertificatesShowSource, /route\(['"]qualitycertificates\.iso-revisions\.index['"]/)
  assert.match(qualityCertificatesShowSource, /hasPermission\('edit_quality_certificates'\)/)
  assert.match(qualityCertificatesShowSource, /validated_on_behalf_of_user/)

  // Identity is fixed; only the observation is edited, until validation.
  assert.match(qualityCertificatesEditSource, /data-template="form"/)
  assert.match(qualityCertificatesEditSource, /useForm\(\{ obs:/)
  assert.match(qualityCertificatesEditSource, /form\.put\(/)
  assert.doesNotMatch(qualityCertificatesEditSource, /customer_id|warehouse_id|cl_id/)

  // Signing shows every result with who inserted, verified and approved it, and
  // signing on behalf of an absent validator stays available.
  assert.match(validationModalSource, /results: \{ type: Array/)
  assert.match(validationModalSource, /\['inserted', 'verified', 'approved'\]/)
  assert.match(validationModalSource, /role="switch"/)
  assert.match(validationModalSource, /approve_on_behalf_of/)
  assert.match(validationModalSource, /signed_by_user_id/)
  assert.match(validationModalSource, /form\.signed_by_user_id = \$event\?\.value \?\? null/)
  assert.match(validationModalSource, /:options="validators"/)
  assert.doesNotMatch(validationModalSource, /users\/getUser|formatDate\(/)
  assert.match(validationModalSource, /<DialogTitle as="h2"/)
  assert.match(validationModalSource, /release\.blocking_reason/)
  assert.match(validationModalSource, /v-if="validated" :href="route\('qualitycertificates\.iso-revisions.index'/)
  assert.match(validationModalSource, /v-if="ready"\s+type="submit"/)
  assert.match(validationModalSource, /:disabled="form\.processing \|\| !ready/)
})

test('quality certificate ISO revision workflow uses controlled audit surfaces', () => {
  const revisionPageSources = [
    isoRevisionIndexSource,
    isoRevisionCreateSource,
    isoRevisionShowSource,
    isoRevisionCompareSource,
    isoRevisionAuditTrailSource,
  ]
  const revisionWorkflowSources = [
    ...revisionPageSources,
    isoRevisionRestoreModalSource,
  ]

  for (const source of revisionPageSources) {
    assert.match(source, /<div class="pl-page space-y-6">/)
  }

  for (const source of revisionWorkflowSources) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open/)
  }


  assert.match(isoRevisionIndexSource, /const activeRevision = computed/)
  assert.equal(isoRevisionIndexSource.match(/v-model="selectedRevisions"/g)?.length, 1)
  assert.equal(isoRevisionIndexSource.match(/:disabled="selectedRevisions.length >= 2 && !selectedRevisions.includes\(revision.id\)"/g)?.length, 1)
  assert.doesNotMatch(isoRevisionIndexSource, /pointer-events-none|toggleRevision/)
  assert.match(isoRevisionCreateSource, /<label :for="'include-field-' \+ field.name"/)
  assert.match(isoRevisionCreateSource, /<CheckboxInput\s+:id="'include-field-' \+ field.name"/)
  assert.equal(isoRevisionCreateSource.match(/:aria-label="'Novo valor de ' \+ field.label"/g)?.length, 1)
  assert.match(isoRevisionIndexSource, /const revisionMetrics = computed/)
  assert.match(isoRevisionIndexSource, /RestoreRevisionModal/)
  assert.match(isoRevisionIndexSource, /qualitycertificates\.iso-revisions\.compare-two/)

  assert.match(isoRevisionCreateSource, /const fieldDefinitions = \[/)
  assert.match(isoRevisionCreateSource, /const workflowSteps = computed/)
  assert.match(isoRevisionCreateSource, /qualitycertificates\.iso-revisions\.store/)

  assert.match(isoRevisionShowSource, /const snapshotTabs = computed/)
  assert.match(isoRevisionShowSource, /const activeObjectEntries = computed/)
  assert.match(isoRevisionShowSource, /RestoreRevisionModal/)

  assert.match(isoRevisionCompareSource, /const differenceGroups = computed/)
  assert.match(isoRevisionCompareSource, /const flattenedDifferences = computed/)
  assert.match(isoRevisionCompareSource, /iso-revisions\.export-comparison/)

  assert.match(isoRevisionAuditTrailSource, /form\.transform[\s\S]*\.get\(url/)
  assert.match(isoRevisionAuditTrailSource, /v-for="log in logs.data"/)
  for (const source of [isoRevisionAuditTrailSource, isoRevisionIndexSource]) {
    assert.doesNotMatch(source, /complianceRate|compliance_rate|Conformidade documental/)
    assert.match(source, /:current_page="(logs|revisions)\.current_page"/)
  }
  for (const source of [isoRevisionRestoreModalSource, isoRevisionCreateSource]) {
    assert.match(source, /approved_by_id: actor.id/)
    assert.match(source, /\.\.\.props.revisionAccess/)
    assert.doesNotMatch(source, /v-model="form\.approved_by_id"|validated_by:/)
  }
  for (const path of ['ISORevisionManager', 'Partials/ComparisonModal', 'Partials/CreateRevisionModal']) {
    assert.equal(existsSync(new URL('../../resources/js/Pages/QualityCertificates/ISORevisions/' + path + '.vue', import.meta.url)), false)
  }
  assert.match(isoRevisionAuditTrailSource, /const auditMetrics = computed/)
  assert.match(isoRevisionAuditTrailSource, /<Pagination[^>]+:links="logs\.links"/)

  assert.match(isoRevisionRestoreModalSource, /const restorableFields/)
  assert.match(isoRevisionRestoreModalSource, /value="CORRECTION"/)
  assert.match(isoRevisionRestoreModalSource, /value="REGULATORY"/)
  assert.match(isoRevisionRestoreModalSource, /change_category: form\.change_category/)
  assert.match(isoRevisionRestoreModalSource, /approval_data: approvalData/)
})

test('validation and process progress components follow the shared contract', () => {
  assert.match(validationSignatureSource, /class="ds-panel overflow-hidden"/)
  assert.match(validationSignatureSource, /gestlab\.general\.labels\.signature\.empty_error/)
  assert.match(validationSignatureSource, /class="ds-button ds-button-primary"/)
  assert.doesNotMatch(validationSignatureSource, /console\.log|alert\(/)
  assert.doesNotMatch(validationSignatureSource, /bg-white sm:rounded-lg/)

  assert.match(validationModalSource, /form\s*\.transform\(\(data\) => \(\{[\s\S]*\.post\(props\.url/)
  assert.match(validationModalSource, /<DocumentValidationSignature/)
  assert.doesNotMatch(validationModalSource, /Por favor, assine digitalmente/)
  assert.doesNotMatch(validationModalSource, /bg-gradient-to-r/)

  assert.match(progressTrackerSource, /class="ds-panel"/)
  assert.match(progressTrackerSource, /gestlab\.general\.navigation\.progress/)
  assert.doesNotMatch(progressTrackerSource, /border-\[#ded3bf\]/)
})

test('authentication keeps the login action above marketing content on mobile', () => {
  assert.match(staffLoginSource, /<AuthExperienceShell/)
  assert.match(authExperienceShellSource, /label: 'Portal do cliente', route: 'portal\.login'[\s\S]*label: 'Área interna', route: 'login'/)
  assert.match(authExperienceShellSource, /:aria-current="area\.mode === mode/)
  assert.match(staffLoginSource, /brandLoginHeadline/)
  assert.match(staffLoginSource, /<LoginForm :status="status"/)
  assert.match(staffLoginSource, /route\('auth.redirect', provider.service\)/)
  assert.doesNotMatch(staffLoginSource, /<style scoped>|rounded-\[2rem\]/)
  assert.match(portalLoginSource, /<AuthExperienceShell/)
  assert.match(portalLoginSource, /mode="portal"/)
  assert.match(portalLoginSource, /<LoginForm portal :status="status"/)
  assert.match(portalLoginSource, /Portal do cliente/)
  assert.match(loginFormSource, /class="space-y-5"/)
  assert.match(loginFormSource, /class="ds-field"/)
  assert.match(loginFormSource, /ds-button ds-button-primary/)
  assert.match(loginFormSource, /startAuthentication/)
  assert.match(loginFormSource, /route\('passkeys\.login'\)/)
  assert.match(loginFormSource, /route\('login\.store'\)/)
  assert.match(loginFormSource, /passkeyResponse.value = JSON.stringify\(assertion\)\s*await nextTick\(\)\s*passkeyLoginForm.value\?\.submit/)
  assert.match(loginFormSource, /role="alert"/)
  for (const source of [staffLoginSource, portalLoginSource, loginFormSource, authExperienceShellSource]) {
    assert.doesNotMatch(source, legacyWarmPalettePattern)
    assert.doesNotMatch(source, /gestlab\.pages\.portal_login|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|bg-slate|border-slate|text-slate|shadow-sm/)
  }
  assert.match(authExperienceShellSource, /class="auth-canvas min-h-dvh"/)
  assert.match(authExperienceShellSource, /<section class="auth-form"[\s\S]*<slot \/>[\s\S]*<aside class="auth-visual"/)
  assert.match(authExperienceShellSource, /branding\.value\.portal_enabled === false/)
  assert.match(authExperienceShellSource, /class="auth-title" id="auth-title"/)
  assert.match(authExperienceShellSource, /:aria-label="brandLabName \+ ' · Página inicial'"/)
  assert.doesNotMatch(authExperienceShellSource, /buildBrandingCssVariables|motion\.li|RevealGroup|radial-gradient/)
})

test('portal and dashboard shortcuts share the LIMS product surfaces', () => {
  assert.match(portalLayoutSource, /class="ds-floating-panel/)
  assert.match(portalLayoutSource, /class="ds-sidebar-panel/)
  assert.match(portalLayoutSource, /class="ds-button ds-button-secondary/)
  assert.doesNotMatch(portalLayoutSource, legacyWarmPalettePattern)

  assert.match(quickStatsSource, /class="mt-4 grid overflow-hidden rounded-lg border/)
  assert.match(quickStatsSource, /bg-cyan-600/)
  assert.match(quickStatsSource, /bg-amber-500/)
  assert.doesNotMatch(quickStatsSource, /ds-card|hover:-translate-y/)
  assert.doesNotMatch(quickStatsSource, legacyWarmPalettePattern)

  assert.match(quickMenuSource, /class="grid overflow-hidden rounded-lg border-l border-t/)
  assert.match(quickMenuSource, /class="ds-button ds-button-secondary/)
  assert.match(quickMenuSource, /ChevronRightIcon/)
  assert.doesNotMatch(quickMenuSource, /ds-card|<svg|hover:-translate-y/)
  assert.doesNotMatch(quickMenuSource, legacyWarmPalettePattern)
})

test('laboratory workbench shows only the active laboratory operation', () => {
  assert.match(workbenchSource, /<h1 id="today-title" class="pl-d1">Hoje<\/h1>/)
  assert.match(workbenchSource, /<strong>\{\{ lab\.name \}\}/)
  assert.match(workbenchSource, /Na sua bancada/)
  assert.match(workbenchSource, /Encontrar materiais na rede/)
  assert.match(workbenchSource, /<PendingLaboratory v-if="!lab"/)
  assert.match(readFileSync(new URL('../../resources/js/Components/PendingLaboratory.vue', import.meta.url), 'utf8'), /nenhum dado de outros laboratórios é mostrado/)
  assert.match(layoutSource, /route\('analytics\.board'\), show: Boolean\(activeLab\.value\)/)
  assert.doesNotMatch(workbenchSource, /dashboard\.export|Recebível em aberto|Fornecedores sob observação/)
})

test('shared customer dossier labels laboratory data without implying unavailable finance is zero', () => {
  assert.match(customersShowSource, /Identidade e locais partilhados; execução visível apenas para o laboratório activo/)
  assert.match(customersShowSource, /Consulte facturas, pedidos do portal e outros documentos nas respectivas áreas, de acordo com as suas permissões/)
  assert.doesNotMatch(customersShowSource, /Saldo em aberto|Sem facturas em aberto|Sem pedidos recentes/)
})

test('laboratory metrics use a period-filtered throughput control surface', () => {
  assert.match(metricsIndexSource, /<PageHeader title="Indicadores laboratoriais"/)
  assert.match(metricsIndexSource, /class="ds-panel overflow-hidden"/)
  assert.match(metricsIndexSource, /<DateRangePicker v-model="query.date"/)
  const dateRange = readFileSync(new URL('../../resources/js/Components/base/DateRangePicker.vue', import.meta.url), 'utf8')
  assert.match(dateRange, /:max="modelValue\?\.end"/)
  assert.match(dateRange, /:min="modelValue\?\.start"/)
  assert.match(metricsIndexSource, /route\('metrics\.index'\)/)
  assert.match(metricsIndexSource, /route\('analysis\.index'\)/)
  assert.match(metricsIndexSource, /const completionRate = computed/)
  assert.match(metricsIndexSource, /formatCurrency\(total_invoice_amount\)/)
  assert.match(readFileSync(new URL('../../resources/js/Utils/presentation.mjs', import.meta.url), 'utf8'), /currency: 'AOA'/)
  assert.match(metricsIndexSource, /v-if="total_invoice_amount != null"/)
  assert.match(metricsIndexSource, /formatQuantity\(measured_records\)/)
  assert.match(metricsIndexSource, /v-if="hasPermission\('view_analysis'\)"/)
  assert.match(metricsIndexSource, /@click="query.date = monthRange\(item.month\)"/)
  assert.match(metricsIndexSource, /Últimos 30 dias/)
  assert.match(metricsIndexSource, /label: 'Canceladas'/)
  assert.match(readFileSync(new URL('../../resources/js/Pages/Analytics/Board.vue', import.meta.url), 'utf8'), /v-if="datasetByKey.samples" :href="route\('metrics.index'\)"/)
  assert.match(metricsIndexSource, /Math\.max\(0, total\.value - finalized\.value - pending\.value\)/)
  assert.doesNotMatch(metricsIndexSource, /commercialDocumentThemeClasses|ModuleHero|ModuleCard|href="#"|<svg|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|bg-blue-900|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(sm|lg|xl|2xl)|v-motion|<style|console\.log|alert\(|confirm\(/)
})

test('system activity uses a filterable audit register and controlled evidence dialog', () => {
  assert.match(systemActivitySource, /Registo de actividade/)
  assert.match(systemActivitySource, /class="ds-table-shell"/)
  assert.match(systemActivitySource, /class="ds-command-surface/)
  assert.match(systemActivitySource, /Trilho de auditoria/)
  assert.match(systemActivitySource, /Propriedades registadas/)
  assert.match(systemActivitySource, /type="date"/)
  assert.match(systemActivitySource, /fetch\(route\("systemactivity\.show"/)
  assert.doesNotMatch(systemActivitySource, /axios|console\.log|alert\(|confirm\(|commercialDocumentThemeClasses|class="card|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[/)
})

test('customer portal overview and document libraries use compact traceable application UI', () => {
  for (const source of [
    portalDashboardSource,
    portalServicesSource,
    portalProfileSource,
    portalDocumentLibrarySource,
    portalCollectionsSource,
    portalFaqsSource,
    portalRequestsSource,
    portalRequestFormSource,
    portalSecuritySource,
    passkeyManagementSource,
  ]) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open/)
  }

  for (const source of [portalInvoicesSource, portalReceiptsSource, portalCreditNotesSource, portalQuotesSource, portalContractGuidesSource, portalQualityCertificatesSource]) {
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open/)
  }

  assert.match(portalDashboardSource, /const metricCards = computed/)
  assert.match(portalDashboardSource, /Pedidos recentes/)
  assert.match(portalDashboardSource, /Documentos da conta/)
  assert.match(portalServicesSource, /:is="icons\[service\.icon\]"/)
  for (const source of [portalDashboardSource, portalServicesSource]) {
    assert.match(source, /route\('portal\.requests\.index', \{ service: service\.type, new: 1 \}\)/)
    assert.doesNotMatch(source, /title: service\.title/)
  }
  assert.match(portalServicesSource, /aria-label="Escolher serviço"/)
  assert.match(portalServicesSource, /Histórico de pedidos/)
  assert.doesNotMatch(portalRequestsSource, /request_type: props\.query\?\.request_type \|\| props\.prefill/)
  assert.match(portalRequestsSource, /service_catalog\.find\(service => service\.type === type\)\?\.label/)
  assert.match(appCss, /@layer base \{\s+\.dark :where\(\.text-gray-900[\s\S]*color: var\(--pl-fg\) !important/)
  assert.match(appCss, /text-blue-900[\s\S]*color: var\(--pl-accent-text\) !important/)
  assert.match(portalProfileSource, /Contacto e local/)
  assert.match(portalCollectionsSource, /const metrics = computed/)
  assert.match(portalCollectionsSource, /trackingClass/)
  assert.match(portalCollectionsSource, /portal\.collections\.export/)
  assert.match(portalCollectionsSource, /<Pagination/)
  assert.match(portalFaqsSource, /<Disclosure/)
  assert.match(portalFaqsSource, /function applyFilters/)
  assert.doesNotMatch(portalFaqsSource, /markAsHelpful|markAsUnhelpful|shareQuestion|href="#"/)

  assert.match(portalRequestsSource, /<SlideOver/)
  assert.match(portalRequestsSource, /<PortalRequestForm/)
  assert.match(portalRequestsSource, /function submitRequest/)
  assert.match(portalRequestsSource, /portal\.request\.export/)
  assert.match(portalRequestsSource, /<Pagination/)
  assert.match(portalRequestFormSource, /function importBatchSamples/)
  assert.match(portalRequestFormSource, /<AnalysisSelection v-if="analysis && !compactSelection"/)
  const analysisSelection = readFileSync(new URL('../../resources/js/Components/portal/AnalysisSelection.vue', import.meta.url), 'utf8')
  assert.match(analysisSelection, /form\.details\.requested_profiles/)
  assert.match(portalRequestFormSource, /form\.details\.collection_location/)
  assert.match(portalRequestFormSource, /sample\.packaging/)
  assert.match(portalRequestFormSource, /sample\.notes/)

  assert.match(portalSecuritySource, /<PasskeyManagementForm/)
  assert.match(portalSecuritySource, /async function requestPasswordConfirmation/)
  assert.match(portalSecuritySource, /async function loadTwoFactorDetails/)
  assert.match(portalSecuritySource, /fetch\(route\(routeName\)/)
  assert.match(portalSecuritySource, /portal\.two-factor\.qr-code/)
  assert.match(portalSecuritySource, /portal\.other-browser-sessions\.destroy/)
  // Confirming a password must keep the person on this page, or the action that asked for it is lost.
  assert.match(portalSecuritySource, /passwordConfirmationForm = useHttp\(\{ password: '' \}\)/)
  assert.match(portalSecuritySource, /errorBag: 'confirmTwoFactorAuthentication'/)
  assert.match(passkeyManagementSource, /startRegistration/)
  assert.match(passkeyManagementSource, /ds-button ds-button-primary/)
  assert.match(passkeyManagementSource, /fetch\(route\(props\.routes\.registrationOptions\)/)
  assert.match(passkeyManagementSource, /FingerPrintIcon/)

  assert.match(portalDocumentLibrarySource, /const documents = computed/)
  assert.match(portalDocumentLibrarySource, /function submitSearch/)
  assert.match(portalDocumentLibrarySource, /<Pagination/)
  assert.match(portalDocumentLibrarySource, /target="_blank" rel="noopener"/)
  assert.match(portalDocumentLibrarySource, /portal\.requests\.index/)
  assert.doesNotMatch(portalDocumentLibrarySource, /navigator\.clipboard|createElement\(|setAttribute\('download'/)

  assert.match(portalInvoicesSource, /download-route="portal\.invoices\.getInvoicePDF"/)
  assert.match(portalReceiptsSource, /download-route="portal\.receipts\.getReceiptPDF"/)
  assert.match(portalCreditNotesSource, /download-route="portal\.creditnotes\.getCreditNotePDF"/)
  assert.match(portalQuotesSource, /download-route="portal\.quotes\.getQuotePDF"/)
  assert.match(portalContractGuidesSource, /download-route="portal\.contractguides\.getContractGuidePDF"/)
  assert.match(portalQualityCertificatesSource, /download-route="portal\.qualitycertificates\.getQualityCertificatePDF"/)
})

test('maintenance dashboard uses Tailkit-style operational surfaces', () => {
  assert.match(vapMaintenanceDashboardSource, /<PageHeader title="Gestão de manutenção e calibração"/)
  assert.match(vapMaintenanceDashboardSource, /class="ds-command-surface p-4"/)
  assert.match(vapMaintenanceDashboardSource, /class="ds-table-shell"/)
  assert.match(vapMaintenanceDashboardSource, /class="ds-table-summary px-5 py-4"/)
  assert.match(vapMaintenanceDashboardSource, /class="ds-field"/)
  assert.match(vapMaintenanceDashboardSource, /class="ds-button ds-button-primary"/)
  assert.match(vapMaintenanceDashboardSource, /const filterState = reactive/)
  assert.match(vapMaintenanceDashboardSource, /fetch\(url\.toString\(\)/)
  assert.match(vapMaintenanceDashboardSource, /useFileDownload/)
  assert.match(vapMaintenanceDashboardSource, /download\(route\('vap-maintenance\.report\.generate', \{\s*\.\.\.filterState,/)
  assert.doesNotMatch(vapMaintenanceDashboardSource, /filters: JSON.stringify/)
  assert.doesNotMatch(vapMaintenanceDashboardSource, /axios/)
  assert.doesNotMatch(vapMaintenanceDashboardSource, /bg-gradient-to|rounded-3xl|rounded-2xl|from-blue-900|from-red-600|from-orange-600|from-green-600/)
})

test('maintenance task index uses dense LIMS operational surfaces', () => {
  assert.match(vapMaintenanceTasksIndexSource, /<PageHeader title="Tarefas de manutenção"/)
  assert.match(vapMaintenanceTasksIndexSource, /class="ds-command-surface p-4"/)
  assert.match(vapMaintenanceTasksIndexSource, /class="ds-command-toolbar px-5 py-4"/)
  assert.match(vapMaintenanceTasksIndexSource, /class="ds-table-shell"/)
  assert.match(vapMaintenanceTasksIndexSource, /class="ds-table-summary px-5 py-4"/)
  assert.match(vapMaintenanceTasksIndexSource, /class="ds-field"/)
  assert.match(vapMaintenanceTasksIndexSource, /class="ds-checkbox/)
  assert.match(vapMaintenanceTasksIndexSource, /class="ds-button ds-button-primary"/)
  assert.match(vapMaintenanceTasksIndexSource, /const taskItems = computed/)
  assert.match(vapMaintenanceTasksIndexSource, /const statsCards = computed/)
  assert.match(vapMaintenanceTasksIndexSource, /const hasActiveFilters = computed/)
  assert.doesNotMatch(vapMaintenanceTasksIndexSource, /bg-gradient-to|rounded-3xl|rounded-2xl|from-blue-900|from-gray-50|to-gray-100|border-gray-300|focus:ring-blue|focus:border-blue|shadow-sm/)
})

test('maintenance category library uses compact LIMS management surfaces', () => {
  assert.match(vapMaintenanceCategoriesSource, /<PageHeader title="Categorias de manutenção"/)
  assert.match(vapMaintenanceCategoriesSource, /class="ds-command-surface p-5/)
  assert.match(vapMaintenanceCategoriesSource, /class="ds-card flex min-h-full/)
  assert.match(vapMaintenanceCategoriesSource, /can.archive && !category.is_preset && !category.deleted/)
  assert.match(vapMaintenanceCategoriesSource, /class="ds-empty-state/)
  assert.match(vapMaintenanceCategoriesSource, /class="ds-table-summary flex/)
  assert.match(vapMaintenanceCategoriesSource, /class="ds-field/)
  assert.match(vapMaintenanceCategoriesSource, /class="ds-button ds-button-primary/)
  assert.match(vapMaintenanceCategoriesSource, /class="ds-table-action/)
  assert.match(vapMaintenanceCategoriesSource, /const categoryItems = computed/)
  assert.match(vapMaintenanceCategoriesSource, /const statsCards = computed/)
  assert.doesNotMatch(vapMaintenanceCategoriesSource, /bg-gradient-to|rounded-3xl|rounded-2xl|from-blue-900|from-gray-50|to-gray-100|border-gray-300|focus:ring-blue|focus:border-blue|shadow-sm/)
})

test('maintenance task create and show screens use operational form/detail surfaces', () => {
  assert.match(vapMaintenanceTasksCreateSource, /<PageHeader :trail="\[\{ title: 'Manutenção', url: route\('vap-maintenance\.tasks'\) \}, \{ title: task \? 'Editar tarefa de manutenção' : 'Nova tarefa de manutenção' \}\]"/)
  assert.match(vapMaintenanceTasksCreateSource, /class="ds-card overflow-hidden"/)
  assert.match(vapMaintenanceTasksCreateSource, /class="ds-command-surface p-5"/)
  assert.match(vapMaintenanceTasksCreateSource, /class="ds-checkbox"/)
  assert.match(vapMaintenanceTasksCreateSource, /const fieldClass = \(field\) =>/)
  assert.match(vapMaintenanceTasksCreateSource, /useForm\(/)

  assert.match(vapMaintenanceTasksShowSource, /<PageHeader :trail="\[\{ title: 'Manutenção', url: route\('vap-maintenance\.tasks'\) \}, \{ title: task\.maintenance_task_no \|\| 'Tarefa' \}\]"/)
  assert.match(vapMaintenanceTasksShowSource, /class="ds-command-surface p-5"/)
  assert.match(vapMaintenanceTasksShowSource, /class="ds-table-shell"/)
  assert.match(vapMaintenanceTasksShowSource, /class="ds-table-summary px-5 py-4"/)
  assert.match(vapMaintenanceTasksShowSource, /class="ds-field/)
  assert.match(vapMaintenanceTasksShowSource, /equipmentHistory: Object/)
  assert.match(vapMaintenanceTasksShowSource, /const equipmentHistoryCards = computed/)
  assert.match(vapMaintenanceTasksShowSource, /const recentEquipmentTasks = computed/)

  for (const source of [vapMaintenanceTasksCreateSource, vapMaintenanceTasksShowSource]) {
    assert.doesNotMatch(source, /bg-gradient-to|rounded-3xl|rounded-2xl|from-blue-900|from-gray-50|to-gray-100|border-gray-300|focus:ring-blue|focus:border-blue|shadow-sm/)
  }
})

test('sample detail page uses traceability-focused LIMS surfaces', () => {
  // Plano dossier: path, title and state, the journey, tabs, a facts rail and the next-step bar.
  assert.match(vapSamplesShowSource, /data-template="dossier"/)
  assert.match(vapSamplesShowSource, /<PageHeader/)
  assert.match(vapSamplesShowSource, /<Journey class="mb-10" :steps="journey" \/>/)
  assert.match(vapSamplesShowSource, /<TabList class="pl-tabs/)
  assert.match(vapSamplesShowSource, /class="pl-facts/)
  assert.match(vapSamplesShowSource, /<NextStepBar v-if="workflowSummary\.next_action">/)
  assert.match(vapSamplesShowSource, /<InternalQualityReview/)
  assert.match(internalQualityReviewSource, /class="ds-field/)
  assert.match(vapSamplesShowSource, /const journey = computed/)
  assert.match(vapSamplesShowSource, /const receptionFields = computed/)
  assert.match(vapSamplesShowSource, /const contextFields = computed/)
  assert.match(vapSamplesShowSource, /const retentionFields = computed/)
  assert.match(vapSamplesShowSource, /approvedResultCounts\(props.analyses\)/)
  assert.match(vapSamplesShowSource, /const receptionFields = computed/)
  assert.match(vapSamplesShowSource, /const releaseGate = computed/)
  assert.match(internalQualityReviewSource, /qcDecisionForm.processing \|\| !qcDecisionForm.decision \|\| releaseDecisionBlocked/)
  assert.doesNotMatch(vapSamplesShowSource, /ModuleHero|ModuleCard|bg-gradient-to|rounded-3xl|rounded-2xl|from-blue-|from-gray-50|to-gray-100|border-gray-300|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf/)
})

test('sample intake console uses accessioning and destruction-control surfaces', () => {
  assert.match(vapSamplesIndexSource, /data-template="form"/)
  assert.match(vapSamplesIndexSource, /<PageHeader/)
  assert.match(vapSamplesIndexSource, /class="ds-command-surface overflow-hidden"/)
  assert.match(vapSamplesIndexSource, /class="ds-table-shell"/)
  // The register lives in the queue; the intake page loads only the sample being corrected.
  assert.doesNotMatch(vapSamplesIndexSource, /page\.props\.samples|apexchart|filteredSamples/)
  assert.match(vapSamplesIndexSource, /if \(page\.props\.editingSample\) \{\n    editSample\(page\.props\.editingSample\)/)
  assert.match(vapSamplesIndexSource, /class="ds-field/)
  assert.match(vapSamplesIndexSource, /class="ds-button ds-button-primary/)
  assert.match(vapSamplesIndexSource, /class="ds-table-action ds-table-action-danger"/)
  assert.match(vapSamplesIndexSource, /const technicalIdentityFields =/)
  assert.match(vapSamplesIndexSource, /const flash = computed\(\(\) => page\.props\.flash \|\| \{\}\)/)
  assert.match(vapSamplesIndexSource, /const form = useForm\(/)
  assert.match(vapSamplesIndexSource, /const discardForm = useForm\(/)
  assert.match(vapSamplesIndexSource, /@submit\.prevent="manualBatchMode \? addCurrentSampleToManualQueue\(\) : submitSample\(\)"/)
  assert.match(vapSamplesIndexSource, /@submit\.prevent="confirmingDiscard = true"/)
  assert.match(vapSamplesIndexSource, /<ConfirmDialog v-if="confirmingDiscard && selectedSample"[\s\S]*?@confirmed="submitDiscard"/)
  assert.doesNotMatch(vapSamplesIndexSource, /ModuleHero|ModuleCard|bg-gradient-to|rounded-3xl|rounded-2xl|from-blue-|from-gray-50|to-gray-100|border-gray-300|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf/)
})

test('sample registry uses a compact read-only worklist surface', () => {
  assert.match(sampleRegistrySource, /class="ds-command-surface overflow-hidden"/)
  assert.match(sampleRegistrySource, /<vap-table/)
  assert.match(sampleRegistrySource, /route\("samples\.index"\)/)
  assert.match(sampleRegistrySource, /route\("directcollections\.getMultipleParametersToAnalyzePDF"/)
  assert.match(sampleRegistrySource, /class="ds-button ds-button-primary/)
  assert.match(sampleRegistrySource, /watch\(selectedParameters, applyParameterFilter/)
  assert.doesNotMatch(sampleRegistrySource, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(sm|lg|xl|2xl)|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log/)
})

test('sample reports workspace uses operational analytics surfaces', () => {
  assert.match(vapSamplesReportsSource, /<div class="pl-page space-y-6">/)
  assert.match(vapSamplesReportsSource, /class="ds-panel overflow-hidden"/)
  assert.match(vapSamplesReportsSource, /<PageHeader :title="title \|\| 'Relatórios de amostras'"/)
  assert.match(vapSamplesReportsSource, /<div v-for="metric in summaryCards" :key="metric\.label" class="pl-cell" :class="\{ 'pl-cell-bad': metric\.bad \}">/)
  assert.match(vapSamplesReportsSource, /class="ds-table-shell overflow-x-auto"/)
  assert.match(vapSamplesReportsSource, /class="ds-table-summary flex/)
  assert.match(vapSamplesReportsSource, /<PlanoChart kind="donut" label="Amostras por estado do ciclo"/)
  assert.match(vapSamplesReportsSource, /<PlanoChart kind="column" label="Amostras recebidas por dia"/)
  assert.match(vapSamplesReportsSource, /<PlanoChart kind="bar" label="Descartes por método"/)
  assert.match(vapSamplesReportsSource, /const summaryCards = computed/)
  assert.match(vapSamplesReportsSource, /const breakdownGroups = computed/)
  assert.match(vapSamplesReportsSource, /function statusDotClass/)
  assert.match(vapSamplesReportsSource, /function qcReleaseDotClass/)
  assert.match(vapSamplesReportsSource, /CQ interno \/ matéria-prima/)
  assert.match(vapSamplesReportsSource, /router\.get\(route\('vap_samples\.reports'\)/)
  assert.doesNotMatch(vapSamplesReportsSource, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|statusBadgeClass|qcReleaseBadgeClass|bg-gradient-to|rounded-3xl|rounded-2xl|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf/)
})

test('analysis queue and result bench use controlled worklist surfaces', () => {
  const analysisWorkflowSources = [analysisIndexSource, analysisResultsWorkflowSource]

  for (const source of analysisWorkflowSources) {
    assert.match(source, /<div class="pl-page space-y-6">/)
    assert.match(source, /ds-panel/)
    assert.match(source, /lims-status-dot/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open/)
  }

  for (const source of [
    analysisInsertResultSource,
    analysisResultReviewSource,
    analysisResultItemSource,
    analysisIndividualResultSource,
    analysisCalculationEntrySource,
    calculationModalSource,
  ]) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|<style|alert\(|console\.error|console\.log/)
  }

  for (const source of [analysisVerifyResultSource, analysisApproveResultSource]) {
    assert.match(source, /<ResultReviewSurface/)
    assert.doesNotMatch(source, /alert\(|confirm\(|console\.|<style|bg-gradient-to|rounded-\[/)
  }

  assert.match(analysisIndexSource, /aria-label="Etapas de análise"/)
  assert.match(analysisIndexSource, /:aria-current="stage === item.value/)
  assert.match(analysisIndexSource, /:create-action="false"/)
  assert.match(analysisIndexSource, /\.\.\.props.query, \.\.\.filters, page: 1/)
  assert.doesNotMatch(analysisIndexSource, /queueMetrics|Novo Registo|overflow-x-auto/)
  assert.match(analysisIndexSource, /const resultActions = computed\(\(\) => \[/)
  assert.match(analysisIndexSource, /<VapTable/)
  assert.match(analysisIndexSource, /function requestConfirmation/)
  assert.match(analysisIndexSource, /function openAnalysis/)

  assert.match(analysisResultsWorkflowSource, /const workflowSteps = computed/)
  assert.match(analysisResultsWorkflowSource, /const calculationReadiness = computed/)
  assert.match(analysisResultsWorkflowSource, /const scopeDriftSummary = computed/)
  assert.match(analysisResultsWorkflowSource, /form\.transform\(\(\) => submissionData\)\.post/)
  assert.match(analysisResultsWorkflowSource, /ds-command-surface/)
  assert.match(analysisResultsWorkflowSource, /<CalculationModal/)

  assert.match(analysisInsertResultSource, /const insertionMetrics = computed/)
  assert.match(analysisInsertResultSource, /const workflowMode = ref\("batch"\)/)
  assert.match(analysisInsertResultSource, /<ResultItem/)
  assert.match(analysisInsertResultSource, /<IndividualResultEntry/)
  assert.match(analysisVerifyResultSource, /mode="verify"/)
  assert.match(analysisApproveResultSource, /mode="approve"/)
  assert.match(analysisResultReviewSource, /const reviewMetrics = computed/)
  assert.match(analysisResultReviewSource, /function submitReview/)
  assert.match(analysisResultReviewSource, /verification_status/)
  assert.match(analysisResultReviewSource, /ds-command-toolbar sticky/)
  assert.match(analysisResultItemSource, /const isOutOfRange = computed/)
  assert.match(analysisResultItemSource, /<Combobox/)
  assert.match(analysisResultItemSource, /ds-field/)
  assert.match(analysisIndividualResultSource, /props\.existingResults/)
  assert.match(analysisIndividualResultSource, /selectedParameterId\.value = getParameterUniqueId\(result\)/)
  assert.match(analysisIndividualResultSource, /<Modal/)
  assert.match(analysisIndividualResultSource, /ds-field/)
  assert.match(analysisCalculationEntrySource, /const missingVariables = computed/)
  assert.match(analysisCalculationEntrySource, /function applyCalculation/)
  assert.match(analysisCalculationEntrySource, /calculatedResults/)
  assert.doesNotMatch(analysisCalculationEntrySource, /calculationMode|batch mode/i)
  assert.match(calculationModalSource, /max-width="6xl"/)
  assert.match(calculationModalSource, /<CalculationResultEntry/)
})

test('worksheet queue and editor use dense operational application UI patterns', () => {
  for (const source of [worksheetsIndexSource, worksheetsEditSource]) {
    assert.match(source, /ds-panel/)
    assert.match(source, /ds-table-shell/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open/)
  }

  assert.match(worksheetsIndexSource, /const searchTerm = ref\(""\)/)
  assert.match(worksheetsIndexSource, /const statusFilter = ref\("all"\)/)
  assert.match(worksheetsIndexSource, /const filteredWorksheets = computed/)
  assert.match(worksheetsIndexSource, /<DataTable class="min-w-full/)
  assert.match(worksheetsIndexSource, /class="ds-empty-state/)

  assert.match(worksheetsEditSource, /\{ title: 'Folhas de trabalho', url: route\('worksheets\.index'\) \}/)
  assert.match(worksheetsEditSource, /const columnCount = computed/)
  assert.match(worksheetsEditSource, /function columnLabel/)
  assert.match(worksheetsEditSource, /function removeLastRow/)
  assert.match(worksheetsEditSource, /function removeLastColumn/)
  assert.match(worksheetsEditSource, /ds-settings-tab-active/)
  assert.match(worksheetsEditSource, /form\.isDirty/)
})

test('customer request intake uses a shared triage form and operational list surface', () => {
  for (const source of [
    customerRequestsIndexSource,
    customerRequestsCreateSource,
    customerRequestsEditSource,
    customerRequestFormSource,
  ]) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open/)
  }

  assert.match(customerRequestsIndexSource, /<RecordsTable/)
  assert.match(customerRequestsIndexSource, /<SlideOver/)
  assert.match(customerRequestsIndexSource, /<CustomerRequestForm :form="form"/)
  assert.match(customerRequestsIndexSource, /function requestBulkAction/)
  assert.match(customerRequestsIndexSource, /form\.put\(route\("customerrequests\.update"/)
  assert.doesNotMatch(customerRequestsIndexSource, /showDeleteConfirmationSlideover|TransitionRoot/)

  assert.match(customerRequestFormSource, /loadSelectOptions/)
  assert.match(customerRequestFormSource, /:disable-input="Boolean\(form.id\) \|\| !form\.customer_id"/)
  assert.match(customerRequestFormSource, /:disable-input="Boolean\(form.id\)"/)
  assert.match(customerRequestFormSource, /class="ds-field min-h-36 resize-y"/)
  assert.match(customerRequestsCreateSource, /<CustomerRequestForm :form="form"/)
  assert.match(customerRequestsEditSource, /const request = props\.record\?\.data \?\? props\.record/)
})

test('staff directory uses a competence-first Tailwind application table and focused create panel', () => {
  assert.match(usersIndexSource, /ds-/)
  assert.doesNotMatch(usersIndexSource, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open|TransitionRoot|showDeleteConfirmationSlideover/)
  assert.match(usersIndexSource, /const metrics = computed/)
  assert.match(usersIndexSource, /<RecordsTable/)
  assert.match(usersIndexSource, /<SlideOver/)
  assert.match(usersIndexSource, /form\.post\(route\("users\.store"/)
  assert.match(usersIndexSource, /requestRecordAction\('impersonate'/)
  assert.match(usersIndexSource, /requestRecordAction\(data\.is_active \? 'ban' : 'unban'/)
  assert.match(usersIndexSource, /Competência monitorizada/)
  assert.match(usersIndexSource, /Evidência em falta/)
})

test('staff dossier uses controlled identity, access, and competence sections', () => {
  assert.match(usersEditSource, /ds-/)
  assert.match(usersEditSource, /Dossier de pessoal/)
  assert.match(usersEditSource, /Vínculo organizacional e acesso/)
  assert.match(usersEditSource, /Competência técnica e certificação/)
  assert.match(usersEditSource, /<ToggleField/)
  assert.match(usersEditSource, /<ConfirmDialog/)
  assert.match(usersEditSource, /confirmationAction\.value = 'discard'/)
  assert.match(usersEditSource, /form\.transform\(\(data\) => staffAccountPayload\(data, props\.accountCapabilities, dossierFormData\(props\.record\)\)\)\.put\(route\('users\.update', \{ user: form\.id \}\)/)
  assert.match(usersEditSource, /passwordForm\.put\(route\('users\.setpass', \{ user: form\.id \}\)/)
  assert.match(usersEditSource, /route\('users\.setsignature'\)/)
  assert.match(usersEditSource, /route\('users\.unsetsignature'\)/)
  assert.doesNotMatch(usersEditSource, /UserCard|ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(sm|lg|xl|2xl)|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open|Fuse/)
})

test('department registry uses a supervised organizational table and direct editor workflow', () => {
  assert.match(departmentsIndexSource, /ds-/)
  assert.doesNotMatch(departmentsIndexSource, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open|TransitionRoot|showDeleteConfirmationSlideover/)
  assert.match(departmentsIndexSource, /<PageHeader :title="\$t\('gestlab\.general\.labels\.departments\.page_title'\)" lede="Unidades, supervisão e contactos/)
  assert.match(departmentsIndexSource, /<RecordsTable/)
  assert.match(departmentsIndexSource, /<SlideOver/)
  assert.match(departmentsIndexSource, /@slideover-on="openEditPanel"/)
  assert.match(departmentsIndexSource, /form\.put\(route\("departments\.update"/)
  assert.match(departmentsIndexSource, /form\.post\(route\("departments\.store"/)
  assert.match(departmentsIndexSource, /type="tel"/)
  assert.match(departmentsIndexSource, /inputmode="numeric"/)
  assert.match(recordsTableSource, /function editRecord\(record\)/)
  assert.match(recordsTableSource, /router\.visit\(record\.links\.edit_path/)
  assert.doesNotMatch(recordsTableSource, /actionId = 'edit'|actionId = 'edit_slide'/)
})

test('permission registry uses a compact access-control table and guarded editor', () => {
  assert.match(permissionsIndexSource, /ds-/)
  assert.doesNotMatch(permissionsIndexSource, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open|TransitionRoot|showDeleteConfirmationSlideover/)
  assert.match(permissionsIndexSource, /<PageHeader :title="\$t\('gestlab\.general\.labels\.permissions\.page_title'\)" lede="Chaves de autorização/)
  assert.match(permissionsIndexSource, /<RecordsTable/)
  assert.match(permissionsIndexSource, /<SlideOver/)
  assert.match(permissionsIndexSource, /@slideover-on="openEditPanel"/)
  assert.match(permissionsIndexSource, /form\.put\(route\("permissions\.update"/)
  assert.match(permissionsIndexSource, /form\.post\(route\("permissions\.store"/)
  assert.match(permissionsIndexSource, /Chave técnica estável/)
  assert.match(permissionsIndexSource, /class="ds-field mt-2 font-mono"/)
})

test('role registry separates role identity from permission assignment', () => {
  assert.match(rolesIndexSource, /ds-/)
  assert.doesNotMatch(rolesIndexSource, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open|TransitionRoot|showDeleteConfirmationSlideover/)
  assert.match(rolesIndexSource, /<PageHeader :title="\$t\('gestlab\.general\.labels\.roles\.page_title'\)" lede="Funções que agrupam permissões/)
  assert.match(rolesIndexSource, /<RecordsTable/)
  assert.match(rolesIndexSource, /<SlideOver/)
  assert.match(rolesIndexSource, /:slide-over-edit="false"/)
  assert.match(rolesIndexSource, /form\.post\(route\("roles\.store"/)
  assert.match(rolesIndexSource, /será encaminhado para associar permissões/)
  assert.doesNotMatch(rolesIndexSource, /@slideover-on=/)
})

test('role permission editor uses a least-privilege assignment workflow', () => {
  assert.match(rolesEditSource, /ds-/)
  assert.doesNotMatch(rolesEditSource, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open|TransitionRoot|confirm-dialog|Fuse|throttle/)
  assert.match(rolesEditSource, /type="checkbox"/)
  assert.match(rolesEditSource, /function toggleVisiblePermissions/)
  assert.match(rolesEditSource, /new Set\(\[\.\.\.form\.permissions, \.\.\.visiblePermissionIds\]\)/)
  assert.match(rolesEditSource, /form\.permissions\.length > 0/)
  assert.match(rolesEditSource, /form\.put\(route\("roles\.update"/)
  assert.match(rolesEditSource, /Princípio do menor privilégio/)
  assert.match(rolesEditSource, /id="role-guard"/)
})

test('occurrence register uses a triage-first table and compact batch import', () => {
  for (const source of [occurrencesIndexSource, occurrenceImportFormSource]) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open|TransitionRoot|showDeleteConfirmationSlideover/)
  }

  assert.match(occurrencesIndexSource, /<PageHeader :title="\$t\('gestlab\.general\.labels\.occurrences\.page_title'\)" lede="Registo, triagem e acompanhamento/)
  assert.match(occurrencesIndexSource, /<RecordsTable/)
  assert.match(occurrencesIndexSource, /:slide-over-edit="false"/)
  assert.match(occurrencesIndexSource, /route\('occurrences\.show'/)
  assert.match(occurrencesIndexSource, /implementation_date_overdue/)
  assert.match(occurrenceImportFormSource, /useForm\(\{/)
  assert.doesNotMatch(occurrenceImportFormSource, /useForm\("OccurrenceImport"/)
  assert.match(occurrenceImportFormSource, /accept="\.csv,text\/csv"/)
  assert.match(occurrenceImportFormSource, /forceFormData: true/)
})

test('occurrence create and edit screens share one controlled CAPA workflow', () => {
  for (const source of [occurrenceCreateSource, occurrenceEditSource, occurrenceFormSource]) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open|TransitionRoot|confirm-dialog/)
  }

  assert.match(occurrenceCreateSource, /<OccurrenceForm :form="form"/)
  assert.match(occurrenceEditSource, /<OccurrenceForm :form="form"/)
  assert.match(occurrenceCreateSource, /form\.post\(route\("occurrences\.store"/)
  assert.match(occurrenceEditSource, /form\.put\(route\("occurrences\.update"/)
  assert.match(occurrenceFormSource, /<ToggleField/)
  assert.match(occurrenceFormSource, /v-model="form\.user_id"/)
  assert.match(occurrenceFormSource, /type="date"/)
  assert.match(occurrenceFormSource, /Risco e conformidade/)
  assert.match(occurrenceFormSource, /Acção correctiva e eficácia/)
})

test('occurrence dossier presents traceable evidence without unsafe quick mutations', () => {
  assert.match(occurrenceShowSource, /ds-/)
  assert.doesNotMatch(occurrenceShowSource, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open|TransitionRoot|router\.(patch|delete)|status_id:\s*3/)
  assert.match(occurrenceShowSource, /const timeline = computed/)
  assert.match(occurrenceShowSource, /implementation_date_overdue/)
  assert.match(occurrenceShowSource, /Acção correctiva fora do prazo/)
  assert.match(occurrenceShowSource, /Análise de causa e efeito/)
  assert.match(occurrenceShowSource, /Processo com o cliente/)
  assert.match(occurrenceShowSource, /Controlos associados/)
  assert.match(occurrenceShowSource, /hasPermission\('edit_occurrences'\)/)
})

test('quality governance registers use compact traceable tables', () => {
  for (const source of [complaintsIndexSource, managementReviewsIndexSource]) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open|TransitionRoot/)
    assert.match(source, /<Pagination (v-if="[^"]+" )?v-bind=/)
  }

  assert.match(complaintsIndexSource, /route\('complaints\.index'/)
  assert.match(complaintsIndexSource, /complaintSeverities\[/)
  assert.match(managementReviewsIndexSource, /route\('management-reviews\.index'/)
  assert.match(managementReviewsIndexSource, /review\.approved_by/)
})

test('application event automation uses an explicit event-template mapping table', () => {
  assert.match(applicationEventsIndexSource, /ds-/)
  assert.doesNotMatch(applicationEventsIndexSource, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open|TransitionRoot|btn-primary|table-auto/)
  assert.match(applicationEventsIndexSource, /route\('admin\.notification-templates\.update', \{ key: selectedTemplate\.value\.key/)
  assert.match(applicationEventsIndexSource, /route\('admin\.notification-templates\.destroy'/)
  assert.match(applicationEventsIndexSource, /:aria-pressed="selectedKey === template.key"/)
  assert.match(applicationEventsIndexSource, /:disabled="busy \|\| !canEdit"/)
  assert.match(applicationEventsIndexSource, /v-model="form.email_template"/)
})

test('archived document workflow uses a shared evidence-retention form and register', () => {
  for (const source of [archivedDocumentsIndexSource, archivedDocumentsCreateSource, archivedDocumentsEditSource, archivedDocumentFormSource]) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|radial-gradient|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open|TransitionRoot/)
  }

  assert.match(archivedDocumentsIndexSource, /<RecordsTable/)
  assert.match(archivedDocumentsIndexSource, /:slide-over-edit="false"/)
  assert.match(archivedDocumentsCreateSource, /<ArchivedDocumentForm :form="form"/)
  assert.match(archivedDocumentsEditSource, /<ArchivedDocumentForm :form="form"/)
  assert.match(archivedDocumentsCreateSource, /forceFormData: true/)
  assert.match(archivedDocumentsEditSource, /_method: "put"/)
  assert.match(archivedDocumentFormSource, /type="file"/)
  assert.match(archivedDocumentFormSource, /Retenção documental/)
})

test('contract guide workflow uses one traceable shipping and product form', () => {
  for (const source of [contractGuidesIndexSource, contractGuidesCreateSource, contractGuidesEditSource, contractGuideFormSource]) {
    assert.match(source, /ds-|<PageHeader :trail=/)
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|v-motion/)
  }

  assert.match(contractGuidesIndexSource, /<RecordsTable/)
  assert.match(contractGuidesIndexSource, /:slide-over-edit="false"/)
  assert.match(contractGuidesCreateSource, /<ContractGuideForm :form="form"/)
  assert.match(contractGuidesEditSource, /<ContractGuideForm :form="form"/)
  assert.match(contractGuideFormSource, /Produtos transportados/)
  assert.match(contractGuideFormSource, /Rastreabilidade mínima/)
  assert.match(contractGuideFormSource, /:key="form\.customer_id\?\.value"/)
  assert.match(contractGuideFormSource, /loadSelectOptions\(route\("warehouses\.getWarehouse"\), query, set, siteOption/)
  assert.doesNotMatch(contractGuideFormSource, /fetch\(|loadRemoteOptions/)
  for (const name of ['Cliente', 'Local do cliente', 'Produto', 'País de origem']) {
    assert.ok(contractGuideFormSource.includes(`aria-label="${name}"`))
  }
  assert.match(contractGuideFormSource, /type="date"/)
  assert.doesNotMatch(contractGuideFormSource, /confirm-dialog|console\.log|<svg/)
})

test('customer portfolio uses a traceability-first directory, dossier, and shared CRM catalogs', () => {
  for (const source of [
    customersIndexSource,
    customersCreateSource,
    customersEditSource,
    customersShowSource,
    customerTaxIdentificationSource,
    customerFormSource,
    customerSiteEditorSource,
  ]) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open/)
  }

  for (const source of [customerCategoriesIndexSource, contactCategoriesIndexSource, customerRequestCategoriesIndexSource]) {
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open/)
  }

  assert.match(customersIndexSource, /<PageHeader title="Clientes" lede="Contas ligadas a propostas/)
  assert.match(customersIndexSource, /<RecordsTable/)
  assert.match(customersIndexSource, /hasPermission\('add_customers'\)/)
  assert.match(customersCreateSource, /<CustomerForm :form="form"/)
  assert.match(customersCreateSource, /form\.post\(route\("customers\.store"/)
  assert.match(customersEditSource, /<CustomerForm :form="form"/)
  assert.match(customersEditSource, /<WarehouseComponent/)
  assert.match(customersEditSource, /form\.put\(route\("customers\.update"/)
  assert.match(customerFormSource, /loadSelectOptions/)
  assert.match(customerFormSource, /class="ds-field min-h-36 resize-y"/)
  assert.match(customersEditSource, /route\("customers\.changePrimaryWarehouse"/)
  assert.match(customersEditSource, /sites.value.find\(site => site.is_primary\)/)
  assert.match(customersEditSource, /<ConfirmDialog v-if="archive"/)
  assert.match(customerSiteEditorSource, /:before-close="beforeClose"/)
  assert.match(customerSiteEditorSource, /preserveState: true/)
  assert.equal(customerSiteEditorSource.match(/<BaseInput v-model="form.\w+" label="[^"]+".*?:error="form.errors.\w+"/g)?.length, 14)
  assert.match(customerSiteEditorSource, /Correio electrónico de facturação/)
  assert.match(customersShowSource, /Execução laboratorial recente/)
  assert.match(customersShowSource, /Âmbito deste dossier/)
  assert.match(customersShowSource, /Os dados do cliente e os locais são partilhados/)
  assert.match(customersShowSource, /Propostas e amostras pertencem apenas ao laboratório activo/)
  assert.doesNotMatch(customersShowSource, /portal_requests|customer\.invoices|customer\.receipts/)
  assert.match(customersShowSource, /hasPermission\('edit_customers'\)/)
  assert.doesNotMatch(customersShowSource, /<apexchart|created_by|updated_by|last_synced/)
  assert.match(customerTaxIdentificationSource, /await fetch\(`/)
  assert.match(customerTaxIdentificationSource, /Identidade fiscal encontrada/)
  assert.doesNotMatch(customerTaxIdentificationSource, /axios|use_this_data/)

  assert.match(customerCategoriesIndexSource, /route-prefix="customercategories"/)
  assert.match(contactCategoriesIndexSource, /route-prefix="contactcategories"/)
  assert.match(contactCategoriesIndexSource, /:code-required="false"/)
  assert.match(customerRequestCategoriesIndexSource, /route-prefix="customerrequestcategories"/)
  assert.match(customerRequestCategoriesIndexSource, /:supports-code="false"/)
})

test('customer site registry uses controlled operational directory and dossier surfaces', () => {
  for (const source of [warehousesIndexSource, warehousesShowSource]) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open/)
  }

  assert.match(warehousesIndexSource, /<RecordsTable/)
  assert.match(warehousesIndexSource, /<WarehouseComponent/)
  assert.match(warehousesIndexSource, /show-customer-selector/)
  assert.match(warehousesIndexSource, /hasPermission\('add_warehouses'\)/)
  assert.match(warehousesIndexSource, /function executeBulkAction/)
  assert.match(warehousesIndexSource, /:archive-handler="executeBulkAction"/)
  assert.match(warehousesIndexSource, /action.submit\(restore \? 'patch' : 'delete'/)
  assert.match(warehousesIndexSource, /'warehouses.restore' : 'warehouses.destroy'/)
  assert.doesNotMatch(warehousesIndexSource, /router.get|warehouses.delete/)
  assert.match(warehousesShowSource, /Amostras recentes/)
  assert.match(warehousesShowSource, /Âmbito deste local/)
  assert.match(warehousesShowSource, /Sem amostras deste laboratório neste local/)
  assert.match(warehousesShowSource, /Acesso ao portal/)
  assert.match(warehousesShowSource, /function sendPasswordResetEmail/)
  assert.match(warehousesShowSource, /passwordStrengthScore\.value === 4/)
  assert.doesNotMatch(warehousesShowSource, /props\.stats|props\.charts|Saúde da conta|Resumo financeiro/)
  assert.match(customerSiteEditorSource, /loadSelectOptions\(route\("customers.getCustomer"\)/)
  assert.match(customerSiteEditorSource, /emit\("saved"\)/)
})

test('standards library uses a controlled normative catalog and shared editor', () => {
  for (const source of [standardsIndexSource, standardsCreateSource, standardsEditSource, standardFormSource]) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open/)
  }

  assert.match(standardsIndexSource, /<RecordsTable/)
  assert.match(standardsIndexSource, /<SlideOver/)
  assert.match(standardsIndexSource, /<StandardForm :form="form"/)
  assert.match(standardsIndexSource, /const pageRecords = computed\(\(\) => props\.record\?\.data \|\| \[\]\)/)
  assert.match(standardsIndexSource, /function executeBulkAction/)
  assert.doesNotMatch(standardsIndexSource, /showDeleteConfirmationSlideover|TransitionRoot/)
  assert.match(standardFormSource, /id="standard-code"/)
  assert.match(standardFormSource, /class="ds-field min-h-40 resize-y"/)
  assert.match(standardsCreateSource, /form\.post\(route\("standards\.store"/)
  assert.match(standardsEditSource, /form\.put\(route\("standards\.update"/)
})

test('analytical reference catalogs share a compact governed management surface', () => {
  for (const source of [referenceCatalogManagerSource, analysisCategoriesIndexSource, protocolsIndexSource, nwpsIndexSource, unitsIndexSource, occurrenceStatusesIndexSource, temperaturesIndexSource, equipmentCategoriesIndexSource, inventoryTransactionTypesIndexSource, faqCategoriesIndexSource, discountCategoriesIndexSource, taxExemptionsIndexSource]) {
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open/)
  }

  assert.match(referenceCatalogManagerSource, /<RecordsTable/)
  assert.match(referenceCatalogManagerSource, /<SlideOver v-if="isPanelOpen"/)
  assert.match(referenceCatalogManagerSource, /<PageHeader :trail="\[\{ title: kicker \}, \{ title \}\]" :title="title" :lede="description">/)
  assert.match(referenceCatalogManagerSource, /loadSelectOptions/)
  assert.match(referenceCatalogManagerSource, /hasPermission\(`add_\$\{permissionKey\}`\)/)
  assert.match(referenceCatalogManagerSource, /form\.put\(route\(`\$\{props\.routePrefix\}\.update`/)
  assert.match(referenceCatalogManagerSource, /class="ds-field min-h-32 resize-y"/)
  assert.match(referenceCatalogManagerSource, /form="reference-catalog-form"/)
  assert.match(referenceCatalogManagerSource, /v-for="field in extraFields"/)
  assert.match(referenceCatalogManagerSource, /Object\.fromEntries\(props\.extraFields/)

  assert.match(analysisCategoriesIndexSource, /route-prefix="analysiscategories"/)
  assert.match(analysisCategoriesIndexSource, /:supports-department="true"/)
  assert.match(protocolsIndexSource, /route-prefix="protocols"/)
  assert.match(nwpsIndexSource, /route-prefix="nwps"/)
  assert.match(unitsIndexSource, /route-prefix="units"/)
  assert.match(occurrenceStatusesIndexSource, /route-prefix="occurrencestatuses"/)
  assert.match(temperaturesIndexSource, /route-prefix="temperatures"/)
  assert.match(equipmentCategoriesIndexSource, /route-prefix="equipmentcategories"/)
  assert.match(inventoryTransactionTypesIndexSource, /route-prefix="itransactiontypes"/)
  assert.match(faqCategoriesIndexSource, /route-prefix="faqcategories"/)
  assert.match(discountCategoriesIndexSource, /key: 'symbol'/)
  assert.match(taxExemptionsIndexSource, /key: 'reason'/)
  assert.match(taxExemptionsIndexSource, /key: 'law'/)
})

test('parameter registry uses sectioned analytical configuration and calculation governance', () => {
  for (const source of [parametersIndexSource, parametersCreateSource, parametersEditSource, parameterFormSource, toggleFieldSource]) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open/)
  }

  assert.match(parametersIndexSource, /<RecordsTable/)
  assert.match(parametersIndexSource, /<SlideOver/)
  assert.match(parametersIndexSource, /<ParameterForm :form="form" :formulas="props\.formulas"/)
  assert.match(parametersIndexSource, /createParameterDataFromRecord/)
  assert.match(parametersIndexSource, /form\.post\(route\("parameters\.store"/)
  assert.doesNotMatch(parametersIndexSource, /showDeleteConfirmationSlideover|TransitionRoot|data: submitData/)

  assert.match(parameterFormSource, /function setResultType/)
  assert.match(parameterFormSource, /function extractVariables/)
  assert.match(parameterFormSource, /const governanceIssues = computed/)
  assert.match(parameterFormSource, /<ToggleField v-model="form\.requires_calculation"/)
  assert.match(parameterFormSource, /Âmbito de cálculo controlado/)
  assert.match(parameterFormDataSource, /withhold_tax: Boolean\(record\.withhold_tax\)/)
  assert.match(parameterFormDataSource, /calculation_parameters: normalizeCalculationParameters/)
  assert.match(toggleFieldSource, /class="peer sr-only"/)
  assert.match(toggleFieldSource, /peer-checked:before:translate-x-4/)
  assert.match(parametersCreateSource, /<ParameterForm :form="form" :formulas="formulas"/)
  assert.match(parametersEditSource, /<ParameterForm :form="form" :formulas="props\.formulas"/)
})

test('toggle fields contain hidden keyboard controls within their scroll container', () => {
  assert.match(toggleFieldSource, /<label class="[^"]*\brelative\b/)
  assert.match(toggleFieldSource, /class="peer sr-only"/)
  assert.match(toggleFieldSource, /:disabled="disabled"/)
  assert.match(toggleFieldSource, /:checked="modelValue"/)
  assert.match(toggleFieldSource, /peer-focus-visible:outline-2/)
  assert.match(toggleFieldSource, /peer-focus-visible:outline-offset-2/)
  assert.match(toggleFieldSource, /peer-focus-visible:outline-\[var\(--pl-accent-text\)\]/)
  assert.match(toggleFieldSource, /\$emit\('update:modelValue', \$event\.target\.checked\)/)
})

test('profile catalog uses a controlled analytical composition workflow and dossier', () => {
  for (const source of [profilesIndexSource, profilesCreateSource, profilesEditSource, profilesShowSource, profileFormSource]) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open/)
  }

  assert.match(profilesIndexSource, /<RecordsTable/)
  assert.match(profilesIndexSource, /hasPermission\('add_profiles'\)/)
  assert.match(profilesCreateSource, /<ProfileForm :form="form"/)
  assert.match(profilesEditSource, /createProfileDataFromRecord/)
  assert.match(profilesEditSource, /form\.put\(route\("profiles\.update"/)

  assert.match(profileFormSource, /const governanceIssues = computed/)
  assert.match(profileFormSource, /loadSelectOptions/)
  assert.match(profileFormSource, /<ToggleField v-model="parameter\.count"/)
  assert.match(profileFormSource, /parameter\.extra_data\.dilutions/)
  assert.match(profileFormSource, /protocols\/getProtocol/)
  assert.match(profileFormSource, /standards\/getStandard/)
  assert.match(profileFormSource, /resultcategories\/getResultCategory/)
  assert.match(profileFormSource, /formulas\/getFormula/)
  for (const field of ['min-ref-value','max-ref-value','ref-val-origin','optimal-analysis-time','formula-id','standard-id']) {
    assert.ok(profileFormSource.includes(':for="`profile-' + field + '-'))
    assert.ok(profileFormSource.includes(':id="`profile-' + field + '-'))
  }
  assert.doesNotMatch(profileFormSource, /<label class="ds-field-label">/)
  assert.match(profileFormDataSource, /dilutions: normalizeTextCollection\(parameter\.dilutions\)/)

  assert.match(profilesShowSource, /Composição analítica/)
  assert.match(profilesShowSource, /const configuredMethods = computed/)
  assert.match(profilesShowSource, /function dilutionSteps/)
  assert.match(profilesShowSource, /hasPermission\('edit_profiles'\)/)
  assert.doesNotMatch(profilesShowSource, /created_at|updated_at|matrixes|analysis_category/)
})

test('matrix catalog uses a governed commercial scope workflow and dossier', () => {
  for (const source of [matrixesIndexSource, matrixesCreateSource, matrixesEditSource, matrixesShowSource, matrixFormSource]) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open/)
  }

  assert.match(matrixesIndexSource, /<RecordsTable/)
  assert.match(matrixesIndexSource, /hasPermission\('add_matrixes'\)/)
  assert.match(matrixesCreateSource, /<MatrixForm :form="form"/)
  assert.match(matrixesCreateSource, /form\.post\(route\("matrixes\.store"/)
  assert.match(matrixesEditSource, /createMatrixDataFromRecord/)
  assert.match(matrixesEditSource, /form\.put\(route\("matrixes\.update"/)

  assert.match(matrixFormSource, /const governanceIssues = computed/)
  assert.match(matrixFormSource, /loadSelectOptions/)
  assert.match(matrixFormSource, /<ToggleField v-model="form\.charge_tax"/)
  assert.match(matrixFormSource, /<ToggleField v-model="form\.withhold_tax"/)
  assert.match(matrixFormSource, /profiles\/getProfile/)
  assert.match(matrixFormSource, /taxexemptions\/getExemption/)
  assert.match(matrixFormSource, /taxtypes\/getTaxType/)
  assert.match(matrixFormSource, /props\.form\.price = price/)
  assert.match(matrixFormSource, /commercialVariance/)
  assert.match(matrixFormDataSource, /withhold_tax: Boolean\(record\.withhold_tax\)/)

  assert.match(matrixesShowSource, /Perfis analíticos/)
  assert.match(matrixesShowSource, /const departmentNames = computed/)
  assert.match(matrixesShowSource, /hasPermission\('edit_matrixes'\)/)
  assert.doesNotMatch(matrixesShowSource, /<main/)
})

test('direct collection dossier uses traceability-first operational surfaces', () => {
  assert.match(directCollectionsShowSource, /class="ds-panel overflow-hidden"/)
  assert.match(directCollectionsShowSource, /class="ds-command-surface overflow-hidden"/)
  assert.match(directCollectionsShowSource, /class="ds-command-surface p-5"/)
  assert.match(directCollectionsShowSource, /class="ds-card p-5"/)
  assert.match(directCollectionsShowSource, /class="ds-command-palette-item group"/)
  assert.match(directCollectionsShowSource, /const workflowSteps = computed/)
  assert.match(directCollectionsShowSource, /const collectionDetailFields = computed/)
  assert.match(directCollectionsShowSource, /const documentLinks = computed/)
  assert.match(directCollectionsShowSource, /Âmbito controlado da recepção/)
  assert.match(directCollectionsShowSource, /Abrir entrada de amostra/)
  assert.doesNotMatch(directCollectionsShowSource, /commercialDocumentThemeClasses|StatusToggle|<style scoped>|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-gray-50|to-gray-100|border-gray-300|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf/)
})

test('collection queues use accessioning-first operational worklists', () => {
  for (const source of [directCollectionsIndexSource, programmedCollectionsIndexSource]) {
    assert.match(source, /<PageHeader title="Colheitas (?:directas|programadas)"/)
    assert.match(source, /entrada de amostra/i)
    assert.match(source, /Exportar XLSX/)
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|ModuleHero|ModuleCard|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|bg-blue-900|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(xl|2xl)|console\.log|alert\(|confirm\(/)
  }

  assert.match(directCollectionsIndexSource, /<VapTable/)
  assert.match(directCollectionsIndexSource, /const scopeDashboard = computed/)
  assert.match(directCollectionsIndexSource, /route\("directcollections\.exportParametersToAnalyzeSheet"/)
  assert.match(directCollectionsIndexSource, /<ConfirmDialog/)

  assert.match(programmedCollectionsIndexSource, /<RecordsTable/)
  assert.match(programmedCollectionsIndexSource, /route\("programmedcollections\.exportParametersToAnalyzeSheet"/)
  assert.match(programmedCollectionsIndexSource, /route\('programmedcollections\.show'/)
  assert.doesNotMatch(programmedCollectionsIndexSource, /onMounted|changeCollectionCategory\(\)/)
})

test('collection corrections retain chain of custody without duplicate intake forms', () => {
  assert.equal(existsSync(new URL('../../resources/js/Pages/DirectCollections/Create.vue', import.meta.url)), false)
  assert.equal(existsSync(new URL('../../resources/js/Pages/ProgrammedCollections/Create.vue', import.meta.url)), false)
  assert.match(directCollectionsEditSource, /<CollectionAccessionForm kind="direct" :record="record"/)
  assert.match(programmedCollectionsEditSource, /<CollectionAccessionForm kind="programmed" :record="record"/)

  for (const source of [
    directCollectionsEditSource,
    programmedCollectionsEditSource,
    collectionAccessionFormSource,
  ]) {
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|bg-gradient-to|radial-gradient|rounded-3xl|rounded-2xl|rounded-\[|tracking-\[|bg-white|bg-slate|border-slate|text-slate|shadow-(lg|xl|2xl)|console\.log|alert\(|confirm\(|<style/)
  }

  assert.match(collectionAccessionFormSource, /<form class="pl-page space-y-6" @submit\.prevent="submit">/)
  assert.match(collectionAccessionFormSource, /Contexto da colheita/)
  assert.match(collectionAccessionFormSource, /Amostras e cadeia de custódia/)
  assert.match(collectionAccessionFormSource, /Rastreabilidade do lote/)
  assert.match(collectionAccessionFormSource, /form\.put\(route/)
  assert.match(collectionAccessionFormSource, /if \(form\.processing \|\| !form\.isDirty\)/)
  assert.doesNotMatch(collectionAccessionFormSource, /form\.post|form\.products|isEditing|addProduct|removeProduct/)
  assert.doesNotMatch(collectionAccessionFormSource, /<ConfirmDialog|<confirm-dialog/)
})

test('supplier qualification uses scored risk and review controls', () => {
  assert.match(supplierAssessmentsIndexSource, /class="pl-panel"/)
  // The assessment itself is written in its own panel, next to the list it belongs to.
  assert.match(supplierAssessmentFormSource, /<BaseSelect v-model="form\.risk_level"/)
  assert.match(supplierAssessmentFormSource, /class="ds-checkbox"/)
  assert.match(supplierAssessmentsIndexSource, /v-for="field in scoreFields"/)
  assert.match(supplierAssessmentFormSource, /v-for="field in scoreFields"/)
  assert.match(supplierAssessmentsIndexSource, /hasPermission\('edit_isuppliers'\)/)
  assert.match(supplierAssessmentsIndexSource, /<ConfirmDialog/)
  for (const source of [supplierAssessmentsIndexSource, supplierAssessmentFormSource]) assert.doesNotMatch(source, /commercialDocumentThemeClasses|ModuleHero|ModuleCard|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|bg-blue-900|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(xl|2xl)|console\.log|alert\(|confirm\(/)
})

test('counter-analysis queue preserves source-result traceability', () => {
  assert.match(counterAnalysisIndexSource, /<PageHeader title="Contra-análises"/)
  assert.match(counterAnalysisIndexSource, /<RecordsTable/)
  assert.match(counterAnalysisIndexSource, /entrypoint\.analysis_url/)
  assert.match(counterAnalysisIndexSource, /Solicitar nos resultados/)
  assert.match(counterAnalysisIndexSource, /<ConfirmDialog/)
  assert.doesNotMatch(counterAnalysisIndexSource, /commercialDocumentThemeClasses|ModuleHero|ModuleCard|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|bg-blue-900|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(xl|2xl)|console\.log|alert\(|confirm\(/)
})

test('environmental monitoring uses controlled readings, limits, and pagination', () => {
  // The page opens on the monitored areas; the register below follows the chosen one.
  assert.match(environmentalConditionsIndexSource, /class="pl-monitors"/)
  assert.match(environmentalConditionsIndexSource, /<DataTable v-if="conditions\.data\.length">/)
  assert.match(environmentalConditionsIndexSource, /const measurementFields =/)
  assert.match(environmentalConditionsIndexSource, /const limitFields =/)
  assert.match(environmentalConditionsIndexSource, /class="ds-field"/)
  assert.match(environmentalConditionsIndexSource, /<Pagination[^>]*preserve-state/)
  assert.match(environmentalConditionsIndexSource, /v-model="form.reason"/)
  assert.match(environmentalConditionsIndexSource, /v-model="archive.reason"/)
  assert.match(environmentalConditionsIndexSource, /Histórico de alterações/)
  assert.match(environmentalConditionsIndexSource, /Sem avaliação completa/)
  const deviation = readFileSync(new URL('../../resources/js/Pages/EnvironmentalConditions/Deviation.vue', import.meta.url), 'utf8')
  assert.match(deviation, /<Link v-if="handoff\?\.url"[\s\S]+?<Journey :steps="journey"/)
  assert.match(deviation, /<LinkedEquipment :panel="equipment"/)
  assert.match(deviation, /environmental-conditions\.deviations\.pdf/)
  assert.match(environmentalConditionsIndexSource, /Iniciar ronda/)
  assert.match(environmentalConditionsIndexSource, /Este ponto ainda não tem leituras/)
  assert.match(environmentalConditionsIndexSource, /canAdd && canMeasureAt\(selected\.plan\)/)
  assert.match(environmentalConditionsIndexSource, /detail\.value \?\? register\.value/)
  assert.match(environmentalConditionsIndexSource, /round_due_at: props\.point\.due_at/)
  assert.match(environmentalConditionsIndexSource, /follow_up_revision: repeat\.work_revision/)
  assert.match(environmentalConditionsIndexSource, /plan_revision: selected\.value\.revision/)
  assert.match(environmentalConditionsIndexSource, /equipment_revision: instrument\.revision/)
  assert.match(environmentalConditionsIndexSource, /revision: record\?\.revision/)
  assert.match(environmentalConditionsIndexSource, /canArchive && !row.deleted_at/)
  assert.match(environmentalConditionsIndexSource, /context_lab_id: props.contextLabId/)
  assert.match(environmentalConditionsIndexSource, /<ConfirmDialog/)
  assert.match(environmentalConditionsIndexSource, /hasPermission\("edit_temperatures"\)/)
  assert.doesNotMatch(environmentalConditionsIndexSource, /commercialDocumentThemeClasses|ModuleHero|ModuleCard|window\.confirm|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|bg-blue-900|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(xl|2xl)|console\.log|alert\(|confirm\(/)
})

test('inventory support registries use governed LIMS register and drawer patterns', () => {
  const supportRegistrySources = [
    inventoryItemSuppliersIndexSource,
    inventoryItemLocationsIndexSource,
    inventoryItemWarehousesIndexSource,
    inventoryDeliveriesIndexSource,
  ]

  for (const source of supportRegistrySources) {
    assert.match(source, /<PageHeader title="(?:Fornecedores de inventário|Localizações de inventário|Armazéns e zonas de existências|Entregas de inventário)"/)
    assert.match(source, /<RecordsTable/)
    assert.match(source, /<ConfirmDialog/)
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|ModuleHero|ModuleCard|TransitionRoot|showDeleteConfirmationSlideover|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|bg-blue-900|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(xl|2xl)|console\.log|alert\(|confirm\(/)
  }

  for (const source of [inventoryItemSuppliersIndexSource, inventoryItemLocationsIndexSource, inventoryItemWarehousesIndexSource]) {
    assert.match(source, /<SlideOver/)
    assert.match(source, /form\.processing \|\| !form\.isDirty/)
    assert.match(source, /onSuccess: closeDrawer/)
  }

  assert.match(inventoryItemSuppliersIndexSource, /route\('supplier-assessments\.index'\)/)
  assert.match(inventoryItemLocationsIndexSource, /:load-options="loadDepartments"/)
  assert.match(inventoryItemWarehousesIndexSource, /const storageConditions =/)
  assert.match(inventoryItemWarehousesIndexSource, /class="ds-checkbox/)
  assert.match(inventoryDeliveriesIndexSource, /route\("ideliveries\.create"\)/)
})

test('inventory delivery create and edit routes share one traceable dispatch form', () => {
  for (const source of [inventoryDeliveriesCreateSource, inventoryDeliveriesEditSource]) {
    assert.match(source, /<InventoryDeliveryForm/)
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|v-motion|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|bg-blue-900|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(xl|2xl)|console\.log|alert\(|confirm\(/)
  }

  assert.match(inventoryDeliveriesCreateSource, /form\.post\(route\("ideliveries\.store"\)/)
  assert.match(inventoryDeliveriesEditSource, /form\.put\(route\("ideliveries\.update"/)
  assert.match(inventoryDeliveryFormSource, /class="ds-table-shell overflow-hidden"/)
  assert.match(inventoryDeliveryFormSource, /const validQuantityCount = computed/)
  assert.match(inventoryDeliveryFormSource, /lg:col-span-12">\s+<div class="grid gap-4 sm:grid-cols-2">[\s\S]*?delivery-expected-date-[\s\S]*?delivery-actual-date-/)
  const maintenance = readFileSync(new URL('../../resources/js/Pages/VAPMaintenance/Tasks/Index.vue', import.meta.url), 'utf8')
  assert.match(maintenance, /flex flex-wrap items-baseline justify-between gap-x-2 gap-y-1">\s+<dt [^>]+>Vencimento/)
  assert.doesNotMatch(inventoryDeliveryFormSource, /const totalQuantity = computed/)
  assert.match(inventoryDeliveryFormSource, /:load-options="loadCustomers"/)
  assert.match(inventoryDeliveryFormSource, /:load-options="loadItems"/)
  assert.match(inventoryDeliveryFormSource, /:load-options="loadWarehouses"/)
  assert.match(inventoryDeliveryFormSource, /type="number" min="0\.0001" step="0\.0001"/)
  assert.match(inventoryDeliveryFormSource, /form\.processing \|\| !form\.isDirty/)
  assert.doesNotMatch(inventoryDeliveryFormSource, /commercialDocumentThemeClasses|v-motion|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|bg-blue-900|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(xl|2xl)|console\.log|alert\(|confirm\(/)
})

test('inventory item types use the governed reference catalog manager', () => {
  assert.match(inventoryItemTypesIndexSource, /<ReferenceCatalogManager/)
  assert.match(inventoryItemTypesIndexSource, /route-prefix="itypes"/)
  assert.match(inventoryItemTypesIndexSource, /permission-key="itypes"/)
  assert.match(inventoryItemTypesIndexSource, /:supports-name="true"/)
  assert.match(inventoryItemTypesIndexSource, /:supports-code="false"/)
  assert.doesNotMatch(inventoryItemTypesIndexSource, /commercialDocumentThemeClasses|TransitionRoot|showDeleteConfirmationSlideover|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|bg-blue-900|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(xl|2xl)|console\.log|alert\(|confirm\(/)
})

test('result categories use the governed analytical catalog manager', () => {
  assert.match(resultCategoriesIndexSource, /<ReferenceCatalogManager/)
  assert.match(resultCategoriesIndexSource, /route-prefix="resultcategories"/)
  assert.match(resultCategoriesIndexSource, /route-parameter="category"/)
  assert.match(resultCategoriesIndexSource, /permission-key="result_categories"/)
  assert.match(resultCategoriesIndexSource, /:supports-name="true"/)
  assert.match(resultCategoriesIndexSource, /:supports-code="false"/)
  assert.doesNotMatch(resultCategoriesIndexSource, /commercialDocumentThemeClasses|TransitionRoot|showDeleteConfirmationSlideover|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|bg-blue-900|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(xl|2xl)|console\.log|alert\(|confirm\(/)
})

test('formula library uses a governed analytical calculation register', () => {
  assert.match(formulasIndexSource, /class="ds-command-surface overflow-hidden"/)
  assert.match(formulasIndexSource, /<FormulaDisplay :formula="formula\.expression"/)
  assert.match(formulasIndexSource, /<ConfirmDialog/)
  assert.match(formulasIndexSource, /<Pagination v-if="record\.meta\?\.last_page > 1"/)
  assert.match(formulasIndexSource, /route\('variables\.index'\)/)
  assert.match(formulasIndexSource, /route\('formulas\.create'\)/)
  assert.match(formulasIndexSource, /route\('formulas\.index'\)/)
  assert.match(formulasIndexSource, /formula\.links\.restore_path/)
  assert.match(formulasIndexSource, /formula\.links\.delete_path/)
  assert.doesNotMatch(formulasIndexSource, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|boards\.|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|bg-blue-900|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(sm|lg|xl|2xl)|v-motion|<style|console\.log|alert\(|confirm\(/)
})

test('formula create and edit routes share one controlled calculation worksheet', () => {
  for (const source of [formulasCreateSource, formulasEditSource]) {
    assert.match(source, /<FormulaEditorForm/)
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|v-motion|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|bg-blue-900|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(sm|lg|xl|2xl)|<style|console\.log|alert\(|confirm\(/)
  }

  assert.match(formulasCreateSource, /form\.transform\(/)
  assert.match(formulasCreateSource, /post\(route\('formulas\.store'\)/)
  assert.match(formulasEditSource, /const formula = props\.record\?\.data \?\? props\.record/)
  assert.match(formulasEditSource, /put\(route\('formulas\.update', \{ formula: formula\.id \}\)/)
  assert.match(formulaEditorFormSource, /<PageHeader :trail="\[\{ title: 'Biblioteca de fórmulas', url: route\('formulas\.index'\) \}/)
  assert.match(formulaEditorFormSource, /<FormulaDisplay :formula="form\.expression \|\| ''"/)
  assert.match(formulaEditorFormSource, /<ToggleField/)
  assert.match(formulaEditorFormSource, /function synchronizeVariables\(\)/)
  assert.match(formulaEditorFormSource, /function evaluateFormula\(\)/)
  assert.match(formulaEditorFormSource, /if \(!\/\^\[0-9a-zA-Z_/)
  assert.match(formulaEditorFormSource, /class="ds-table-head"/)
  assert.match(formulaEditorFormSource, /const formulaTemplates = \[/)
  assert.doesNotMatch(formulaEditorFormSource, /commercialDocumentThemeClasses|MathInput|v-motion|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|bg-blue-900|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(sm|lg|xl|2xl)|<style|console\.log|alert\(|confirm\(/)
})

test('formula variables use a compact governed registry and editor', () => {
  assert.match(variablesIndexSource, /<PageHeader title="Variáveis de fórmula"/)
  assert.match(variablesIndexSource, /<RecordsTable/)
  assert.match(variablesIndexSource, /<SlideOver/)
  assert.match(variablesIndexSource, /<ConfirmDialog/)
  assert.match(variablesIndexSource, /v-model="form\.formula_id"/)
  assert.match(variablesIndexSource, /form\.put\(route\('variables\.update', \{ variableVariable: form\.id \}\)/)
  assert.match(variablesIndexSource, /form\.post\(route\('variables\.store'\)/)
  assert.match(variablesIndexSource, /form\.processing \|\| !form\.isDirty/)
  assert.doesNotMatch(variablesIndexSource, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|TransitionRoot|showDeleteConfirmationSlideover|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|bg-blue-900|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(sm|lg|xl|2xl)|v-motion|<style|console\.log|alert\(|confirm\(/)
})

test('phytosanitary products use the governed reference catalog manager', () => {
  assert.match(phytosanitaryProductsIndexSource, /<ReferenceCatalogManager/)
  assert.match(phytosanitaryProductsIndexSource, /route-prefix="phytosanitary_products"/)
  assert.match(phytosanitaryProductsIndexSource, /permission-key="phytosanitary_products"/)
  assert.match(phytosanitaryProductsIndexSource, /:supports-name="true"/)
  assert.match(phytosanitaryProductsIndexSource, /:supports-code="false"/)
  assert.match(phytosanitaryProductsIndexSource, /defineProps\(catalogProps\)/)
  const catalogProps = readFileSync(new URL('../../resources/js/Components/catalogs/catalogProps.js', import.meta.url), 'utf8')
  assert.match(catalogProps, /openCreate: \{ type: Boolean/)
  assert.match(catalogProps, /initialRecord: \{ type: Object/)
  assert.doesNotMatch(phytosanitaryProductsIndexSource, /commercialDocumentThemeClasses|TransitionRoot|showDeleteConfirmationSlideover|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|bg-blue-900|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(xl|2xl)|console\.log|alert\(|confirm\(/)
})

test('proficiency workflows use compact LIMS monitoring and evidence surfaces', () => {
  const partial = name => readFileSync(new URL(`../../resources/js/Pages/ProficiencyTest/partials/${name}.vue`, import.meta.url), 'utf8')
  const form = partial('ProgrammeForm')
  const own = partial('OwnResults')

  for (const source of [proficiencyTestsIndexSource, proficiencyTestsShowSource]) {
    assert.match(source, /<div class="pl-page space-y-6" data-template="(?:queue|dossier)">/)
    assert.match(source, /class="pl-panel"/)
    assert.match(source, /<StatusChip/)
    assert.match(source, /class="ds-button ds-button-primary/)
  }
  for (const source of [proficiencyTestsIndexSource, proficiencyTestsShowSource, form, own, ...['ParticipantGrid', 'RankedScores', 'FollowUp', 'FollowUpForm', 'ParticipationPlan', 'PlanForm', 'RoundSample', 'SampleForm', 'StageForm'].map(partial)]) {
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|bg-gradient-to|radial-gradient|rounded-3xl|rounded-2xl|rounded-\[|tracking-\[|bg-white|bg-slate|border-slate|text-slate|shadow-(sm|lg|xl|2xl)|form-field|action-button|border-radius|console\.log|alert\(/)
  }

  assert.match(proficiencyTestsIndexSource, /<LaneBoard v-if="view === 'board'"/)
  assert.match(proficiencyTestsIndexSource, /<PlanoChart kind="column"/)
  assert.match(proficiencyTestsIndexSource, /<ProgrammeForm v-if="editing"/)
  assert.match(proficiencyTestsIndexSource, /onCleanup\(\(\) => window\.clearTimeout/)
  assert.match(proficiencyTestsIndexSource, /:aria-pressed="filters\.filter === 'trashed'"/)
  assert.match(proficiencyTestsIndexSource, /filters\.filter = filters\.filter === 'trashed' \? '' : 'trashed'/)
  assert.match(proficiencyTestsIndexSource, /router\.post\(item\.links\.delete_path, \{ recordIds: \[item\.id\] \}/)
  assert.match(proficiencyTestsIndexSource, /router\.post\(item\.links\.restore_path, \{ recordIds: \[item\.id\] \}/)
  assert.match(form, /<SlideOver/)
  assert.match(form, /form\.post\(route\('proficiency_tests\.store'/)
  assert.match(form, /form\.put\(route\('proficiency_tests\.update'/)
  assert.match(form, /revision: props\.round\.revision/)

  assert.match(proficiencyTestsShowSource, /const writable = computed\(\(\) => props\.canEdit && props\.test\.status !== 'closed'\)/)
  assert.match(proficiencyTestsShowSource, /<fieldset :disabled="!writable \|\| busy"/)
  assert.match(proficiencyTestsShowSource, /form\.put\(route\('proficiency_tests\.results\.update'/)
  assert.match(proficiencyTestsShowSource, /importForm\.post\(route\('proficiency_tests\.results\.import'/)
  assert.match(partial('StageForm'), /route\('proficiency_tests\.advance'/)
  assert.match(partial('FollowUpForm'), /route\('proficiency_tests\.follow_up'/)
  assert.match(partial('PlanForm'), /route\('proficiency_tests\.plan\.store'/)
  assert.match(proficiencyTestsShowSource, /<ProficiencyRoster/)
  assert.match(proficiencyTestsShowSource, /form\.transform\(data => roundPayload\(/)
  assert.match(proficiencyTestsShowSource, /label="z-score global"/)
  assert.match(proficiencyTestsShowSource, /onSuccess: refresh/)
  assert.match(proficiencyTestsShowSource, /form\.isDirty \|\| form\.conflict/)
  assert.doesNotMatch(proficiencyTestsShowSource, /ensureResultRows|ensureParticipantSeed/)
  assert.match(own, /standing\(/)
})

test('report studio and document manager use focused specialist workspaces', () => {
  for (const source of [reportStudiosIndexSource]) {
    assert.match(source, /<div class="pl-page space-y-6">/)
    assert.match(source, /<PageHeader :title="\$t\('gestlab\.general\.labels\.vap_report_studios\.index\.hero\.title'\)"/)
    assert.match(source, /class="ds-kicker/)
    assert.match(source, /class="ds-heading/)
    assert.match(source, /class="ds-button ds-button-primary|class="ds-button ds-button-secondary/)
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|bg-gradient-to|radial-gradient|rounded-3xl|rounded-2xl|rounded-\[|tracking-\[|bg-white|bg-slate|border-slate|text-slate|shadow-(lg|xl|2xl)|console\.log|alert\(|confirm\(/)
  }

  assert.match(reportStudiosIndexSource, /<report-studio-workbench/)
  assert.match(reportStudiosIndexSource, /const studioWorkspaceView = ref/)
  assert.match(reportStudiosIndexSource, /const filteredTemplates = computed/)
  assert.match(reportStudiosIndexSource, /v-if="studioWorkspaceView === 'library'"/)
  assert.match(reportStudiosIndexSource, /aria-label="Áreas do estúdio documental"/)
  assert.match(reportStudiosIndexSource, /archiveForm\.delete\(route\('report-studios\.destroy'/)
  assert.match(fileManagerIndexSource, /<div class="pl-page space-y-6" data-template="queue">/)
  assert.match(fileManagerIndexSource, /<PageHeader title="Gestor documental" :trail="trail"/)
  assert.match(fileManagerIndexSource, /data-testid="document-manager-overview"/)
  assert.match(fileManagerIndexSource, /data-testid="upload-files-button"/)
  assert.match(fileManagerIndexSource, /<FolderTree /)
  assert.match(fileManagerIndexSource, /<UploadPanel v-if="uploading"/)
  assert.doesNotMatch(fileManagerIndexSource, /pl-facts/, 'the state cells already count the register')
  for (const source of [fileManagerIndexSource, fileManagerShowSource, fileManagerUploadSource, fileManagerViewerSource]) {
    assert.doesNotMatch(source, /ds-kicker|ds-command-surface|rounded-|shadow-|bg-white|bg-gradient-to|\bslate-|console\.log|alert\(|[^.]confirm\('/)
  }
  assert.match(fileManagerIndexSource, /<StateCells[\s\S]*?label="Estado documental"/)
  assert.match(fileManagerIndexSource, /data-testid="document-library-toolbar"/)
  assert.match(fileManagerIndexSource, /data-testid="document-search"/)
  assert.match(fileManagerIndexSource, /data-testid="document-register"/)
  assert.match(fileManagerShowSource, /data-template="dossier"/)
  assert.match(fileManagerShowSource, /<NextStepBar v-if="step"/)
  assert.match(fileManagerShowSource, /<RevisionViewer [\s\S]*?<RevisionList v-if="can.read"/)
  // A laboratory's document is only ever shown by the laboratory's own server.
  assert.doesNotMatch(fileManagerViewerSource, /https?:\/\/|officeapps/)
})

test('trade certificate indexes share one controlled border-workflow register', () => {
  assert.match(importCertificatesIndexSource, /<TradeCertificateRegister v-bind="props" kind="import"/)
  assert.match(exportCertificatesIndexSource, /<TradeCertificateRegister v-bind="props" kind="export"/)

  for (const source of [importCertificatesIndexSource, exportCertificatesIndexSource, tradeCertificateRegisterSource]) {
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|bg-gradient-to|radial-gradient|rounded-3xl|rounded-2xl|rounded-\[|tracking-\[|bg-white|bg-slate|border-slate|text-slate|shadow-(lg|xl|2xl)|console\.log|alert\(|confirm\(/)
  }

  assert.match(tradeCertificateRegisterSource, /<div class="pl-page space-y-6">/)
  assert.match(tradeCertificateRegisterSource, /<PageHeader :title="trans\(`\$\{config\.translationPrefix\}\.page_title`\)"/)
  assert.match(tradeCertificateRegisterSource, /<RecordsTable/)
  assert.match(tradeCertificateRegisterSource, /<ConfirmDialog/)
  assert.match(tradeCertificateRegisterSource, /hasPermission\(`add_\$\{config\.permissionKey\}`\)/)
  assert.match(tradeCertificateRegisterSource, /destroyUrl: \(\) => route\(`\$\{config\.value\.routePrefix\}\.destroy`\)/)
  assert.match(tradeCertificateRegisterSource, /restoreUrl: \(\) => route\(`\$\{config\.value\.routePrefix\}\.restore`\)/)
  assert.match(tradeCertificateRegisterSource, /:archive-handler="archiveRecord"/)
  assert.match(tradeCertificateRegisterSource, /<ArchiveMutationFeedback/)
  assert.match(tradeCertificateRegisterSource, /#cell-cert_no/)
  assert.match(tradeCertificateRegisterSource, /#cell-country_origin/)
  assert.match(tradeCertificateRegisterSource, /#cell-importer/)
  assert.match(tradeCertificateRegisterSource, /#cell-exporter/)
  assert.match(tradeCertificateRegisterSource, /#cell-date=.*formatDate\(value\)/)
  assert.match(tradeCertificateRegisterSource, /props\.query\.filter === "trashed"/)
  assert.doesNotMatch(tradeCertificateRegisterSource, /Certificado controlado|Activos nesta página/)
})

test('trade certificate details share one governed lifecycle surface', () => {
  assert.match(importCertificatesShowSource, /<TradeCertificateDetail kind="import" :record="record"/)
  assert.match(exportCertificatesShowSource, /<TradeCertificateDetail kind="export" :record="record"/)

  for (const source of [importCertificatesShowSource, exportCertificatesShowSource, tradeCertificateDetailSource]) {
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|bg-gradient-to|radial-gradient|rounded-3xl|rounded-2xl|rounded-\[|tracking-\[|bg-white|bg-slate|border-slate|text-slate|shadow-(lg|xl|2xl)|console\.log|alert\(|confirm\(|send-email|duplicate/)
  }

  assert.match(tradeCertificateDetailSource, /<div class="pl-page space-y-6">/)
  assert.match(tradeCertificateDetailSource, /Partes e percurso/)
  assert.match(tradeCertificateDetailSource, /Produtos certificados/)
  assert.match(tradeCertificateDetailSource, /Ciclo documental/)
  assert.match(tradeCertificateDetailSource, /hasPermission\(`edit_\$\{config\.value\.permissionKey\}`\)/)
  assert.match(tradeCertificateDetailSource, /route\(`\$\{config\.value\.routePrefix\}\.getPDF`/)
  assert.match(tradeCertificateDetailSource, /route\(`\$\{config\.value\.routePrefix\}\.getIssueInvoiceModal`/)
})

test('trade certificate editors share one sectioned border-control workflow', () => {
  assert.match(importCertificatesCreateSource, /<TradeCertificateForm kind="import"/)
  assert.match(importCertificatesEditSource, /<TradeCertificateForm kind="import" :record="record"/)
  assert.match(exportCertificatesCreateSource, /<TradeCertificateForm kind="export"/)
  assert.match(exportCertificatesEditSource, /<TradeCertificateForm kind="export" :record="record"/)

  for (const source of [
    importCertificatesCreateSource,
    importCertificatesEditSource,
    exportCertificatesCreateSource,
    exportCertificatesEditSource,
    tradeCertificateFormSource,
  ]) {
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|bg-gradient-to|radial-gradient|rounded-3xl|rounded-2xl|rounded-\[|tracking-\[|bg-white|bg-slate|border-slate|text-slate|shadow-(lg|xl|2xl)|console\.log|alert\(|confirm\(|<style/)
  }

  assert.match(tradeCertificateFormSource, /class="min-w-0 space-y-6 overflow-x-clip"/)
  assert.match(tradeCertificateFormSource, /Identificação e responsabilidade/)
  assert.match(tradeCertificateFormSource, /Partes comerciais/)
  assert.match(tradeCertificateFormSource, /Percurso logístico/)
  assert.match(tradeCertificateFormSource, /Produtos certificados/)
  assert.doesNotMatch(tradeCertificateFormSource, /form\.transform|form\.invoice_id|form\.invoiced|loadInvoices/)
  assert.match(tradeCertificateFormSource, /Estado de facturação/)
  assert.match(tradeCertificateFormSource, /form\.put\(route/)
  assert.match(tradeCertificateFormSource, /form\.post\(route/)
  assert.doesNotMatch(tradeCertificateFormSource, /type="file"/)
})

test('vehicle registry uses a fleet-focused operational drawer', () => {
  assert.match(vehiclesIndexSource, /<PageHeader title="Viaturas operacionais"/)
  assert.match(vehiclesIndexSource, /<RecordsTable/)
  assert.match(vehiclesIndexSource, /<SlideOver/)
  assert.match(vehiclesIndexSource, /:load-options="loadCategories"/)
  assert.match(vehiclesIndexSource, /:load-options="loadDepartments"/)
  assert.match(vehiclesIndexSource, /form\.processing \|\| !form\.isDirty/)
  assert.match(vehiclesIndexSource, /<ConfirmDialog/)
  assert.doesNotMatch(vehiclesIndexSource, /commercialDocumentThemeClasses|TransitionRoot|showDeleteConfirmationSlideover|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|bg-blue-900|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(xl|2xl)|console\.log|alert\(|confirm\(/)
})

test('knowledge-base questions and answers share one governed content register', () => {
  assert.match(faqsIndexSource, /<KnowledgeRegistry kind="question"/)
  assert.match(faqAnswersIndexSource, /<KnowledgeRegistry kind="answer"/)

  for (const source of [faqsIndexSource, faqAnswersIndexSource, knowledgeRegistrySource]) {
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|TransitionRoot|showDeleteConfirmationSlideover|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|bg-blue-900|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(xl|2xl)|console\.log|alert\(|confirm\(/)
  }

  assert.match(knowledgeRegistrySource, /<PageHeader :title="config\.title" :lede="config\.description">/)
  assert.match(knowledgeRegistrySource, /<RecordsTable/)
  assert.match(knowledgeRegistrySource, /<SlideOver/)
  assert.match(knowledgeRegistrySource, /v-model="form\[config\.parentField\]"/)
  assert.match(knowledgeRegistrySource, /:load-options="loadParents"/)
  assert.match(knowledgeRegistrySource, /form\.processing \|\| !form\.isDirty/)
  assert.match(knowledgeRegistrySource, /<ConfirmDialog/)
})

test('analytical products share one matrix, pricing, and tax workflow', () => {
  for (const source of [productsIndexSource, productsCreateSource, productsEditSource, productFormSource]) {
    assert.match(source, /ds-|<ProductForm/)
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|v-motion|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|bg-blue-900|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(xl|2xl)|console\.log|alert\(|confirm\(/)
  }

  assert.match(productsIndexSource, /<RecordsTable/)
  assert.match(productsIndexSource, /<ConfirmDialog/)
  assert.match(productsCreateSource, /form\.post\(route\("products\.store"\)/)
  assert.match(productsEditSource, /form\.put\(route\("products\.update"/)
  assert.match(productFormSource, /<ToggleField id="product-charge-tax"/)
  assert.match(productFormSource, /<ToggleField id="product-withhold-tax"/)
  assert.match(productFormSource, /:load-options="loadMatrices"/)
  assert.match(productFormSource, /:load-options="loadExemptions"/)
  assert.match(productFormSource, /:load-options="loadTaxTypes"/)
  assert.match(productFormSource, /form\.processing \|\| !form\.isDirty/)
})

test('QMS compliance pages use application UI surfaces instead of legacy cards', () => {
  assert.match(qmsIndexSource, /<PageHeader title="Gestão da qualidade"/)
  assert.match(qmsIndexSource, /const rows = computed\(\(\) => agendaRows\(/)
  assert.match(qmsIndexSource, /const sections = computed\(\(\) => systemMap\(props\)\)/)
  assert.match(qmsIndexSource, /<LaboratorySetupGuide :coverage="coverage" :summary="summary"/)
  assert.doesNotMatch(qmsIndexSource, /bg-gradient-to|rounded-3xl|rounded-\[2rem\]|bg-white\/10/)

  assert.match(responsibilitiesSource, /<PageHeader title="Matriz de responsabilidades"/)
  assert.match(uncertaintySource, /<PageHeader title="Incerteza de medição"/)
  assert.match(responsibilityFormSource, /class="ds-checkbox"/)
  assert.match(uncertaintySourceFormSource, /class="ds-checkbox"/)
  assert.match(responsibilitiesSource, /<ConfirmDialog v-if="archiving" title="Arquivar actividade\?"/)
  assert.match(uncertaintySource, /<ConfirmDialog v-if="archiving" title="Arquivar fonte\?"/)
  // Closing a form with changes in hand asks first, in both registers.
  assert.match(formPanelSource, /v-if="asking"/)
  assert.match(formPanelSource, /:inert="asking"/)
  assert.match(formPanelSource, /:aria-describedby="`\$\{id\}-question`"/)
  assert.match(formPanelSource, /class="ds-button ds-button-danger"/)
  assert.match(formPanelSource, /:disabled="form.processing"/)
  assert.match(formPanelSource, /v-if="messages.length"[^>]*role="alert"/)
  for (const source of [responsibilityFormSource, uncertaintySourceFormSource]) {
    assert.match(source, /<FormPanel /)
    assert.match(source, /context_lab_id: props.labId/)
    assert.match(source, /revision: (?:props\.entry|given)\.revision/)
  }
  for (const source of [responsibilitiesSource, uncertaintySource]) {
    assert.match(source, /v-if="canManage"/)
    assert.match(source, /context_lab_id: record.lab_id, revision: record.revision/)
  }
  assert.match(responsibilityFormSource, /label="Em vigor até" type="date" :min="form.effective_from"/)
  assert.match(uncertaintySourceFormSource, /:error="form.errors.source_type"/)
  for (const source of [responsibilitiesSource, responsibilityFormSource, uncertaintySource, uncertaintyBudgetSource, uncertaintySourceFormSource]) {
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|rounded-3xl|rounded-2xl|bg-white p-6|bg-cyan-700|gradient/)
    for (const control of source.match(/<Base(?:Select|Input|Textarea)\b(?:"[^"]*"|[^>"])+>/g) ?? []) {
      assert.match(control, /\b(?:aria-)?label=|data-bare/)
    }
  }
})

test('inventory balance and movement pages use controlled LIMS register patterns', () => {
  for (const source of [inventoryIndexSource, inventoryShowSource, inventoryTransactionsIndexSource, inventoryTransactionsShowSource]) {
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|bg-blue-900|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-(xl|2xl)|console\.log|alert\(|confirm\(/)
  }
  for (const source of [inventoryTransactionsIndexSource, inventoryTransactionsShowSource]) {
    assert.match(source, /ds-panel/)
  }

  // The stock register and position are Plano pages: a queue and a dossier.
  assert.match(inventoryIndexSource, /<div class="pl-page" data-template="queue">/)
  assert.match(inventoryIndexSource, /<PageHeader :crumbs="\[\{ title: 'Inventário' \}, \{ title: 'Existências por armazém' \}\]"/)
  assert.doesNotMatch(inventoryIndexSource, /const metrics = computed|rounded-lg|ds-kicker|gestlab\.actions\.confirmation_dialog/)
  assert.match(inventoryIndexSource, /<RecordsTable/)
  assert.match(inventoryIndexSource, /<SlideOver/)
  assert.match(inventoryIndexSource, /route\('vap-inventory\.items\.show'/)
  assert.match(inventoryIndexSource, /class="ds-field"/)
  assert.match(inventoryIndexSource, /class="ds-button ds-button-primary"/)

  assert.match(inventoryShowSource, /<div class="pl-page" data-template="dossier">/)
  assert.match(inventoryShowSource, /class="pl-dossier-grid"/)
  assert.match(inventoryShowSource, /<NextStepBar>/)
  assert.match(inventoryShowSource, /<StatusChip :tone="stockStatus\.tone">/)
  assert.match(inventoryShowSource, /const stockStatus = computed/)
  assert.match(inventoryShowSource, /route\('vap-inventory\.items\.show'/)
  assert.doesNotMatch(inventoryShowSource, /inventory\.(increment|decrement)|ds-panel|rounded-|emerald-|amber-|red-50/)

  assert.match(inventoryTransactionsIndexSource, /model="immutable_itransactions"/)
  assert.match(inventoryTransactionsIndexSource, /:create-action="false"/)
  assert.match(inventoryTransactionsIndexSource, /route\('vap-inventory\.reports\.stock-movement'/)
  assert.doesNotMatch(inventoryTransactionsIndexSource, /useForm|form\.(post|put)|itransactions\.(store|update|destroy|restore)/)

  assert.match(inventoryTransactionsShowSource, /Cadeia de custódia/)
  assert.match(inventoryTransactionsShowSource, /formatDate/)
})

test('notification administration uses one traceable operational workflow', () => {
  const notificationSources = [
    notificationAdminHeaderSource,
    notificationDashboardSource,
    notificationIndexSource,
    notificationCreateSource,
    notificationShowSource,
    notificationAnalyticsSource,
  ]

  for (const source of notificationSources) {
    assert.match(source, /ds-|pl-/)
    assert.doesNotMatch(source, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|from-gray-50|to-gray-100|border-gray-300|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open/)
  }

  assert.match(notificationAdminHeaderSource, /class="pl-tab"/)
  assert.match(notificationDashboardSource, /Últimas mensagens emitidas/)
  assert.match(notificationIndexSource, /route\('notifications\.read'/)
  assert.match(notificationIndexSource, /route\('notifications\.unread'/)
  assert.match(notificationIndexSource, /<Pagination v-bind="notifications"/)
  assert.match(notificationCreateSource, /form\.post\(route\('admin\.notifications\.store'/)
  assert.match(notificationCreateSource, /Pré-visualização/)
  assert.match(notificationCreateSource, /Membros activos e verificados deste laboratório/)
  assert.doesNotMatch(notificationCreateSource, /notification-expiry|expires_at|scheduled_at/)
  assert.doesNotMatch(notificationCreateSource, /schedule_send = !form\.schedule_send/)
  assert.match(notificationShowSource, /<ConfirmDialog/)
  assert.match(notificationShowSource, /route\('notifications\.delete'/)
  assert.match(notificationAnalyticsSource, /Emissão e leitura por dia/)
  assert.match(notificationPresentationSource, /normalizeNotificationType/)
})

test('personal notifications use a compact operational inbox', () => {
  assert.match(personalNotificationInboxSource, /ds-/)
  assert.match(personalNotificationInboxSource, /<ConfirmDialog/)
  assert.match(personalNotificationInboxSource, /route\('notifications\.read-all'/)
  assert.match(personalNotificationInboxSource, /route\('notifications\.clear-read'/)
  assert.match(personalNotificationInboxSource, /route\('notifications\.clear-all'/)
  assert.match(personalNotificationInboxSource, /<Pagination v-if="pagination\.last_page > 1" v-bind="pagination"/)
  assert.doesNotMatch(personalNotificationInboxSource, /notification-settings|ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.open/)
})

test('Fortify authentication flows share a focused application shell', () => {
  const authenticationSources = [
    authExperienceShellSource,
    authRegisterSource + passwordFormSource,
    authForgotPasswordSource + passwordFormSource,
    authResetPasswordSource + passwordFormSource,
    authVerifyEmailSource + verificationFormSource,
    authConfirmPasswordSource + passwordFormSource,
    authTwoFactorChallengeSource + twoFactorFormSource,
  ]

  for (const source of authenticationSources) {
    assert.match(source, /ds-|pl-/)
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log/)
  }

  assert.match(authExperienceShellSource, /brandLabName/)
  assert.match(authRegisterSource, /<PasswordForm purpose="register" :commitment="commitment"/)
  assert.match(passwordFormSource, /endpoint: 'register\.store'/)
  assert.match(passwordFormSource, /const action = route\(endpoint\)/)
  assert.match(passwordFormSource, /name="terms" required/)
  assert.match(passwordFormSource, /\{\{ commitment \}\}/)
  for (const file of ['Register', 'Login2']) {
    assert.equal(existsSync(new URL(`../../resources/js/Pages/PortalAuth/${file}.vue`, import.meta.url)), false)
  }
  assert.match(authForgotPasswordSource, /<PasswordForm purpose="request" :status="status"/)
  assert.match(passwordFormSource, /endpoint: props\.portal \? 'portal\.password\.email' : 'password\.email'/)
  assert.match(passwordFormSource, /form\.post\(action,/)
  assert.match(passwordFormSource, /async function changeEmail\(\) \{\s+form\.email = ''\s+sent\.value = false/)
  assert.match(passwordFormSource, /form\.password !== form\.password_confirmation/)
  assert.match(passwordFormSource, /#recovery-status, #recovery-error/)
  assert.match(passwordFormSource, /token: props.token, email: props.email/)
  assert.doesNotMatch(passwordFormSource, /route\(\).params/)
  assert.match(authResetPasswordSource, /<PasswordForm purpose="reset" :token="token" :email="email"/)
  assert.match(passwordFormSource, /endpoint: props\.portal \? 'portal\.password\.update' : 'password\.update'/)
  assert.match(authVerifyEmailSource, /<VerificationForm :status="status"/)
  assert.match(verificationFormSource, /route\('verification\.send'\)/)
  assert.match(verificationFormSource, /status === 'verification-link-sent'/)
  assert.match(verificationFormSource, /route\('logout'\)/)
  assert.match(authConfirmPasswordSource, /<PasswordForm purpose="confirm"/)
  assert.match(passwordFormSource, /endpoint: props\.portal \? 'portal\.password\.confirm\.store' : 'password\.confirm\.store'/)
  assert.match(authTwoFactorChallengeSource, /<TwoFactorForm \/>/)
  assert.match(twoFactorFormSource, /route\('two-factor\.login\.store'\)/)
  assert.match(twoFactorFormSource, /form\.reset\(\)\.clearErrors\(\)/)
  assert.match(twoFactorFormSource, /autocomplete="one-time-code"/)
})

test('portal authentication flows preserve the portal guard and shared auth language', () => {
  const portalAuthenticationSources = [portalLoginSource + loginFormSource, portalForgotPasswordSource + passwordFormSource, portalResetPasswordSource + passwordFormSource, portalVerifyEmailSource + verificationFormSource, portalConfirmPasswordSource + passwordFormSource, portalTwoFactorChallengeSource + twoFactorFormSource]

  for (const source of portalAuthenticationSources) {
    if (/<(Password|Verification|TwoFactor)Form /.test(source)) {
      assert.match(source, /<(Password|Verification|TwoFactor)Form portal /)
      assert.match(source, /<AuthExperienceShell[\s\S]*:mode="portal \? 'portal' : 'staff'"/)
    } else {
      assert.match(source, /<AuthExperienceShell[\s\S]*mode="portal"/)
    }
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log/)
  }

  assert.match(portalForgotPasswordSource + passwordFormSource, /props\.portal \? 'portal\.password\.email'/)
  assert.match(loginFormSource, /route\('portal\.login\.store'/)
  assert.match(loginFormSource, /route\('portal\.passkeys\.login'/)
  assert.match(portalResetPasswordSource + passwordFormSource, /props\.portal \? 'portal\.password\.update'/)
  assert.match(verificationFormSource, /route\('portal\.verification\.send'/)
  assert.match(verificationFormSource, /route\('portal\.logout'/)
  assert.match(portalVerifyEmailSource, /<VerificationForm portal :status="status"/)
  assert.match(verificationFormSource, /:href="portal \? route\('portal\.logout'\) : route\('logout'\)"/)
  assert.doesNotMatch(portalVerifyEmailSource, /route\('logout'/)
  assert.match(portalConfirmPasswordSource + passwordFormSource, /props\.portal \? 'portal\.password\.confirm\.store'/)
  assert.match(portalTwoFactorChallengeSource, /<TwoFactorForm portal \/>/)
  assert.match(twoFactorFormSource, /route\('portal\.two-factor\.login\.store'/)
})

test('staff messaging uses a searchable communication register and sectioned forms', () => {
  for (const source of [messagesIndexSource, messagesCreateSource, messagesEditSource]) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log/)
  }

  assert.match(messagesIndexSource, /<Pagination v-bind="record\.meta"/)
  assert.match(messagesIndexSource, /router\.get\(route\('messages\.index'/)
  assert.match(messagesCreateSource, /form\.post\(route\('messages\.store'/)
  assert.match(messagesCreateSource, /accept="\.jpg,\.jpeg,\.png,\.pdf,\.docx,\.mp3,\.wav"/)
  assert.match(messagesEditSource, /_method: 'put'/)
  assert.match(messagesEditSource, /route\('messages\.update'/)
})

test('paid-service catalog shares one tax-aware commercial workflow', () => {
  for (const source of [paidServicesIndexSource, paidServicesCreateSource, paidServicesEditSource, paidServiceFormSource]) {
    assert.match(source, /ds-|<PageHeader :trail=/)
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log/)
  }

  assert.match(paidServicesIndexSource, /<RecordsTable/)
  assert.match(paidServicesIndexSource, /<ConfirmDialog/)
  assert.match(paidServicesCreateSource, /<PaidServiceForm :form="form"/)
  assert.match(paidServicesCreateSource, /form\.post\(route\('paidservices\.store'/)
  assert.match(paidServicesEditSource, /form\.put\(route\('paidservices\.update'/)
  assert.match(paidServiceFormSource, /<ToggleField id="paid-service-charge-tax"/)
  assert.match(paidServiceFormSource, /loadExemptions/)
  assert.match(paidServiceFormSource, /loadTaxTypes/)
})

test('boards use a compact operational work-management surface', () => {
  const boardSources = [
    boardsIndexSource,
    boardsShowSource,
    boardNameFormSource,
    cardListSource,
    cardListCreateFormSource,
    cardListItemSource,
    cardListItemCreateFormSource,
    cardListItemModalSource,
  ]

  for (const source of boardSources) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|bg-white|bg-slate|border-slate|text-slate|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log/)
  }

  assert.match(boardsIndexSource, /router\.get\(route\('boards\.destroy'/)
  assert.match(boardsIndexSource, /<confirm-dialog/)
  assert.match(boardsIndexSource, /id="board-form" class="mx-auto w-full max-w-3xl space-y-6 px-6 py-6 sm:px-8"/)
  assert.match(boardsIndexSource, /<IconPicker[\s\S]*v-model="form\.icon"[\s\S]*@picker-closed="isIconPickerOpen = false"/)
  assert.match(iconPickerSource, /emit\('update:modelValue', iconName\)/)
  assert.match(iconPickerSource, /<Teleport to="body">/)
  assert.match(iconPickerSource, /class="ds-modal-panel/)
  assert.match(iconPickerSource, /@close="closePicker"/)
  assert.match(iconPickerSource, /role="listbox"/)
  assert.doesNotMatch(iconPickerSource, /props\.open|open = false/)
  assert.match(boardsShowSource, /class="ds-command-surface overflow-hidden"/)
  assert.match(boardsShowSource, /<CardList\s+v-for="list in board\.lists"/)
  assert.match(boardsShowSource, /w-\[20\.5rem\]/)
  assert.match(cardListSource, /<VueDraggableNext/)
  assert.match(cardListSource, /handle="\.kanban-card-handle"/)
  assert.match(cardListSource, /ghost-class="opacity-30"/)
  assert.match(cardListSource, /route\('cards\.move'/)
  assert.match(cardListItemSource, /members\.slice\(0, 4\)/)
  assert.match(cardListItemSource, /UserGroupIcon/)
  assert.doesNotMatch(cardListSource, /rotate/)
  assert.match(cardListItemModalSource, /<Combobox/)
  assert.match(cardListItemModalSource, /class="ds-checkbox"/)
  assert.match(cardListItemModalSource, /router\.delete\(route\('cards\.destroy'/)
  assert.match(cardListItemModalSource, /<confirm-dialog/)
})

test('legacy source variants and playground artifacts cannot return', () => {
  const legacyFilePattern = /(?:^|[ _-])(?:old|oldest|original|simplified|copy)(?:[ ._-]|$)|(?:Index22|Index_2|Create_|ProposalShow_)\.vue$/i

  for (const directory of ['resources/js/', 'resources/images/', 'resources/views/']) {
    for (const file of collectFiles(new URL(`../../${directory}`, import.meta.url))) {
      const fileName = decodeURIComponent(file.pathname.split('/').at(-1))

      assert.doesNotMatch(fileName, legacyFilePattern, `Legacy source file remains: ${fileName}`)
    }
  }

  assert.equal(existsSync(new URL('../../config/backup_old.php', import.meta.url)), false)
  assert.equal(existsSync(new URL('../../resources/js/Components/tanstack-table.vue', import.meta.url)), false)
  assert.equal(existsSync(new URL('../../resources/js/Components/text-input.vue', import.meta.url)), false)
  assert.equal(existsSync(new URL('../../resources/js/Components/simple-select.vue', import.meta.url)), false)
  assert.equal(existsSync(new URL('../../resources/js/Shared/select-input.vue', import.meta.url)), false)
  assert.equal(existsSync(new URL('../../resources/js/Shared/combo-box.vue', import.meta.url)), false)
  assert.equal(existsSync(new URL('../../resources/js/Shared/multiple-select-input.vue', import.meta.url)), false)
  assert.equal(existsSync(new URL('../../resources/js/Shared/date-picker.vue', import.meta.url)), false)
  assert.equal(existsSync(new URL('../../resources/js/Pages/Welcome.vue', import.meta.url)), false)
})

test('operational reference registries share the governed catalog manager', () => {
  assert.equal(operationalReferenceCatalogSources.length, 15)

  for (const source of operationalReferenceCatalogSources) {
    assert.match(source, /<ReferenceCatalogManager/)
    assert.match(source, /route-prefix=/)
    assert.match(source, /route-parameter=/)
    assert.match(source, /permission-key=/)
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log/)
  }

  assert.match(operationalReferenceCatalogSources[10], /key: 'phone_code'/)
  assert.match(operationalReferenceCatalogSources[13], /key: 'compound_tax'.*type: 'toggle'/)
  assert.match(operationalReferenceCatalogSources[14], /key: 'swap_currency_symbol'.*type: 'toggle'/)
  assert.match(referenceCatalogManagerSource, /props\.extraFields\.map/)
  assert.match(referenceCatalogManagerSource, /<ToggleField/)
})

test('VAP laboratory directory uses organizational registry and dossier surfaces', () => {
  assert.equal(vapLabSources.length, 5)

  for (const [index, source] of vapLabSources.entries()) {
    if (![1, 2].includes(index)) {
      assert.match(source, /ds-/)
    }
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log|window\.location/)
  }

  assert.match(vapLabSources[0], /<Pagination v-if="labs\.data\.length" v-bind="labs"/)
  assert.match(vapLabSources[0], /<ConfirmDialog/)
  assert.match(vapLabSources[1], /<LabForm/)
  assert.match(vapLabSources[2], /<LabForm/)
  assert.match(vapLabSources[3], /lab\.technical_head/)
  assert.match(vapLabSources[4], /<Combobox/)
  assert.match(vapLabSources[4], /router\.visit\(route\('vap-labs\.labs\.index'/)
})

test('staff manual uses a compact Tailwind detail-screen structure', () => {
  assert.match(userHelpSource, /ds-/)
  assert.doesNotMatch(userHelpSource, /ModuleHero|ModuleCard|commercialDocumentThemeClasses|bg-gradient-to|radial-gradient|rounded-3xl|rounded-2xl|rounded-\[|from-blue-|from-purple-|bg-white|bg-slate|border-slate|text-slate|shadow-sm|#143d37|#d9b05f|#fffdf7|#ded3bf|v-motion|<style|confirm\(|alert\(|axios|console\.error|console\.log/)
  assert.match(userHelpSource, /lg:grid-cols-\[14rem_minmax\(0,1fr\)\]/)
  assert.match(userHelpSource, /aria-label="Secções do manual"/)
  assert.match(userHelpSource, /divide-y divide-\[var\(--ds-border\)\]/)
  assert.match(userHelpSource, /route\('users\.manual\.pdf'\)/)
  assert.match(userHelpSource, /route\('security'\)/)
  assert.doesNotMatch(userHelpSource, /<main/)
})

test('account settings use the Tailwind Plus divided settings-screen structure', () => {
  const accountSettingsSources = [
    profileSettingsSource,
    settingsSectionSource,
    profileInformationSource,
    profilePasswordSource,
    profileTwoFactorSource,
    passkeyManagementSource,
    profileSessionsSource,
    deleteUserSource,
    confirmsPasswordSource,
    signaturePadSource,
  ]

  for (const source of accountSettingsSources) {
    assert.match(source, /ds-/)
    assert.doesNotMatch(source, /commercialDocumentThemeClasses|bg-gradient-to|rounded-3xl|rounded-2xl|v-motion|<svg|axios|console\.error|console\.log/)
  }

  for (const source of [profileInformationSource, profilePasswordSource, profileTwoFactorSource, profileSessionsSource, deleteUserSource]) {
    assert.doesNotMatch(source, /FormSection|ActionSection/)
  }

  assert.match(profileSettingsSource, /lg:grid-cols-\[13rem_minmax\(0,1fr\)\]/)
  assert.match(profileSettingsSource, /divide-y divide-\[var\(--ds-border\)\]/)
  assert.match(profileSettingsSource, /<SettingsSection/)
  assert.match(settingsSectionSource, /lg:grid-cols-\[minmax\(0,14rem\)_minmax\(0,1fr\)\]/)
  assert.match(profileInformationSource, /router\.post\(route\('verification\.send'/)
  assert.match(profileInformationSource, /route\('users\.setsignature'/)
  assert.match(profilePasswordSource, /route\('user-password\.update'/)
  assert.match(profileTwoFactorSource, /route\('two-factor\.confirm'/)
  assert.match(profileTwoFactorSource, /route\('two-factor\.recovery-codes'/)
  assert.match(passkeyManagementSource, /<ConfirmDialog/)
  assert.match(profileSessionsSource, /route\('other-browser-sessions\.destroy'/)
  assert.match(deleteUserSource, /route\('current-user\.destroy'/)
  assert.match(confirmsPasswordSource, /route\('password\.confirm\.store'/)
  assert.match(signaturePadSource, /<ConfirmDialog/)
  assert.match(signaturePadSource, /<VPerfectSignature/)
  assert.doesNotMatch(signaturePadSource, /alert\(|setTimeout|bg-gradient-to|<style/)
  assert.match(appBladeSource, /meta name="csrf-token"/)
  assert.doesNotMatch(appBladeSource, /family=manrope/)
})

test('each app header reserves the logo space before the image loads', () => {
  const brand = readFileSync(new URL('../../resources/js/Components/brand/BrandMark.vue', import.meta.url), 'utf8')
  for (const source of [authExperienceShellSource, publicLandingSource, areaBarSource, portalLayoutSource]) {
    assert.match(source, /<BrandMark\b[^>]+:src=/)
    assert.doesNotMatch(source, /\/brand\/svg\/VAP_(Small|Master)/)
  }
  assert.match(brand, /<img v-if="src" :src="src" alt=""/)
  assert.equal(brand.match(/<img [^>]*alt=""/g)?.length, 3)
  assert.match(publicLandingSource, /:aria-label="brandName \+ ' · Página inicial'"/)
  assert.match(areaBarSource, /class="pl-brand" :aria-label="[^"]*appName/)
  assert.match(portalLayoutSource, /<BrandMark [^>]*\/>[\s\S]*sr-only sm:not-sr-only[\s\S]*{{ brandAppName }}/)
  assert.match(brand, /aspect-ratio:\s*910\s*\/\s*385/)
  assert.match(brand, /object-fit:\s*contain/)
  assert.match(appCss, /\.auth-brand \.brand-mark[^{]*\{\s*max-width: 48px;/)
  assert.match(publicLandingSource, /\.landing-logo \.brand-mark[^{]*\{\s*max-width: 48px;/)
})

test('public landing presents the LIMS as a professional laboratory control surface', () => {
  assert.equal(existsSync(publicLandingHero), true)
  assert.match(authExperienceShellSource, /<WellPlate ref="plate" :scene="scene"/)
  assert.match(publicLandingSource, /<WellPlate v-if="!flat" :scene="stage"/)
  assert.match(publicLandingSource, /<WellPlate :scene="doors\.client\[/)
  assert.match(publicLandingSource, /<WellPlate :scene="doors\.staff\[/)
  assert.match(publicLandingSource, /Da recepção da amostra ao certificado/)
  assert.match(publicLandingSource, /class="[^"]*operations-readout[^"]*"/)
  assert.match(publicLandingSource, /id: 'workflow'/)
  assert.match(publicLandingSource, /id: 'control'/)
  assert.match(publicLandingSource, /id: 'quality'/)
  assert.match(publicLandingSource, /id: 'documents'/)
  assert.match(publicLandingSource, /mobileNavigationOpen/)
  assert.match(publicLandingSource, /publicMetrics/)
  assert.match(publicLandingSource, /<dl v-if="metrics" class="operations-readout"/)
  assert.match(publicLandingSource, /const branding = computed\(\(\) => page.props.settings\)/)
  assert.match(publicLandingSource, /metric.count == null .*number.format\(metric.count\)/)
  assert.match(publicLandingSource, /:id="item.id"/)
  assert.match(publicLandingSource, /aria-controls="landing-navigation"/)
  assert.doesNotMatch(publicLandingSource, /gradient\(|Pronto|em tempo real|3 pendentes|liveWorkflow/)
  assert.match(publicLandingSource, /@lucide\/vue/)
  assert.match(publicLandingSource, /@media \(prefers-reduced-motion: reduce\)/)
  assert.doesNotMatch(publicLandingSource, /rounded-\[3rem\]|rounded-\[2\.5rem\]|blur-3xl|laboratory-grid|mask-line|chartPoints/)
})

test('application UI consistently inherits the laboratory workspace typeface', () => {
  assert.match(appCss, /--font-sans: var\(--pl-sans\)/)
  assert.match(appCss, /--font-mono: var\(--pl-mono\)/)
  assert.doesNotMatch(appBladeSource, /family=manrope/)
  assert.match(publicLandingSource, /font-family: var\(--font-sans\)/)
  assert.doesNotMatch(publicLandingSource, /fonts\.bunny\.net\/css\?family=manrope|font-family: "Manrope"/)
  assert.match(appCss, /\.ds-calendar \{[^}]*font: 500 var\(--type-body\)\/1\.4 var\(--pl-sans\)/)
})

test('white-label fallbacks remain neutral across the application and generated documents', () => {
  assert.doesNotMatch(appBladeSource, /sncqa_logo/)
  assert.doesNotMatch(appBootstrapSource, /Gestlab V3/)
  assert.doesNotMatch(portalLayoutSource, /sncqa_logo/)
  // Documents print the configured logo or none: never a bundled mark or made-up initials.
  assert.doesNotMatch(controlledDocumentSource, /sncqa_logo|brandLogoInitials/)
  assert.match(controlledDocumentSource, /public static function laboratoryLogoHtml\(GeneralSettings \$settings\): string/)

  assert.match(premiumDocumentStyleSource, /BrandTheme::documentAccent\(\$documentBrandSettings\)/)
  assert.match(premiumDocumentStyleSource, /app_secondary_color/)
  assert.match(premiumDocumentStyleSource, /app_accent_color/)
  // The earlier per-document PDF views, with their own letterheads and logos, are gone:
  // every document is drawn by the controlled-document system.
  for (const path of [
    'PDFs/analysisreport.blade.php', 'PDFs/analysisreport_new_model.blade.php', 'PDFs/includes/analysisreport/',
    'PDFs/invoice.blade.php', 'PDFs/quote.blade.php', 'PDFs/receipt.blade.php', 'PDFs/creditnote.blade.php',
    'PDFs/proposal.blade.php', 'PDFs/export_certificate.blade.php', 'PDFs/import_certificate.blade.php',
    'PDFs/partials/document-letterhead.blade.php', 'PDFs/partials/brand-logo.blade.php', 'proposals/pdf.blade.php',
  ]) {
    assert.equal(existsSync(new URL(`../../resources/views/${path}`, import.meta.url)), false, path)
  }
  assert.equal(existsSync(new URL('../../resources/views/PDFs/partials/controlled-layout.blade.php', import.meta.url)), true)
})

test('every page with a page header names its browser tab', () => {
  const layoutSource = readFileSync(new URL('../../resources/js/Shared/Layouts/Layout.vue', import.meta.url), 'utf8')
  const pageHeaderSource = readFileSync(new URL('../../resources/js/Components/plano/PageHeader.vue', import.meta.url), 'utf8')

  // The header hands its title to the shell, which renders it before the page: a page's own Head still wins.
  assert.match(pageHeaderSource, /watch\(\(\) => props\.title, \(title\) => shell\?\.setTitle\?\.\(title\), \{ immediate: true \}\)/)
  assert.match(layoutSource, /setTitle: \(title\) => \{ headerTitle\.value = String\(title \|\| ''\) \}/)
  assert.match(layoutSource, /<div class="lims-app-shell pl-shell"[^>]*>\s*<!--[^>]*-->\s*<Head v-if="headerTitle" :title="headerTitle" \/>/)
  // Leaving a page clears the title it gave, so the next page never inherits it.
  assert.match(layoutSource, /if \(pageHeaders\.value === 0\) headerTitle\.value = ''/)
})

test('all Vue templates compile and every expression resolves in the component or the app', async () => {
  const { parse, compileScript, compileTemplate } = await import('@vue/compiler-sfc')
  const root = new URL('../../resources/js/', import.meta.url)
  const globals = new Set(['route', '$t', '$tChoice', '$page', '$slots', '$attrs', '$emit', '$refs', '$el', '$root', '$props', '$options', '$nextTick'])
  const problems = []
  for (const filename of readdirSync(root, { recursive: true }).filter(path => path.endsWith('.vue'))) {
    const source = readFileSync(new URL(filename, root), 'utf8')
    const { descriptor, errors } = parse(source, { filename })
    assert.doesNotMatch(source.replace("riskTokens.push('linear-gradient();')", ''), /(?:radial|linear|conic)-gradient\(|bg-(?:gradient|linear)-to-/, filename)
    assert.doesNotMatch(descriptor.template?.content ?? '', /text-\[[.\d]+(?:px|rem)\]|(?:text|bg|border)-\[#[\da-f]+\]/i, filename)
    assert.deepEqual(errors, [], filename)
    if (!descriptor.template) continue
    const bindings = descriptor.script || descriptor.scriptSetup ? compileScript(descriptor, { id: filename }).bindings : {}
    const template = compileTemplate({
      id: filename, filename, source: descriptor.template.content, isProd: true, compilerOptions: { bindingMetadata: bindings },
    })
    assert.deepEqual(template.errors, [], filename)
    const names = new Set(Array.from(template.code.matchAll(/\b_ctx\.([\w$]+)/g), match => match[1]))
    for (const name of names) {
      if (!globals.has(name)) problems.push(filename + ' uses an undefined ' + name)
    }
  }
  assert.deepEqual(problems, [])
})

test('all default colours and traditional utility names derive from five colours and two explicit scales', () => {
  assert.deepEqual([...new Set(appCss.match(/#[\da-f]{6}\b/gi))].sort(), ['#061f46', '#0757b5', '#176b43', '#b42332', '#ffffff'])
  assert.deepEqual([...appCss.matchAll(/--type-\w+: ([.\d]+)rem;/g)].map(match => Number(match[1]) * 16), [12, 14, 16, 20, 24, 32, 48])
  assert.doesNotMatch(appCss, /\bfont(?:-size)?:\s*(?:\d{3}\s+)?[\d.]+px\b/)
  assert.deepEqual([...appCss.matchAll(/--space-\d+: ([.\d]+)rem;/g)].map(match => Number(match[1]) * 16), [4, 8, 12, 16, 20, 24, 32, 40, 48, 64])
  assert.doesNotMatch(appCss, /(?:radial|linear|conic)-gradient\(|\brgb\(\d+ /)
  const utilities = readFileSync(new URL('../../tailwind.config.js', import.meta.url), 'utf8')
  assert.doesNotMatch(utilities, /#[\da-f]{6}\b/i)
  for (const token of ['paper', 'ink', 'action', 'success', 'critical']) assert.ok(utilities.includes('var(--' + token + ')'))
  assert.doesNotMatch(readFileSync(new URL('../../resources/views/PDFs/sample_labels.blade.php', import.meta.url), 'utf8'), /gradient\(/)
})

test('both renderer selectors announce their selection and keep the paired text and background tokens', () => {
  const studio = readFileSync(new URL('../../resources/js/Components/report-studio/studio-workbench.vue', import.meta.url), 'utf8')
  assert.equal(studio.match(/class="studio-renderer-card"\s+:aria-pressed="props\.form\.renderer === option\.value"/g)?.length, 2)
  assert.match(studio, /\.studio-renderer-card--active \{\s+background: var\(--pl-accent\);[\s\S]*color: var\(--pl-accent-ink\)/)
  assert.match(studio, /\.studio-output-eyebrow \{\s+color: var\(--pl-accent-text\)/)
})

test('revision history preserves zero values, local time and explicit operational states', () => {
  assert.equal(revisionValue('approved_value', 0), '0')
  assert.equal(revisionValue('status', false), 'Não')
  assert.equal(revisionValue('obs', null), '—')
  assert.equal(revisionValue('change_type', 'WITHDRAWN'), 'Retirada')
  assert.equal(revisionValue('change_type', 'correction'), 'Correcção')
  assert.equal(revisionValue('change_type', 'REISSUED'), 'Reemissão')
  assert.equal(revisionValue('risk_assessment', 'CRITICAL'), 'Crítico')
  assert.equal(revisionValue('changed_fields', ['obs', 'extra_data']), 'Observações, Dados adicionais')
  assert.match(revisionValue('timestamp', '2026-12-15T23:15:00Z'), /00:15/)
  assert.deepEqual(auditValues({ properties: { lab_id: 3 }, attribute_changes: { attributes: { status: 'VALID' }, old: { status: 'DRAFT' } } }),
    { lab_id: 3, attributes: { status: 'VALID' }, old: { status: 'DRAFT' } })
  assert.deepEqual(auditValues({ properties: { reason: 'x' }, attribute_changes: null }), { reason: 'x' })
  assert.deepEqual(auditValues({ properties: null }), {})
  assert.match(isoRevisionAuditTrailSource, /v-for="\(value, key\) in auditValues\(log\)"/)
  assert.equal(revisionValue('metadata', { obs: 'Viana' }), '{"obs":"Viana"}')
})

test('the shared decision dialog occupies the same viewport as its focus boundary', () => {
  const source = readFileSync(new URL('../../resources/js/Components/confirm-dialog.vue', import.meta.url), 'utf8')
  assert.match(source, /<Dialog as="div" class="fixed inset-0 z-50" @close="cancelDialog"/)
  assert.match(source, /absolute inset-0 z-10 overflow-y-auto/)
})

test('forms that edit records start from what is stored, not from an unsaved draft of the browser history', () => {
  const root = new URL('../../resources/js/Pages/', import.meta.url)
  const remembered = readdirSync(root, { recursive: true })
    .filter(path => path.endsWith('.vue') && !path.endsWith('Create.vue'))
    .filter(path => /useForm\(\s*["'`]/.test(readFileSync(new URL(path, root), 'utf8')))

  assert.deepEqual(remembered, [])
})

test('deleted laboratories can be listed and restored by whoever manages them', () => {
  const [index] = vapLabSources
  assert.match(index, /v-if="canManage" class="pl-segmented"/)
  assert.match(index, /status: status\.value === 'deleted' \? 'deleted' : undefined/)
  assert.match(index, /v-if="lab\.deleted_at"[\s\S]*?@click="restoreLab\(lab\)"/)
  assert.match(index, /router\.post\(route\('vap-labs\.labs\.restore', lab\.id\)/)
})
