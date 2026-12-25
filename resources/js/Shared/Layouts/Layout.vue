<template>
  <div class="lims-app-shell pl-shell" :data-theme-preset="themePreset">
    <!-- The page header names the browser tab; a page's own Head, rendered after this one, still wins. -->
    <Head v-if="headerTitle" :title="headerTitle" />
    <a class="pl-skip" href="#main-content">Saltar para o conteúdo</a>
    <backend-modal v-if="page.props._modal?.component" />
    <ToastList />
    <SessionWarning />

    <div v-if="impersonation" class="ds-impersonation-banner relative z-[60] flex flex-wrap items-center justify-center gap-3 px-4 py-2">
      <span>{{ trans('gestlab.general.labels.impersonation.title') }} · {{ trans('gestlab.general.labels.impersonation.description') }} {{ auth?.user?.name }}</span>
      <button type="button" class="ds-button ds-button-ghost h-7 min-h-7 text-[var(--pl-bg)]" @click="router.post(route('users.stopimpersonating'), {}, { preserveState: false, replace: true })">
        {{ trans('gestlab.general.buttons.leave_impersonation') }}
      </button>
    </div>

    <area-bar
      :areas="navAreas"
      :active-area-key="activeAreaKey"
      :unread-count="unreadNotificationCount"
      :is-dark="isDark"
      :can-manage-branding="Boolean(activeLab?.can_manage_branding)"
      @open-command-palette="openCommandPalette"
      @open-menu="sidebarOpen = true"
      @toggle-theme="toggleTheme"
      @switch-language="switchLanguage"
      @open-branding="openBranding"
    />

    <div class="pl-body">
      <aside id="area-column" class="pl-side" :aria-label="activeArea?.label || 'Navegação'">
        <app-sidebar :areas="navAreas" :active-area-key="activeAreaKey" />
      </aside>

      <main ref="stageContent" class="pl-main" id="main-content" tabindex="-1" :data-template="pageTemplate">
        <Link v-if="page.props.fromGuide" :href="route('users.guide')" class="pl-acc flex min-h-12 items-center gap-2 bg-[var(--pl-layer)] px-4 text-sm sm:px-8">
          <ArrowLeft class="size-4" aria-hidden="true" />Voltar a Primeiros passos
        </Link>
        <nav v-if="!ownsCanvas" class="pl-crumbs pl-page-crumbs" aria-label="Localização">
          <template v-for="(crumb, index) in crumbs" :key="`${crumb.title}-${index}`">
            <span v-if="index" aria-hidden="true">/</span>
            <Link v-if="crumb.url && !crumb.current" :href="crumb.url">{{ crumb.title }}</Link>
            <span v-else :aria-current="crumb.current ? 'page' : undefined">{{ crumb.title }}</span>
          </template>
        </nav>
        <div :class="{ 'lims-backoffice-content': !ownsCanvas }" :data-module-family="moduleFamily">
          <slot />
        </div>
      </main>
    </div>

    <!-- Below 768px the areas move to a bottom bar of five: four areas (the current
         one always among them) and the menu, which holds every area and page. -->
    <nav class="pl-bottom" aria-label="Áreas">
      <Link
        v-for="area in phoneAreas"
        :key="area.key"
        :href="area.href"
        class="pl-bottom-item"
        :aria-current="area.key === activeAreaKey ? 'page' : undefined"
      >
        <component :is="areaGlyphs[area.key]?.icon" aria-hidden="true" />
        <span>{{ areaGlyphs[area.key]?.short ?? area.label }}</span>
        <span v-if="areaGlyphs[area.key]?.short && areaGlyphs[area.key].short !== area.label" class="sr-only">{{ area.label }}</span>
      </Link>
      <button type="button" class="pl-bottom-item" aria-controls="area-drawer" @click="sidebarOpen = true" :aria-expanded="sidebarOpen">
        <MenuIcon aria-hidden="true" />
        <span>Menu</span>
      </button>
    </nav>

    <TransitionRoot as="template" :show="sidebarOpen">
      <Dialog as="div" aria-label="Menu de navegação" class="relative z-50" @close="sidebarOpen = false">
        <TransitionChild as="template" enter="transition-opacity duration-200 ease-out" enter-from="opacity-0" enter-to="opacity-100" leave="transition-opacity duration-150 ease-out" leave-from="opacity-100" leave-to="opacity-0">
          <div class="ds-modal-backdrop fixed inset-0" />
        </TransitionChild>
        <div class="fixed inset-0 flex">
          <TransitionChild as="template" enter="transition-transform duration-[220ms] ease-[cubic-bezier(0.32,0.72,0,1)]" enter-from="-translate-x-full" enter-to="translate-x-0" leave="transition-transform duration-150 ease-[cubic-bezier(0.32,0.72,0,1)]" leave-from="translate-x-0" leave-to="-translate-x-full">
            <DialogPanel id="area-drawer" class="pl-drawer">
              <app-sidebar
                mobile
                :areas="navAreas"
                :active-area-key="activeAreaKey"
                @close="sidebarOpen = false"
                @navigate="sidebarOpen = false"
              />
            </DialogPanel>
          </TransitionChild>
        </div>
      </Dialog>
    </TransitionRoot>

    <Dialog :open="brandingOpen" class="relative z-[80]" @close="brandingOpen = false">
      <div class="ds-modal-backdrop fixed inset-0" aria-hidden="true" />
      <div class="fixed inset-0 flex items-center justify-center p-4"><DialogPanel class="ds-modal-panel w-full max-w-md p-6">
        <DialogTitle class="pl-d3">Selo do laboratório</DialogTitle>
        <p class="mt-2 text-sm leading-6 text-[var(--pl-muted)]">{{ activeLab?.name }}. A cor identifica o laboratório no seu selo da coluna; acções e estados mantêm as cores VAP.</p>
        <form class="mt-5 space-y-4" @submit.prevent="saveBranding">
          <div class="flex items-center justify-between gap-4 border border-[var(--pl-line)] px-4 py-3">
            <div>
              <p class="pl-k">Cor do selo</p>
              <p class="mt-2 font-mono text-xs uppercase text-[var(--pl-faint)]">{{ brandingForm.primary_color }}</p>
            </div>
            <ColorInput v-model="brandingForm.primary_color" aria-label="Cor do selo" />
          </div>
          <p v-if="brandingForm.errors.primary_color" class="ds-field-error" role="alert">{{ brandingForm.errors.primary_color }}</p>
          <p class="text-xs text-[var(--pl-faint)]">{{ activeLab?.inherited_color ? 'Actualmente herdada da rede.' : 'Cor própria deste laboratório.' }}</p>
          <div class="flex flex-wrap justify-end gap-2 pt-1"><button type="button" class="ds-button ds-button-ghost mr-auto" :disabled="brandingForm.processing" @click="saveBranding(true)">Herdar da rede</button><button type="button" class="ds-button ds-button-quiet" @click="brandingOpen = false">Cancelar</button><button type="submit" class="ds-button ds-button-primary" :disabled="brandingForm.processing">{{ brandingForm.processing ? 'A guardar…' : 'Guardar' }}</button></div>
        </form>
      </DialogPanel></div>
    </Dialog>

    <!-- Opened from the keyboard many times a day: it appears at once, without choreography. -->
    <Dialog :open="commandPaletteOpen" aria-label="Procurar módulos e registos" as="div" class="relative z-[70]" @close="commandPaletteOpen = false">
      <div class="ds-modal-backdrop fixed inset-0" aria-hidden="true" />
      <div class="fixed inset-0 z-[70] overflow-y-auto p-4 sm:p-8 md:p-16">
        <DialogPanel class="ds-command-palette mx-auto max-w-xl overflow-hidden">
          <div class="flex items-center gap-3 border-b border-[var(--pl-line)] px-4">
            <MagnifyingGlassIcon class="h-4 w-4 shrink-0 text-[var(--pl-faint)]" aria-hidden="true" />
            <BaseInput ref="commandPaletteInput" v-model="commandPaletteQuery" type="search" data-bare class="h-12 min-w-0 flex-1 border-0 bg-transparent px-0 text-sm text-[var(--pl-fg)] outline-none placeholder:text-[var(--pl-faint)] focus:ring-0" placeholder="Código de amostra, certificado, cliente ou módulo…" aria-label="Procurar módulos e registos" role="combobox" aria-expanded="true" aria-controls="command-palette-results" :aria-activedescendant="activeCommand ? `command-${activeCommandIndex}` : undefined" @keydown.enter.prevent="activateCommandPaletteResult" @keydown.down.prevent="moveCommandSelection(1)" @keydown.up.prevent="moveCommandSelection(-1)" />
            <kbd class="pl-kbd hidden sm:block">Esc</kbd>
            <button class="ds-icon-button sm:hidden" type="button" aria-label="Fechar procura" @click="commandPaletteOpen = false"><X aria-hidden="true" /></button>
          </div>
          <div id="command-palette-results" ref="commandPaletteResults" class="max-h-[60vh] overflow-y-auto p-1 sm:max-h-[26rem]" role="listbox" aria-label="Resultados">
            <template v-if="filteredCommandGroups.length">
              <section v-for="group in filteredCommandGroups" :key="group.label">
                <p class="pl-menu-heading">{{ group.label }}</p>
                <button v-for="command in group.items" :id="`command-${command.index}`" :key="`${group.label}-${command.href}-${command.label}`" type="button" tabindex="-1" role="option" class="ds-command-palette-item" :aria-selected="command.index === activeCommandIndex" @click="visitCommand(command)" @mousemove="activeCommandIndex = command.index">
                  <span class="min-w-0 flex-1 wrap-anywhere text-left">{{ command.label }}</span>
                  <span v-if="command.path" class="min-w-0 wrap-anywhere text-left text-xs text-[var(--pl-muted)] sm:max-w-64 sm:text-right" :class="{ 'hidden font-mono sm:block': !command.record }">{{ command.path }}</span>
                </button>
              </section>
            </template>
            <div v-else-if="recordSearch.searching.value" class="px-6 py-12 text-center" role="status">
              <p class="pl-k">A procurar registos…</p>
            </div>
            <div v-else class="px-6 py-12 text-center">
              <p class="pl-k">Nada encontrado</p>
              <p class="mt-2 text-sm text-[var(--pl-muted)]">Procure por código de amostra, certificado, cliente ou nome de módulo.</p>
            </div>
          </div>
          <div class="flex min-h-10 flex-wrap items-center gap-4 border-t border-[var(--pl-line)] px-4 py-2">
            <span v-if="recordSearch.failed.value" class="pl-k text-[var(--pl-bad)]" role="alert">Procura de registos indisponível</span>
            <span v-else-if="recordSearch.searching.value && filteredCommandGroups.length" class="pl-k pl-faint" role="status">A procurar registos…</span>
            <span class="pl-k hidden items-center gap-2 sm:flex"><kbd class="pl-kbd">↑</kbd><kbd class="pl-kbd">↓</kbd>Navegar</span>
            <span class="pl-k hidden items-center gap-2 sm:flex"><kbd class="pl-kbd">↵</kbd>Abrir</span>
          </div>
        </DialogPanel>
      </div>
    </Dialog>
  </div>
</template>

<script setup>
import { computed, defineAsyncComponent, nextTick, provide, ref, watch, onMounted, onUnmounted } from 'vue'
import appSidebar from '../Navigation/app-sidebar.vue'
import areaBar from '../Navigation/area-bar.vue'
import ToastList from '@/Components/toast-list.vue'
import SessionWarning from '@/Components/SessionWarning.vue'
import {
  Dialog,
  DialogPanel,
  DialogTitle,
  TransitionChild,
  TransitionRoot,
} from '@headlessui/vue'
import { ArrowLeft, Menu as MenuIcon, Search as MagnifyingGlassIcon, X } from '@lucide/vue'
import { areaGlyphs, areaKeyForPath, bottomBarAreas, navigationAreas } from '@/Support/navigationAreas'
import { Head, Link, router, usePage, useForm } from '@inertiajs/vue3'
import { usePermission } from '@/Composables/usePermissions'
import { isThemeShortcut, useTheme } from '@/Composables/useTheme'
import { useRecordSearch } from '@/Composables/useRecordSearch'
import { trans, loadLanguageAsync } from 'laravel-vue-i18n'
import toast from '@/Stores/toast'
import { notificationInbox } from '@/lib/notificationInbox'
import { planoShellKey } from '@/Support/planoShell'

const { hasPermission, canReadCatalogue } = usePermission()

const props = defineProps({
  auth: Object,
  impersonation: Boolean,
})

const { isDark, toggle: toggleTheme } = useTheme(props.auth?.user?.theme, Boolean(props.auth?.user))
const backendModal = defineAsyncComponent(() => import('@/Components/backend-modal.vue'))
const page = usePage()
const unreadNotificationCount = ref(props.auth?.user?.unread_notification_count ?? 0)
const liveInbox = ref(null)
let inboxLocation = page.url
const settings = computed(() => page.props?.settings ?? {})
const laboratory = computed(() => page.props.laboratory ?? { labs: [], active_lab: null })
const activeLab = computed(() => laboratory.value.active_lab)
const brandingOpen = ref(false)
const brandingForm = useForm({ primary_color: '#0757b5' })
function openBranding() {
  brandingForm.primary_color = activeLab.value.primary_color
  brandingForm.clearErrors()
  brandingOpen.value = true
}
function saveBranding(inherit = false) {
  brandingForm.transform((data) => ({ primary_color: inherit === true ? null : data.primary_color }))
    .put(route('lab-branding.update', activeLab.value.id), { preserveScroll: true, onSuccess: () => { brandingOpen.value = false } })
}
const themePreset = computed(() => settings.value.theme_preset || 'corporate')
// Legacy form styling remains scoped while pages adopt the shared controls.
const legacyFamilies = {
  'integrations': ['/integration-hub'],
  'inventory': ['/vap-inventory', '/inventory', '/itemcategories', '/equipmentcategories', '/itemstatuses', '/iunits', '/itypes', '/ilocations', '/ideliveries', '/isuppliers', '/supplier-assessments', '/iwarehouses'],
  'sample-lifecycle': ['/laboratory-workflow', '/samples', '/vap-samples', '/directcollections', '/programmedcollections', '/analysis', '/counter-analysis', '/parameters', '/analysiscategories', '/profiles', '/matrixes', '/protocols', '/standards', '/nwps', '/units', '/temperatures', '/environmental-conditions', '/qualitycertificates', '/import-certificates', '/export-certificates', '/occurrence', '/vap-labs'],
  'commercial': ['/invoices', '/quotes', '/creditnotes', '/receipts', '/currencies', '/paymentcategories', '/discountcategories', '/taxtypes', '/taxexemptions', '/invoicecategories', '/vap-proposals', '/customers', '/customercategories', '/contactcategories', '/warehouses'],
  'operations': ['/products', '/phytosanitary-products', '/paid-services', '/transportcategories', '/vehicles', '/faq', '/contractguides', '/collection', '/packagingcategories', '/customerrequest', '/countries'],
  'admin': ['/file-manager', '/users', '/departments', '/general-settings', '/roles', '/permissions', '/security', '/agents', '/system-activity', '/system-backups'],
}
const moduleFamily = computed(() => Object.keys(legacyFamilies)
  .find(family => legacyFamilies[family].some(prefix => page.url.startsWith(prefix))) ?? 'general')

const moduleFamilyLabels = {
  integrations: 'Integrações laboratoriais',
  inventory: 'Inventário',
  'sample-lifecycle': 'Ciclo de vida das amostras',
  commercial: 'Área comercial',
  operations: 'Operações de campo',
  admin: 'Administração',
  general: 'Laboratório',
}

const pageCrumbs = {
  LaboratoryWorkbench: 'Visão geral',
  'LabNetwork/Index': 'Rede de laboratórios',
  'VAPSamples/Queue': 'Amostras',
}

// The server describes where a page sits; pages without a trail fall back to their area.
const crumbs = computed(() => {
  const root = activeArea.value
    ? { title: activeArea.value.label, url: activeArea.value.href, current: false }
    : { title: activeLab.value?.name || settings.value.lab_name || 'Laboratório', url: route('dashboard'), current: false }

  if (pageCrumbs[page.component]) {
    return [root, { title: pageCrumbs[page.component], current: true }]
  }

  const trail = (page.props.breadcrumbs ?? []).filter((crumb) => crumb?.title)

  return trail.length
    ? [root, ...trail]
    : [root, { title: moduleFamilyLabels[moduleFamily.value] || moduleFamilyLabels.general, current: true }]
})

// --- Language ---
const switchLanguage = async (language) => {
  await loadLanguageAsync(language)
  router.post(route('language.store'), { language }, { preserveState: false, preserveScroll: true, replace: true })
}

// --- Navigation (shared with side-nav) ---
const exportHubPermissions = [
  'export_activity_log', 'export_customers', 'export_warehouses', 'export_products', 'export_parameters',
  'export_profiles', 'export_matrixes', 'export_invoices', 'export_quotes', 'export_credit_notes',
  'export_receipts', 'export_contract_guides', 'export_import_certificates', 'export_export_certificates',
  'export_quality_certificates', 'export_customer_requests', 'export_occurrences',
]
const canUseExportHub = computed(() => exportHubPermissions.some((permission) => hasPermission(permission))
  || ['view_analysis', 'view_results', 'view_samples', 'view_inventory', 'view_maintenance_tasks'].some((permission) => hasPermission(permission)))

const navigation = computed(() => [
  { title: 'Hoje', href: route('dashboard'), show: true },
  { title: 'gestlab.menu.laboratory_reports', href: route('laboratory-reports.index'), show: Boolean(activeLab.value) },
  { title: 'Indicadores', href: route('analytics.board'), show: Boolean(activeLab.value) },
  { title: 'gestlab.menu.notifications', href: route('notifications.index'), show: true, count: unreadNotificationCount.value },
  { title: 'Primeiros passos', href: route('users.guide'), show: true },
  { title: 'gestlab.menu.products', href: route('products.index'), show: hasPermission('view_products') },
  { title: 'gestlab.menu.phytosanitary_products', href: route('phytosanitary_products.index'), show: hasPermission('view_phytosanitary_products') },
  { title: 'gestlab.menu.paid_services', href: route('paidservices.index'), show: hasPermission('view_paid_services') },
  { title: 'gestlab.menu.trans_types', href: route('transportcategories.index'), show: hasPermission('view_trans_types') },
  { title: 'gestlab.menu.vehicles', href: route('vehicles.index'), show: hasPermission('view_vehicles') },
  { title: 'gestlab.menu.faq_categories', href: route('faqcategories.index'), show: hasPermission('view_faq_categories') },
  { title: 'gestlab.menu.faqs', href: route('faqs.index'), show: hasPermission('view_faqs') },
  { title: 'gestlab.menu.faq_answers', href: route('faqanswers.index'), show: hasPermission('view_faq_answers') },
  { title: 'gestlab.menu.contract_guides', href: route('contractguides.index'), show: hasPermission('view_contract_guides') },
  { title: 'gestlab.menu.direct_collections', href: route('directcollections.index'), show: hasPermission('view_direct_collections') },
  { title: 'gestlab.menu.programmed_collections', href: route('programmedcollections.index'), show: hasPermission('view_programmed_collections') },
  { title: 'gestlab.menu.collection_reasons', href: route('collectionreasons.index'), show: hasPermission('view_collection_reasons') },
  { title: 'gestlab.menu.result_categories', href: route('resultcategories.index'), show: hasPermission('view_result_categories') },
  { title: 'gestlab.menu.collaboration_categories', href: route('collectioncollaborations.index'), show: hasPermission('view_collaboration_categories') },
  { title: 'gestlab.menu.packaging_types', href: route('packagingcategories.index'), show: hasPermission('view_packaging_types') },
  { title: 'gestlab.menu.request_categories', href: route('customerrequestcategories.index'), show: hasPermission('view_request_categories') },
  { title: 'gestlab.menu.customer_requests', href: route('customerrequests.index'), show: hasPermission('view_customer_requests') },
  { title: 'gestlab.menu.collection_end_results', href: route('collectionendresults.index'), show: hasPermission('view_collection_end_results') },
  { title: 'gestlab.menu.countries', href: route('countries.index'), show: hasPermission('view_countries') },
  { title: 'gestlab.menu.customer_categories', href: route('customercategories.index'), show: hasPermission('view_customer_categories') },
  { title: 'gestlab.menu.contact_categories', href: route('contactcategories.index'), show: hasPermission('view_contact_categories') },
  { title: 'gestlab.menu.customers', href: route('customers.index'), show: hasPermission('view_customers') },
  { title: 'gestlab.menu.warehouses', href: route('warehouses.index'), show: hasPermission('view_warehouses') },
  { title: 'gestlab.menu.invoice_categories', href: route('invoicecategories.index'), show: hasPermission('view_invoice_categories') },
  { title: 'gestlab.menu.proposal_templates', href: route('vap-proposals.templates.index'), show: hasPermission('view_proposal_templates') },
  { title: 'gestlab.menu.proposals', href: route('vap-proposals.index'), show: hasPermission('view_proposals') },
  { title: 'gestlab.menu.invoices', href: route('invoices.index'), show: hasPermission('view_invoices') },
  { title: 'gestlab.menu.quotes', href: route('quotes.index'), show: hasPermission('view_quotes') },
  { title: 'gestlab.menu.credit_notes', href: route('creditnotes.index'), show: hasPermission('view_credit_notes') },
  { title: 'gestlab.menu.receipts', href: route('receipts.index'), show: hasPermission('view_receipts') },
  { title: 'gestlab.menu.currencies', href: route('currencies.index'), show: hasPermission('view_currencies') },
  { title: 'gestlab.menu.payment_categories', href: route('paymentcategories.index'), show: hasPermission('view_payment_categories') },
  { title: 'gestlab.menu.discount_categories', href: route('discountcategories.index'), show: hasPermission('view_discount_categories') },
  { title: 'gestlab.menu.tax_types', href: route('taxtypes.index'), show: hasPermission('view_tax_types') },
  { title: 'gestlab.menu.tax_exemptions', href: route('taxexemptions.index'), show: hasPermission('view_tax_exemptions') },
  { title: 'Consulta de NIF', href: route('customers.taxIdentification'), show: hasPermission('view_tax_exemptions') },
  { title: 'Fluxo laboratorial', href: route('laboratory-workflow.index'), show: hasPermission('view_proposals') || hasPermission('view_samples') || hasPermission('view_analysis') || hasPermission('view_quality_certificates') },
  { title: 'gestlab.menu.parameters', href: route('parameters.index'), show: hasPermission('view_parameters') },
  { title: 'gestlab.menu.analysis', href: route('analysis.index'), show: hasPermission('view_analysis') },
  { title: 'Dados laboratoriais', href: route('analysis.data-exports.index'), show: hasPermission('view_analysis') || hasPermission('view_results') },
  { title: 'gestlab.menu.analysis_categories', href: route('analysiscategories.index'), show: hasPermission('view_analysis_categories') },
  { title: 'Fila de amostras', href: route('vap_samples.queue'), show: hasPermission('view_samples') },
  { title: 'Recepção e descarte', href: route('vap_samples.index'), show: hasPermission('view_samples') && hasPermission(['add_samples', 'edit_samples', 'delete_samples']) },
  { title: 'gestlab.menu.sample_reports', href: route('vap_samples.reports'), show: hasPermission('view_samples') },
  { title: 'gestlab.menu.internal_quality_control', href: route('vap_samples.internal_qc'), show: hasPermission('view_samples') },
  { title: 'gestlab.menu.counter_analysis', href: route('counteranalysis.index'), show: hasPermission('view_counter_analysis') },
  { title: 'gestlab.menu.profiles', href: route('profiles.index'), show: hasPermission('view_profiles') },
  { title: 'gestlab.menu.matrixes', href: route('matrixes.index'), show: hasPermission('view_matrixes') },
  { title: 'gestlab.menu.protocols', href: route('protocols.index'), show: hasPermission('view_protocols') },
  { title: 'gestlab.menu.standards', href: route('standards.index'), show: hasPermission('view_standards') },
  { title: 'gestlab.menu.nwps', href: route('nwps.index'), show: hasPermission('view_nwps') },
  { title: 'gestlab.menu.units', href: route('units.index'), show: hasPermission('view_units') },
  { title: 'gestlab.menu.temperatures', href: route('temperatures.index'), show: hasPermission('view_temperatures') },
  { title: 'Condições Ambientais', href: route('environmental-conditions.index'), show: hasPermission('view_temperatures') },
  { title: 'gestlab.menu.quality_certificates', href: route('qualitycertificates.index'), show: hasPermission('view_quality_certificates') },
  { title: 'gestlab.menu.import_certificates', href: route('importcertificates.index'), show: hasPermission('view_import_certificates') },
  { title: 'gestlab.menu.export_certificates', href: route('exportcertificates.index'), show: hasPermission('view_export_certificates') },
  { title: 'gestlab.menu.report_studios', href: route('report-studios.index'), show: hasPermission('view_quality_certificates') || hasPermission('view_proposal_templates') || hasPermission('view_settings') },
  { title: 'gestlab.menu.occurrence_categories', href: route('occurrencecategories.index'), show: hasPermission('view_occurrence_categories') },
  { title: 'gestlab.menu.occurrence_origins', href: route('occurrenceorigins.index'), show: hasPermission('view_occurrence_origins') },
  { title: 'gestlab.menu.occurrence_statuses', href: route('occurrencestatuses.index'), show: hasPermission('view_occurrence_statuses') },
  { title: 'gestlab.menu.occurrences', href: route('occurrences.index'), show: hasPermission('view_occurrences') },
  { title: 'Não conformidades laboratoriais', href: route('vap_non_conformities.index'), show: hasPermission('view_occurrences') },
  { title: 'Satisfação dos clientes', href: route('ratings.index'), show: hasPermission('view_ratings') },
  { title: 'Melhoria contínua', href: route('improvements.index'), show: hasPermission(['view_occurrences', 'manage_improvements']) },
  { title: 'Reclamações', href: route('complaints.index'), show: hasPermission('view_occurrences') },
  { title: 'Revisões pela gestão', href: route('management-reviews.index'), show: hasPermission('view_occurrences') },
  { title: 'gestlab.menu.inventory', href: route('vap-inventory.items.index'), show: canReadCatalogue.value },
  { title: 'Lotes e validade', href: route('vap-inventory.lots.index'), show: hasPermission('view_inventory') && canReadCatalogue.value },
  { title: 'Materiais de referência', href: route('vap-inventory.reference-materials.index'), show: hasPermission('view_inventory') && hasPermission('view_iitems') },
  { title: 'Gestão de reagentes', href: route('vap-inventory.reagents.index'), show: hasPermission('view_inventory') && hasPermission('view_iitems') },
  { title: 'Registos de consumo', href: route('vap-inventory.reagents.consumption.index'), show: hasPermission('view_inventory') && canReadCatalogue.value },
  { title: 'gestlab.menu.iequipments', href: route('vap-inventory.items.index', { inventory_type: 'equipment' }), show: hasPermission('view_iequipments') },
  { title: 'Integration Hub', href: route('integration-hub.index'), show: hasPermission('view_iequipments') || hasPermission('view_settings') },
  { title: 'gestlab.menu.iitems', href: route('vap-inventory.items.index', { inventory_type: 'material' }), show: hasPermission('view_iitems') },
  { title: 'gestlab.menu.item_categories', href: route('itemcategories.index'), show: hasPermission('view_item_categories') },
  { title: 'gestlab.menu.equipment_categories', href: route('equipmentcategories.index'), show: hasPermission('view_equipment_categories') },
  { title: 'gestlab.menu.item_statuses', href: route('itemstatuses.index'), show: hasPermission('view_item_statuses') },
  { title: 'gestlab.menu.iunits', href: route('iunits.index'), show: hasPermission('view_iunits') },
  { title: 'gestlab.menu.itypes', href: route('itypes.index'), show: hasPermission('view_itypes') },
  { title: 'gestlab.menu.ilocations', href: route('ilocations.index'), show: hasPermission('view_ilocations') },
  { title: 'gestlab.menu.ideliveries', href: route('ideliveries.index'), show: hasPermission('view_ideliveries') },
  { title: 'gestlab.menu.iorders', href: route('vap-inventory.orders.index'), show: hasPermission('view_iorders') },
  { title: 'gestlab.menu.lab_needs', href: route('vap-inventory.needs.index'), show: hasPermission('view_iorders') },
  { title: 'gestlab.menu.isuppliers', href: route('isuppliers.index'), show: hasPermission('view_isuppliers') },
  { title: 'gestlab.menu.itransfers', href: route('vap-inventory.transfers.index'), show: hasPermission('view_itransfers') },
  { title: 'gestlab.menu.iwarehouses', href: route('iwarehouses.index'), show: hasPermission('view_iwarehouses') },
  { title: 'gestlab.menu.inventory_analytics', href: route('vap-inventory.analytics.index'), show: hasPermission('view_inventory') },
  { title: 'gestlab.menu.maintenance_categories', href: route('vap-maintenance.categories'), show: hasPermission('view_maintenance_categories') },
  { title: 'gestlab.menu.maintenance_tasks', href: route('vap-maintenance.tasks'), show: hasPermission('view_maintenance_tasks') },
  { title: 'gestlab.menu.qms', href: route('qms.index'), show: hasPermission('view_activity_log') },
  { title: 'gestlab.menu.staff_competence', href: route('users.index'), show: hasPermission('view_users') },
  { title: 'gestlab.menu.supplier_assessments', href: route('supplier-assessments.index'), show: hasPermission('view_isuppliers') },
  { title: 'gestlab.menu.responsibility_matrix', href: route('responsibility-matrix.index'), show: hasPermission(['view_users', 'manage_responsibilities']) },
  { title: 'gestlab.menu.uncertainty_sources', href: route('uncertainty-sources.index'), show: hasPermission(['view_parameters', 'manage_uncertainty_sources']) },
  { title: 'gestlab.menu.internal_audits', href: route('internal-audits.index'), show: hasPermission(['view_occurrences', 'manage_audits']) },
  { title: 'gestlab.menu.risks', href: route('risks.index'), show: hasPermission(['view_occurrences', 'manage_risks']) },
  { title: 'gestlab.menu.quality_objectives', href: route('quality-objectives.index'), show: hasPermission(['view_occurrences', 'manage_quality_objectives']) },
  { title: 'gestlab.menu.method_validations', href: route('method-validations.index'), show: hasPermission(['view_parameters', 'manage_method_validations']) },
  { title: 'gestlab.menu.my_training', href: route('competence-plans.mine'), show: true },
  { title: 'gestlab.menu.competence_matrix', href: route('competence-matrix.index'), show: hasPermission('view_users') },
  { title: 'gestlab.menu.control_charts', href: route('control-charts.index'), show: hasPermission('view_control_charts') },
  { title: 'gestlab.menu.proficiency_tests', href: route('proficiency_tests.index'), show: hasPermission('view_proficiency_tests') },
  { title: 'gestlab.menu.calibration_jobs', href: route('calibration.jobs.index'), show: hasPermission('view_calibrations') },
  { title: 'gestlab.menu.calibration_instruments', href: route('calibration.instruments.index'), show: hasPermission('view_calibrations') },
  { title: 'gestlab.menu.calibration_standards', href: route('calibration.standards.index'), show: hasPermission('view_calibrations') },
  { title: 'gestlab.menu.calibration_procedures', href: route('calibration.procedures.index'), show: hasPermission('view_calibrations') },
  { title: 'gestlab.menu.labs', href: route('vap-labs.labs.index'), show: hasPermission('view_departments') },
  { title: 'gestlab.menu.labels', href: route('vap_labels.labels.index'), show: hasPermission('view_inventory') },
  { title: 'gestlab.menu.document_manager', href: route('file-manager'), show: true },
  { title: 'gestlab.menu.departments', href: route('departments.index'), show: hasPermission('view_departments') },
  { title: 'gestlab.menu.settings', href: route('generalsettings.index'), show: hasPermission('view_settings') },
  { title: 'gestlab.menu.roles', href: route('roles.index'), show: hasPermission('view_roles') },
  { title: 'gestlab.menu.permissions', href: route('permissions.index'), show: hasPermission('view_permissions') },
  { title: 'Conta e segurança', href: route('security'), show: true },
  { title: 'gestlab.menu.activity_log', href: route('systemactivity.index'), show: hasPermission('view_activity_log') },
  { title: 'gestlab.menu.agents', href: route('agents.index'), show: hasPermission(['use_agents', 'manage_agents']) },
  { title: 'Central de exportações', href: route('exports.index'), show: canUseExportHub.value },
  { title: 'gestlab.menu.backups', href: route('systembackups.backups'), show: hasPermission('view_backups') },
  { title: 'Preferências de avisos', href: route('notification-preferences.edit'), show: true },
  { title: 'Manual operacional', href: route('users.help'), show: true },
  { title: 'Rede de laboratórios', href: activeLab.value?.network_id && route('lab-network.index', activeLab.value.network_id), show: Boolean(activeLab.value?.network_id) },
])

const sidebarOpen = ref(false)
const commandPaletteOpen = ref(false)
const commandPaletteQuery = ref('')
const commandPaletteInput = ref(null)
const commandPaletteResults = ref(null)
const activeCommandIndex = ref(0)
const stageContent = ref(null)

const navAreas = computed(() => navigationAreas(navigation.value
  .filter(item => item.show)
  .map(({ title, href, count }) => ({ label: title.startsWith('gestlab.') ? trans(title) : title, href, count }))))

const activeAreaKey = computed(() => {
  const key = areaKeyForPath(page.url) ?? 'admin'
  return navAreas.value.some(area => area.key === key) ? key : 'home'
})

const commandGroups = computed(() => navAreas.value.map(area => ({
  label: area.label,
  items: area.sections.flatMap(section => section.items),
})))

const normalizeSearchValue = (value) => String(value || '')
  .normalize('NFD')
  .replace(/[\u0300-\u036f]/g, '')
  .toLowerCase()

// Records (a scanned sample code, a certificate, a client) come before modules.
const recordSearch = useRecordSearch(() => commandPaletteOpen.value ? commandPaletteQuery.value : '', { endpoint: () => route('search.records') })
const recordGroups = computed(() => recordSearch.groups.value.map((group) => ({
  label: group.label,
  items: group.items.map((item) => ({ href: item.href, label: item.label, path: item.detail ?? '', record: true })),
})))

const filteredCommandGroups = computed(() => {
  const query = normalizeSearchValue(commandPaletteQuery.value.trim())
  let index = 0

  return [...recordGroups.value, ...commandGroups.value
    .map((group) => {
      const items = query
        ? group.items.filter((command) => [
          command.label,
          command.path,
          group.label,
        ].some((value) => normalizeSearchValue(value).includes(query)))
        : group.items

      return {
        ...group,
        items,
      }
    })
    .filter((group) => group.items.length > 0)]
    .map((group) => ({ ...group, items: group.items.map((command) => ({ ...command, index: index++ })) }))
})

const flatCommands = computed(() => filteredCommandGroups.value.flatMap((group) => group.items))
const activeCommand = computed(() => flatCommands.value[activeCommandIndex.value] ?? flatCommands.value[0] ?? null)

const activeArea = computed(() => navAreas.value.find((area) => area.key === activeAreaKey.value) ?? null)
const phoneAreas = computed(() => bottomBarAreas(navAreas.value, activeAreaKey.value))

// Rebuilt Plano screens own their whole canvas; older screens get the content gutter.
const planoTemplates = {
  LaboratoryWorkbench: 'today',
  'Analytics/Board': 'page',
  'LabNetwork/Index': 'page',
  'VAPSamples/Index': 'form',
  'VAPSamples/Queue': 'queue',
  'VAPSamples/Show': 'dossier',
  'VAPProposals/Index': 'queue',
  'VAPProposals/Show': 'dossier',
  'VAPProposals/Create': 'form',
  'VAPProposals/Edit': 'form',
  'QualityCertificates/Index': 'queue',
  'QualityCertificates/Show': 'dossier',
  'QualityCertificates/Edit': 'form',
  'VAPInventory/Items/Index': 'queue',
  'VAPInventory/Items/Create': 'form',
  'VAPInventory/Items/Edit': 'form',
  'VAPInventory/Items/Show': 'dossier',
  'Inventory/Index': 'queue',
  'Inventory/Show': 'dossier',
  'VAPInventory/Needs/Index': 'queue',
  'VAPInventory/Needs/Create': 'form',
  'VAPInventory/Needs/Show': 'dossier',
  'VAPInventory/Orders/Index': 'queue',
  'VAPInventory/Orders/Create': 'form',
  'VAPInventory/Orders/Edit': 'form',
  'VAPInventory/Orders/Show': 'dossier',
  'VAPInventory/Transfers/Index': 'queue',
  'VAPInventory/Transfers/Create': 'form',
  'VAPInventory/Transfers/Show': 'dossier',
  'VAPInventory/Lots': 'queue',
  'VAPInventory/ReferenceMaterials': 'queue',
  'VAPInventory/Lot': 'dossier',
  'VAPInventory/Reagents/Prepare': 'form',
  'VAPInventory/Reagents/Consumption': 'queue',
  'VAPInventory/Reagents/CreateConsumption': 'form',
  'VAPInventory/Reagents/ShowConsumption': 'dossier',
  'VAPInventory/Reagents/ExpiryReport': 'page',
  'VAPInventory/Calibration/Schedule': 'queue',
  'VAPInventory/Analytics/Index': 'page',
  'VAPInventory/Reports/Consumption': 'page',
  'VAPInventory/Reports/InventoryValue': 'page',
  'VAPInventory/Reports/LowStock': 'page',
  'VAPInventory/Reports/StockMovement': 'page',
  'ProficiencyTest/Index': 'queue',
  'ProficiencyTest/Show': 'dossier',
  'QMS/Index': 'queue',
  'QMS/Audits': 'queue',
  'QMS/Audit': 'dossier',
  'QMS/Risks': 'queue',
  'QMS/Risk': 'dossier',
  'QMS/Objectives': 'queue',
  'QMS/Objective': 'dossier',
  'QMS/MethodValidations': 'queue',
  'QMS/MethodValidation': 'dossier',
  'QMS/Competence': 'queue',
  'QMS/Responsibilities': 'queue',
  'QMS/Uncertainty': 'queue',
  'QMS/UncertaintyBudget': 'dossier',
  'Calibration/Jobs/Index': 'queue',
  'Calibration/Jobs/Create': 'form',
  'Calibration/Jobs/Show': 'dossier',
  'Calibration/Instruments/Index': 'queue',
  'Calibration/Instruments/Show': 'dossier',
  'Calibration/Standards/Index': 'queue',
  'Calibration/Standards/Show': 'dossier',
  'Calibration/Procedures/Index': 'queue',
  'Calibration/Procedures/Edit': 'form',
  'VAPFileManager/Index': 'queue',
  'VAPFileManager/Show': 'dossier',
}
const planoPages = Object.keys(planoTemplates)
const pageTemplate = computed(() => planoTemplates[page.component] ?? 'page')

// A page that renders the Plano page header owns its canvas: it draws its own path
// line and gutter, so the shell stops adding the ones older screens rely on.
const pageHeaders = ref(0)
const ownsCanvas = computed(() => planoPages.includes(page.component) || pageHeaders.value > 0)
// The title of the page header on screen, which also names the browser tab.
const headerTitle = ref('')
const notificationChange = ref(null)
provide(planoShellKey, {
  isDark,
  liveInbox,
  unreadNotificationCount,
  notificationChange,
  changeNotifications(url, { id, method = 'post', onSuccess } = {}) {
    if (notificationChange.value) return
    router.visit(url, {
      method,
      preserveState: true,
      preserveScroll: true,
      onStart: () => { notificationChange.value = id ?? url },
      onSuccess: () => onSuccess?.(),
      onNetworkError: () => {
        toast.warning('Ligação interrompida. Verifique a caixa de notificações antes de repetir a acção.')
        return false
      },
      onFinish: () => {
        notificationChange.value = null
        // The server may already have committed an interrupted write. Reconcile without resubmitting.
        refreshInbox?.({ mutated: true })
      },
    })
  },
  areas: navAreas,
  crumbs,
  claim: () => { pageHeaders.value++ },
  release: () => {
    pageHeaders.value = Math.max(0, pageHeaders.value - 1)
    if (pageHeaders.value === 0) headerTitle.value = ''
  },
  setTitle: (title) => { headerTitle.value = String(title || '') },
})

const openCommandPalette = () => {
  commandPaletteQuery.value = ''
  activeCommandIndex.value = 0
  commandPaletteOpen.value = true
  nextTick(() => commandPaletteInput.value?.focus?.())
}

const visitCommand = (command) => {
  commandPaletteOpen.value = false
  router.visit(command.href)
}

// Enter waits for the record search of what was typed (a scanner types and submits at once).
const activateCommandPaletteResult = async () => {
  if (await recordSearch.settle() && commandPaletteOpen.value && activeCommand.value) {
    visitCommand(activeCommand.value)
  }
}

const moveCommandSelection = (step) => {
  const total = flatCommands.value.length

  if (!total) {
    return
  }

  activeCommandIndex.value = (activeCommandIndex.value + step + total) % total
  nextTick(() => commandPaletteResults.value?.querySelector(`#command-${activeCommandIndex.value}`)?.scrollIntoView({ block: 'nearest' }))
}

watch(commandPaletteQuery, () => { activeCommandIndex.value = 0 })

// Move keyboard focus with the page, without scrolling or stealing focus from a form or dialog.
watch(() => page.component, () => {
  const main = stageContent.value
  if (main && !main.contains(document.activeElement) && !document.querySelector('[role="dialog"]')) {
    main.focus({ preventScroll: true })
  }
}, { flush: 'post' })

const handleCommandPaletteShortcut = (event) => {
  if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
    event.preventDefault()
    openCommandPalette()
    return
  }

  if (isThemeShortcut(event)) {
    event.preventDefault()
    toggleTheme()
  }
}

const pageActive = ref(true)
let refreshInbox
function trackPage(event) {
  pageActive.value = event.type === 'pageshow'
}

onMounted(() => {
  window.addEventListener('keydown', handleCommandPaletteShortcut)

  if (!import.meta.env.VITE_REVERB_APP_KEY || !import.meta.env.VITE_REVERB_HOST) return
  window.addEventListener('pagehide', trackPage)
  window.addEventListener('pageshow', trackPage)
  watch([() => pageActive.value ? props.auth?.user?.id : null, () => props.auth?.user?.notification_session], ([userId, session], previous, onCleanup) => {
    if (!userId || !session) return
    let active = true
    let leave
    let inbox
    onCleanup(() => {
      active = false
      leave?.()
      inbox?.stop()
      toast.clearNotifications(session)
      refreshInbox = null
    })
    import('@/lib/echo').then(({ subscribe }) => {
      if (!active) return
      inbox = notificationInbox({
        userId, session, endpoint: route('notifications.live'),
        currentPage: () => page.component === 'Notifications/Index' ? page.props.pagination.current_page : null,
        update: ({ unread, inbox }) => {
          if (notificationChange.value) return
          unreadNotificationCount.value = unread
          liveInbox.value = inbox ?? null
        },
        notify: (message, onDisplay) => toast.add({ ...message, dedupeKey: message.id, notificationSession: session, onDisplay }),
        discard: ids => toast.clearNotifications(session, ids),
        invalidate: () => {
          pageActive.value = false
          unreadNotificationCount.value = 0
          liveInbox.value = null
        },
      })
      refreshInbox = inbox.pageChanged
      leave = subscribe(userId, inbox.receive, inbox.refresh)
    }).catch(error => console.error('Não foi possível iniciar os avisos em tempo real.', error))
  }, { immediate: true, flush: 'sync' })
})

watch(() => props.auth?.user, (user, previous) => {
  const navigated = page.url !== inboxLocation
  inboxLocation = page.url
  liveInbox.value = null
  // A cached history entry or a slow visit can predate an alert already on screen.
  if (!navigated || !refreshInbox || user?.notification_session !== previous?.notification_session) {
    unreadNotificationCount.value = user?.unread_notification_count ?? 0
  }
  if (!notificationChange.value) refreshInbox?.({ navigated })
})

onUnmounted(() => {
  window.removeEventListener('keydown', handleCommandPaletteShortcut)
  window.removeEventListener('pagehide', trackPage)
  window.removeEventListener('pageshow', trackPage)
})
</script>
