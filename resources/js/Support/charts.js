// The same five source colours as app.css. Apex and the colour editor both
// need concrete hex values, including when rendering outside the browser.
const paper = '#ffffff'
const ink = '#061f46'
const action = '#0757b5'
const success = '#176b43'
const critical = '#b42332'

function mix(first, second, percent) {
    return '#' + [1, 3, 5].map((offset) => {
        const from = parseInt(first.slice(offset, offset + 2), 16)
        const to = parseInt(second.slice(offset, offset + 2), 16)

        return Math.round(from + (to - from) * percent / 100).toString(16).padStart(2, '0')
    }).join('')
}

// Consistent series order between themes. Neighbours alternate in lightness
// and are checked both for contrast and simulated colour vision deficiencies.
const overlap = mix(action, critical, 55)
export const categoricalPalette = {
    light: [action, mix(critical, paper, 30), ink, success, mix(action, paper, 26), overlap, mix(success, paper, 26), critical],
    dark: [mix(action, paper, 60), mix(critical, paper, 25), paper, mix(success, paper, 27), mix(action, paper, 77), mix(overlap, paper, 36), mix(success, paper, 63), mix(critical, paper, 46)],
}

/** The most slices a part-to-whole chart shows before folding the tail into "Outros". */
export const maxShareSlices = 6

export const chartFontFamily = "'Geist Mono', ui-monospace, SFMono-Regular, Menlo, Consolas, monospace"
export const chartSansFamily = "'TASA Orbiter', 'Segoe UI', system-ui, sans-serif"

export function isDarkTheme() {
    return typeof document !== 'undefined' && document.documentElement.dataset.theme === 'dark'
}

function chartTokens(dark) {
    const bg = dark ? ink : paper
    const fg = dark ? paper : ink
    const bad = dark ? mix(critical, paper, 56) : critical

    return {
        bg,
        fg,
        line: mix(bg, fg, 14),
        lineStrong: mix(bg, fg, 38),
        muted: mix(bg, fg, 73),
        tones: {
            ok: dark ? mix(success, paper, 56) : success,
            warn: mix(bad, fg, 20),
            bad,
            neutral: mix(bg, fg, 63),
            accent: dark ? categoricalPalette.dark[0] : action,
        },
    }
}

/**
 * Colour for each series: the colour chosen for it, a status tone when the
 * series declares one, otherwise its categorical slot. `slot` pins an entity to its colour so a filter that
 * removes other series never repaints it.
 *
 * @param {Array<{ tone?: string, slot?: number }>} series
 */
export function seriesColors(series, dark = isDarkTheme(), tokens = chartTokens(dark)) {
    const palette = dark ? categoricalPalette.dark : categoricalPalette.light

    return series.map((item, index) => {
        // A colour the person chose for this series wins over its slot.
        if (typeof item?.color === 'string' && /^#[0-9a-f]{6}$/i.test(item.color)) {
            return item.color
        }

        if (item?.tone && tokens.tones[item.tone]) {
            return tokens.tones[item.tone]
        }

        return palette[Math.min(item?.slot ?? index, palette.length - 1)]
    })
}

const numberFormats = new Map()
function numberFormat(options) {
    const key = JSON.stringify(options)

    if (!numberFormats.has(key)) {
        numberFormats.set(key, new Intl.NumberFormat('pt-PT', options))
    }

    return numberFormats.get(key)
}

/**
 * Formats a value for tooltips, labels and the table view.
 *
 * @param {number|null} value
 * @param {string|Function} format count | decimal | currency | percent | hours | days | a function
 * @param {string} unit appended after the number (e.g. a stock unit)
 */
export function formatChartValue(value, format = 'count', unit = '') {
    if (value === null || value === undefined || Number.isNaN(Number(value))) {
        return '—'
    }

    if (typeof format === 'function') {
        return format(value)
    }

    const number = Number(value)
    const text = {
        count: () => numberFormat({ maximumFractionDigits: 0 }).format(number),
        decimal: () => numberFormat({ maximumFractionDigits: 2 }).format(number),
        currency: () => `${numberFormat({ minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(number)} AOA`,
        percent: () => `${numberFormat({ maximumFractionDigits: 1 }).format(number)} %`,
        hours: () => `${numberFormat({ maximumFractionDigits: 1 }).format(number)} h`,
        days: () => `${numberFormat({ maximumFractionDigits: 1 }).format(number)} d`,
    }[format]?.() ?? numberFormat({ maximumFractionDigits: 2 }).format(number)

    return unit ? `${text} ${unit}` : text
}

/** Axis ticks: clean, compact numbers (1,2 mil) so they never crowd the plot. */
export function formatAxisValue(value, format = 'count') {
    if (value === null || value === undefined || Number.isNaN(Number(value))) {
        return ''
    }

    // A measured quantity says how many decimals its ticks need.
    if (typeof format === 'function') {
        return format(value)
    }

    const number = Number(value)
    const compact = Math.abs(number) >= 10000
        ? numberFormat({ notation: 'compact', maximumFractionDigits: 1 }).format(number)
        : format !== 'count' && number !== 0 && Math.abs(number) < 0.1
        ? numberFormat({ maximumSignificantDigits: 3 }).format(number)
        : numberFormat({ maximumFractionDigits: format === 'count' ? 0 : 1 }).format(number)

    return { percent: `${compact} %`, hours: `${compact} h`, days: `${compact} d` }[format] ?? compact
}

/**
 * Keeps the largest slices of a part-to-whole chart and folds the rest into one
 * "Outros" slice, so the chart never needs a ninth colour or a sliver.
 *
 * @param {string[]} labels
 * @param {number[]} values
 * @returns {{ labels: string[], values: number[] }}
 */
export function foldShareSlices(labels, values, limit = maxShareSlices) {
    const pairs = labels.map((label, index) => ({ label, value: Number(values[index]) || 0 })).filter((pair) => pair.value > 0)

    if (pairs.length <= limit) {
        return { labels: pairs.map((pair) => pair.label), values: pairs.map((pair) => pair.value) }
    }

    const sorted = [...pairs].sort((first, second) => second.value - first.value)
    const kept = sorted.slice(0, limit - 1)
    const rest = sorted.slice(limit - 1).reduce((sum, pair) => sum + pair.value, 0)

    return { labels: [...kept.map((pair) => pair.label), 'Outros'], values: [...kept.map((pair) => pair.value), rest] }
}

/** Slices of a part-to-whole chart: slot by position, a declared status tone, "Outros" neutral; chosen colours win. */
export function shareSlices(categories, chosen = {}, tones = {}) {
    return categories.map((label, index) => ({ slot: index, tone: tones[label] ?? (label === 'Outros' ? 'neutral' : undefined), color: chosen[label] }))
}

/** Series with their chosen colour or status tone resolved by name. */
export function namedSeries(series, chosen = {}, tones = {}) {
    return series.map((item) => ({ ...item, color: item.color ?? chosen[item.name], tone: item.tone ?? tones[item.name] }))
}

const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[character])

/**
 * Tooltip markup: the value leads, the series follows, a short stroke of the
 * series colour keys each row. Labels are untrusted text and are escaped.
 */
export function tooltipMarkup({ title, rows }) {
    const body = rows.map((row) => `<div class="pl-chart-tip-row"><span class="pl-chart-tip-key" style="background:${escapeHtml(row.color)}"></span><strong>${escapeHtml(row.value)}</strong><span>${escapeHtml(row.label)}</span></div>`).join('')

    return `<div class="pl-chart-tip">${title ? `<p class="pl-chart-tip-title">${escapeHtml(title)}</p>` : ''}${body}</div>`
}

/** The round number (1, 2, 2,5 or 5 times a power of ten) closest above a step, so axis ticks read cleanly. */
export function roundStep(step, factors = [1, 2, 2.5, 5, 10]) {
    const power = 10 ** Math.floor(Math.log10(step))
    return factors.find((factor) => factor * power >= step * 0.999) * power
}

/**
 * ApexCharts options for one Plano chart.
 *
 * @param {object} config
 * @param {'column'|'bar'|'line'|'area'|'donut'} config.kind
 * @param {boolean} [config.stacked]
 * @param {string[]} config.categories
 * @param {Array<{ name: string, tone?: string, slot?: number }>} config.series
 * @param {string|Function} [config.format]
 * @param {string} [config.unit]
 * @param {number} [config.width] rendered width, used to cap bar thickness at 24px
 * @param {boolean} [config.dark]
 */
export function planoChartOptions({ kind, stacked = false, categories = [], series = [], format = 'count', unit = '', width = 640, dark = isDarkTheme(), colors: chosen = {}, tones = {}, reference = null, points = null }) {
    const tokens = chartTokens(dark)
    const horizontal = kind === 'bar'
    const isBar = kind === 'bar' || kind === 'column'
    const isShare = kind === 'donut'
    const colors = isShare
        ? seriesColors(shareSlices(categories, chosen, tones), dark, tokens)
        : seriesColors(namedSeries(series, chosen, tones), dark, tokens)
    const multiSeries = series.length > 1

    // Bars stay thin: at most 24px thick, the rest of each band is air.
    const bandCount = Math.max(1, categories.length)
    const groupSize = isBar && multiSeries && !stacked ? series.length : 1
    const plotLength = Math.max(120, horizontal ? (bandCount * 36) : width - 64)
    const thickness = Math.min(70, Math.max(8, Math.round(((24 * groupSize) / (plotLength / bandCount)) * 100)))

    const value = (number) => formatChartValue(number, format, unit)
    // Money written in full does not fit at a bar end or inside the ring: both use the short form (265,7 mil).
    const shortValue = (number) => (format === 'currency' ? formatAxisValue(number, format) : value(number))

    // Whole-number measures never get fractional ticks: small maxima get one tick per unit.
    const peak = stacked
        ? Math.max(0, ...categories.map((_, index) => series.reduce((sum, item) => sum + (Number(item.data?.[index]) || 0), 0)))
        : Math.max(0, ...series.flatMap((item) => (item.data ?? []).map((entry) => Number(entry) || 0)))
    const wholeTicks = format === 'count' ? Math.max(1, Math.min(4, Math.ceil(peak))) : 4
    const hasNegative = series.some((item) => (item.data ?? []).some((entry) => Number(entry) < 0))
    const showBarLabels = horizontal && !multiSeries && categories.length <= 12
    const barLabelWidth = showBarLabels ? Math.max(0, ...(series[0]?.data ?? []).map((entry) => shortValue(entry).length)) * 7.4 + 16 : 0

    // A bar that reached the end of the axis would leave no room for its value: the axis runs past the longest one.
    const barStep = showBarLabels && !hasNegative && peak > 0
        ? (format === 'count' ? Math.max(1, roundStep(peak / 4, [1, 2, 5, 10])) : roundStep(peak / 4))
        : null
    const barAxis = barStep ? { min: 0, max: Number((barStep * Math.ceil((peak * 1.2) / barStep)).toPrecision(12)), tickAmount: Math.ceil((peak * 1.2) / barStep) } : {}

    // As many category labels as fit side by side: a long timestamp gets fewer ticks than a month.
    const labelWidth = Math.max(1, ...categories.map((label) => String(label).length)) * 7.4 + 16
    const labelsThatFit = Math.max(2, Math.floor((width - 72) / labelWidth))
    // A line starts and ends on the plot edges: half of its first and last label needs room there.
    const overhang = isBar ? 0 : Math.round(labelWidth / 2)

    const options = {
        chart: {
            type: isShare ? 'donut' : horizontal ? 'bar' : kind === 'column' ? 'bar' : kind,
            stacked,
            background: 'transparent',
            fontFamily: chartFontFamily,
            foreColor: tokens.muted,
            parentHeightOffset: 0,
            redrawOnParentResize: true,
            toolbar: { show: false },
            zoom: { enabled: false },
            selection: { enabled: false },
            animations: { enabled: false },
        },
        theme: { mode: dark ? 'dark' : 'light' },
        colors,
        labels: isShare ? categories : undefined,
        grid: isShare ? { show: false } : {
            borderColor: tokens.line,
            strokeDashArray: 0,
            xaxis: { lines: { show: horizontal } },
            yaxis: { lines: { show: !horizontal } },
            padding: { top: 0, right: showBarLabels ? Math.max(48, barLabelWidth) : Math.max(12, overhang - 8), bottom: 0, left: Math.max(4, overhang - 40) },
        },
        stroke: isShare
            ? { show: true, width: 2, colors: [tokens.bg] }
            : isBar
                ? { show: true, width: 2, colors: [tokens.bg] }
                : { show: true, width: 2, curve: 'straight', lineCap: 'round' },
        fill: { type: 'solid', opacity: kind === 'area' ? 0.1 : 1 },
        markers: { size: 0, strokeWidth: 2, strokeColors: tokens.bg, hover: { size: 5 } },
        plotOptions: {
            bar: {
                horizontal,
                borderRadius: 0,
                columnWidth: `${thickness}%`,
                barHeight: `${thickness}%`,
                dataLabels: { position: 'top' },
            },
            pie: {
                expandOnClick: false,
                donut: {
                    size: '70%',
                    labels: {
                        show: true,
                        name: { show: true, fontFamily: chartFontFamily, fontSize: '12px', color: tokens.muted, offsetY: 18 },
                        value: { show: true, fontFamily: chartSansFamily, fontSize: '24px', fontWeight: 700, color: tokens.fg, offsetY: -12, formatter: (raw) => shortValue(raw) },
                        total: { show: true, showAlways: true, label: 'TOTAL', fontFamily: chartFontFamily, fontSize: '12px', color: tokens.muted, formatter: (context) => shortValue(context.globals.seriesTotals.reduce((sum, item) => sum + item, 0)) },
                    },
                },
            },
        },
        dataLabels: showBarLabels ? {
            enabled: true,
            formatter: (raw) => shortValue(raw),
            offsetX: 28,
            textAnchor: 'start',
            style: { fontFamily: chartFontFamily, fontSize: '12px', fontWeight: 500, colors: [tokens.muted] },
            background: { enabled: false },
            dropShadow: { enabled: false },
        } : { enabled: false },
        xaxis: isShare ? undefined : {
            categories,
            type: 'category',
            axisBorder: { show: true, color: tokens.lineStrong },
            axisTicks: { show: false },
            crosshairs: { show: !isBar, stroke: { color: tokens.lineStrong, width: 1, dashArray: 0 } },
            tooltip: { enabled: false },
            tickAmount: horizontal ? (format === 'count' && !hasNegative ? wholeTicks : undefined) : categories.length > 12 ? Math.max(1, Math.min(8, labelsThatFit - 1)) : undefined,
            decimalsInFloat: horizontal && format === 'count' ? 0 : undefined,
            ...barAxis,
            labels: {
                rotate: 0,
                hideOverlappingLabels: true,
                trim: false,
                style: { colors: tokens.muted, fontSize: '12px', fontFamily: chartFontFamily },
                // A share never passes 100 %: the extra room at the end of the axis stays unnamed.
                formatter: horizontal ? (raw) => (format === 'percent' && peak <= 100 && raw > 100 ? '' : formatAxisValue(raw, format)) : undefined,
            },
        },
        yaxis: isShare ? undefined : {
            // Bars grow from zero unless the data goes below it (e.g. z-scores).
            min: (isBar || kind === 'area') && !hasNegative ? 0 : undefined,
            forceNiceScale: true,
            tickAmount: horizontal ? undefined : wholeTicks,
            decimalsInFloat: format === 'count' ? 0 : undefined,
            labels: {
                maxWidth: horizontal ? 180 : 72,
                style: { colors: horizontal ? tokens.fg : tokens.muted, fontSize: '12px', fontFamily: horizontal ? chartSansFamily : chartFontFamily },
                formatter: horizontal ? undefined : (raw) => formatAxisValue(raw, format),
            },
        },
        // The legend is drawn in HTML by PlanoChart (type, values, line or square keys).
        legend: { show: false },
        states: {
            hover: { filter: { type: isShare ? 'none' : 'lighten' } },
            active: { filter: { type: 'none' } },
        },
        tooltip: {
            shared: !isBar && !isShare,
            intersect: false,
            followCursor: false,
            custom: ({ series: values, seriesIndex, dataPointIndex, w }) => {
                if (isShare) {
                    const total = values.reduce((sum, item) => sum + item, 0) || 1
                    const share = formatChartValue((values[seriesIndex] / total) * 100, 'percent')

                    return tooltipMarkup({ title: w.globals.labels[seriesIndex], rows: [{ color: colors[seriesIndex], value: value(values[seriesIndex]), label: share }] })
                }

                const indexes = isBar && !stacked ? [seriesIndex] : values.map((_, index) => index)

                return tooltipMarkup({
                    title: categories[dataPointIndex],
                    rows: indexes
                        .filter((index) => values[index]?.[dataPointIndex] !== undefined && values[index]?.[dataPointIndex] !== null)
                        .map((index) => ({ color: colors[index], value: value(values[index][dataPointIndex]), label: w.globals.seriesNames[index] })),
                })
            },
        },
    }

    // A target or limit is a dashed rule with its label: dashing marks it as a threshold, not grid.
    // Limits that mean a state (warning, action) take the status tone.
    const references = (Array.isArray(reference) ? reference : [reference]).filter((item) => item && Number.isFinite(Number(item.value)))
    if (references.length && !isShare) {
        const rule = (item) => ({
            borderColor: tokens.tones[item.tone] ?? tokens.fg,
            strokeDashArray: 4,
            borderWidth: 1,
            label: {
                text: item.label ?? '',
                borderWidth: 0,
                orientation: 'horizontal',
                // On a line the first points sit at the left edge: the labels go to the right end.
                position: horizontal ? 'top' : kind === 'line' ? 'right' : 'left',
                textAnchor: horizontal ? 'middle' : kind === 'line' ? 'end' : 'start',
                offsetY: horizontal ? -6 : -2,
                style: { background: tokens.bg, color: tokens.fg, fontFamily: chartFontFamily, fontSize: '12px', padding: { left: 4, right: 4, top: 1, bottom: 1 } },
            },
        })
        options.annotations = horizontal
            ? { xaxis: references.map((item) => ({ x: Number(item.value), ...rule(item) })) }
            : { yaxis: references.map((item) => ({ y: Number(item.value), ...rule(item) })) }

        // A limit outside the data would fall off the plot: the value axis always spans every rule.
        if (!horizontal) {
            const plotted = [
                ...series.flatMap((item) => (item.data ?? []).filter((entry) => entry !== null && entry !== undefined && Number.isFinite(Number(entry))).map(Number)),
                ...references.map((item) => Number(item.value)),
            ]
            const low = Math.min(...plotted)
            const high = Math.max(...plotted)
            const pad = (high - low) * 0.08 || Math.abs(high) * 0.1 || 1
            // Counts and amounts that never fall below zero do not get an axis that does.
            const floor = low >= 0 ? (options.yaxis.min === 0 ? 0 : Math.max(0, low - pad)) : low - pad
            const step = roundStep((high + pad - floor) / 5)
            const tick = (number) => Number((number * step).toPrecision(12))
            const [first, last] = [Math.floor(floor / step), Math.ceil((high + pad) / step)]
            Object.assign(options.yaxis, { min: tick(first), max: tick(last), tickAmount: last - first, forceNiceScale: false })
        }
    }

    // A line whose single values matter (a control chart) shows each point; points that mean a state take its tone.
    if (points && kind === 'line') {
        options.markers = {
            ...options.markers,
            size: 4,
            discrete: (Array.isArray(points) ? points : [])
                .filter((item) => tokens.tones[item.tone] && Number.isInteger(item.index))
                .map((item) => ({ seriesIndex: item.series ?? 0, dataPointIndex: item.index, fillColor: tokens.tones[item.tone], strokeColor: tokens.bg, size: 6 })),
        }
    }

    // ApexCharts reads an explicit `undefined` as a value (e.g. labels.length): drop them.
    Object.keys(options).forEach((key) => options[key] === undefined && delete options[key])

    return options
}
