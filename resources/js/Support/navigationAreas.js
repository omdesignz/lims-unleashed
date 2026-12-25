import { Boxes, Briefcase, FileBadge, FlaskConical, Gauge, House, Microscope, Settings2, ShieldCheck } from '@lucide/vue'

/**
 * A glyph and a short name for each area. The phone bar is too narrow for the full
 * area names, so it pairs the glyph with the short name; the full name stays the
 * accessible label.
 */
export const areaGlyphs = {
    home: { icon: House, short: 'Início' },
    samples: { icon: FlaskConical, short: 'Amostras' },
    analysis: { icon: Microscope, short: 'Análise' },
    certificates: { icon: FileBadge, short: 'Certif.' },
    calibration: { icon: Gauge, short: 'Calibração' },
    commercial: { icon: Briefcase, short: 'Comercial' },
    inventory: { icon: Boxes, short: 'Inventário' },
    quality: { icon: ShieldCheck, short: 'Qualidade' },
    admin: { icon: Settings2, short: 'Admin' },
}

/**
 * The phone bar holds a fixed number of areas. The area the person is in always
 * keeps a place, taking the last slot when it is not among the first areas.
 *
 * @param {Array<{ key: string }>} areas
 * @param {string|null} activeKey
 * @param {number} slots
 * @returns {Array<{ key: string }>}
 */
export function bottomBarAreas(areas, activeKey, slots = 4) {
    const leading = areas.slice(0, slots)

    if (!activeKey || leading.some((area) => area.key === activeKey)) {
        return leading
    }

    const active = areas.find((area) => area.key === activeKey)

    return active ? [...leading.slice(0, slots - 1), active] : leading
}

/**
 * Decides which areas stay in the top bar when they do not all fit; the rest go
 * to the "more areas" list. Areas keep their order. The current area always stays
 * in the bar: the areas just before it give way first, closest first, so the bar
 * never hides where the person is.
 *
 * @param {number[]} widths  rendered width of each area, in order
 * @param {number} room  width the areas may take when no "more" button is shown
 * @param {number} roomWithMore  width left for the areas once the "more" button shows
 * @param {number} activeIndex  index of the current area, or -1
 * @returns {number[]} indexes of the areas that stay in the bar, in order
 */
export function fitAreaStrip(widths, room, roomWithMore, activeIndex = -1) {
    const tolerance = 0.5
    const sum = (indexes) => indexes.reduce((total, index) => total + widths[index], 0)
    const every = widths.map((_, index) => index)

    if (sum(every) <= room + tolerance) {
        return every
    }

    const anchor = activeIndex >= 0 && activeIndex < widths.length ? activeIndex : -1
    const kept = anchor === -1 ? [] : every.slice(0, anchor)

    while (anchor !== -1 && kept.length && sum(kept) + widths[anchor] > roomWithMore + tolerance) {
        kept.pop()
    }

    if (anchor !== -1) {
        kept.push(anchor)
    }

    let used = sum(kept)

    for (let index = anchor + 1; index < widths.length; index++) {
        if (used + widths[index] > roomWithMore + tolerance) {
            break
        }

        kept.push(index)
        used += widths[index]
    }

    return kept
}

// Paths shared by more than one link are resolved against the current filters.
const areaDefinitions = [
    {
        key: 'home', label: 'Início',
        groups: [
            { label: 'O meu dia', paths: ['/dashboard', '/laboratory-reports', '/analytics', '/notifications', '/lab-networks', '/primeiros-passos'] },
            { label: 'Conta', paths: ['/security', '/notification-preferences', '/users/help'] },
        ],
        otherPaths: ['/messages', '/metrics', '/boards'],
    },
    {
        key: 'samples', label: 'Amostras',
        groups: [
            { label: 'Fluxo', paths: ['/vap-samples/queue', '/vap-samples', '/vap-samples/internal-quality-control', '/directcollections', '/programmedcollections'] },
            { label: 'Indicadores', paths: ['/vap-samples/reports'] },
        ],
        otherPaths: [
            '/samples', '/collectionreasons', '/collectioncollaborations', '/collectionendresults', '/packagingcategories',
        ],
    },
    {
        key: 'analysis', label: 'Análise',
        groups: [
            { label: 'Bancada', paths: ['/laboratory-workflow', '/analysis', '/counteranalysis', '/analysis/data-exports'] },
        ],
        otherPaths: [
            '/multiple-sample-analysis', '/parameters', '/analysiscategories', '/profiles', '/matrixes',
            '/protocols', '/standards', '/nwps', '/units', '/temperatures',
            '/environmental-conditions', '/resultcategories', '/worksheets', '/formulas', '/variables',
        ],
    },
    {
        key: 'certificates', label: 'Certificados',
        groups: [
            { label: 'Emissão', paths: ['/qualitycertificates', '/import-certificates', '/export-certificates'] },
            { label: 'Modelos', paths: ['/report-studios'] },
        ],
    },
    {
        key: 'calibration', label: 'Calibração',
        groups: [
            { label: 'Serviço', paths: ['/calibration/jobs', '/calibration/instruments'] },
            { label: 'Recursos', paths: ['/calibration/standards', '/calibration/procedures'] },
        ],
        otherPaths: ['/calibration'],
    },
    {
        key: 'commercial', label: 'Comercial',
        groups: [
            { label: 'Clientes', paths: ['/customers', '/warehouses', '/customerrequests'] },
            { label: 'Vendas', paths: ['/vap-proposals', '/quotes', '/invoices', '/creditnotes', '/receipts', '/contractguides'] },
        ],
        otherPaths: [
            '/invoicecategories', '/currencies', '/paymentcategories', '/discountcategories', '/taxtypes',
            '/taxexemptions', '/customers/tax-identification', '/products', '/phytosanitary-products', '/paid-services',
            '/customercategories', '/contactcategories', '/customerrequestcategories', '/faqs', '/faqcategories',
            '/faqanswers', '/countries', '/transportcategories', '/vehicles',
        ],
    },
    {
        key: 'inventory', label: 'Inventário',
        groups: [
            { label: 'Existências', paths: ['/vap-inventory/items', '/vap-inventory/lots', '/vap-inventory/reference-materials', '/vap-inventory/reagents', '/vap-inventory/reagents/consumption', '/vap-inventory/transfers', '/vap-inventory/analytics'] },
            { label: 'Equipamento', paths: ['/integration-hub', '/maintenance/tasks', '/vap-labels/labels'] },
            { label: 'Compras', paths: ['/vap-inventory/needs', '/vap-inventory/orders'] },
        ],
        otherPaths: [
            '/vap-inventory', '/inventory', '/itemcategories', '/equipmentcategories', '/itemstatuses',
            '/iunits', '/itypes', '/ilocations', '/ideliveries', '/isuppliers',
            '/iwarehouses', '/maintenance', '/vap-labels', '/itransactions', '/itransactiontypes', '/reagent-dashboard',
        ],
    },
    {
        key: 'quality', label: 'Qualidade',
        groups: [
            { label: 'Sistema', paths: ['/qms', '/file-manager', '/internal-audits', '/risks', '/quality-objectives', '/management-reviews'] },
            { label: 'Melhoria', paths: ['/occurrences', '/vap-non-conformities', '/complaints', '/ratings', '/improvements', '/supplier-assessments'] },
            { label: 'Competência técnica', paths: ['/competence-matrix', '/competence-plans', '/responsibility-matrix', '/method-validations', '/uncertainty-sources', '/control-charts', '/proficiency-tests'] },
        ],
        otherPaths: [
            '/occurrencecategories', '/occurrenceorigins', '/occurrencestatuses', '/uncertainty-budgets',
        ],
    },
    {
        key: 'admin', label: 'Admin',
        groups: [
            { label: 'Organização', paths: ['/vap-labs/labs', '/users', '/departments', '/roles', '/permissions'] },
            { label: 'Sistema', paths: ['/general-settings', '/agents', '/exports', '/system-activity', '/system-backups/backups'] },
        ],
    },
]

const prefixes = areaDefinitions.flatMap(({ key, groups, otherPaths = [] }) =>
    [...groups.flatMap(group => group.paths), ...otherPaths].map(path => ({ key, path }))
).sort((a, b) => b.path.length - a.path.length)

export function canonicalNavigationPath(url) {
    const path = url.split(/[?#]/)[0]
    if (path === '/users/security' || path === '/users/profile') return '/security'
    if (path === '/vap-samples/dashboard') return '/vap-samples'
    if (/^\/vap-samples\/\d+\/?$/.test(path)) return '/vap-samples/queue'
    if (path.startsWith('/competence-plans/')) return '/competence-plans'
    if (path.startsWith('/lab-networks/')) return '/lab-networks'
    return path
        .replace(/^\/maintenance-tasks(?=\/|$)/, '/maintenance/tasks')
        .replace(/^\/uncertainty-budgets(?=\/|$)/, '/uncertainty-sources')
        .replace(/^\/(proposals|proposalcomplianceagreements)(?=\/|$)/, '/vap-proposals')
        .replace(/^\/proposaltemplates(?=\/|$)/, '/vap-proposals/templates')
        .replace(/^\/i(orders|transfers)(?=\/|$)/, '/vap-inventory/$1')
}

export function areaKeyForPath(url) {
    const current = canonicalNavigationPath(url)
    return prefixes.find(({ path }) => current === path || current.startsWith(path + '/'))?.key ?? null
}

export function navigationAreas(links) {
    const buckets = new Map(areaDefinitions.map(area => [area.key, []]))
    for (const { label, href, count } of links) {
        const url = new URL(href, globalThis.location?.href)
        const path = canonicalNavigationPath(url.pathname)
        buckets.get(areaKeyForPath(path) ?? 'admin').push({ label, href, count, path, filters: [...url.searchParams] })
    }

    return areaDefinitions.flatMap(({ key, label, groups }) => {
        const items = buckets.get(key)
        if (!items.length) return []
        const catalogue = new Set(items)
        const sections = []
        for (const [index, group] of groups.entries()) {
            const ordered = group.paths.flatMap(path => items.filter(item => item.path === path))
            if (!ordered.length) continue
            ordered.forEach(item => catalogue.delete(item))
            sections.push({ key: key + '-' + index, label: group.label, items: ordered })
        }
        if (catalogue.size) {
            sections.push({ key: key + '-catalogue', label: 'Catálogos', collapsible: true, items: [...catalogue] })
        }
        return [{ key, label, sections, href: sections[0].items[0].href }]
    })
}

export function activeNavigationHref(area, url, inventoryType = null) {
    if (!area) return null
    const items = area.sections.flatMap(section => section.items)
    const planInMatrix = /^\/competence-plans\/\d+(?:[/?#]|$)/.test(url) && items.some(item => item.path === '/competence-matrix')
    const path = planInMatrix ? '/competence-matrix' : canonicalNavigationPath(url)
    const query = new URLSearchParams(url.split('#')[0].split('?')[1])
    if (path === '/vap-inventory/items/calibration/schedule') {
        query.set('inventory_type', 'equipment')
    } else if (inventoryType === 'equipment' && /^\/vap-inventory\/items\/(?:\d+|create)(?:\/edit)?\/?$/.test(path)) {
        query.set('inventory_type', inventoryType)
    }
    return items
        .filter(item => (path === item.path || path.startsWith(item.path + '/'))
            && item.filters.every(([name, value]) => query.get(name) === value))
        .sort((a, b) => b.path.length - a.path.length || b.filters.length - a.filters.length)[0]?.href ?? null
}
