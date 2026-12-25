/**
 * Equipment cited on results: how an option from the server, or the evidence
 * already stored with a result, becomes the value of the equipment field, and
 * how its metrological state reads to the analyst.
 */
const stateLabels = {
    not_required: 'Sem controlo metrológico',
    validated: 'Calibração válida',
    review_due: 'Calibração a vencer',
    hold: 'Calibração vencida',
    incomplete: 'Dados metrológicos incompletos',
}

const releasedStates = ['not_required', 'validated', 'review_due']

const shortDate = (value) => (/^\d{4}-\d{2}-\d{2}/.test(String(value ?? '')) ? `${value.slice(8, 10)}/${value.slice(5, 7)}/${value.slice(0, 4)}` : '')

/** Maps a row of `results.equipment-options` to a combobox option. */
export function equipmentOption(row) {
    const state = equipmentState(row)

    return {
        value: row.value,
        label: row.label,
        metrology_status: row.metrology_status,
        next_calibration_date: row.next_calibration_date ?? null,
        verification_due_on: row.verification_due_on ?? null,
        disabled: row.ready === false || state?.released === false,
        optionDetail: row.metrology_label || state?.label || '',
    }
}

/**
 * The equipment field's value for a result: what the analyst chose, or the
 * equipment already recorded with the result.
 *
 * @param {{ equipment_id?: object|number|null, extra_data?: object }} result
 * @returns {{ value: number, label: string, metrology_status?: string, next_calibration_date?: string|null }|null}
 */
export function equipmentOfResult(result) {
    if (result?.equipment_id && typeof result.equipment_id === 'object') {
        return result.equipment_id
    }

    const evidence = result?.extra_data?.equipment

    if (!evidence?.equipment_id) {
        return null
    }

    return {
        value: evidence.equipment_id,
        label: [evidence.code, evidence.name].filter(Boolean).join(' ') || `Equipamento #${evidence.equipment_id}`,
        metrology_status: evidence.metrology_status,
        next_calibration_date: evidence.next_calibration_date ?? null,
        ...(evidence.control && { control: evidence.control, verification_due_on: evidence.control.verification_due_on }),
    }
}

/**
 * @param {{ metrology_status?: string, next_calibration_date?: string|null }|null} equipment
 * @returns {{ tone: 'ok'|'wait'|'bad'|'neutral', label: string, detail: string, released: boolean }|null}
 */
export function equipmentState(equipment) {
    if (!equipment?.metrology_status) {
        return null
    }

    const operational = equipment.ready !== false && !equipment.disabled && (!equipment.control || equipment.control.state === 'available')
    const released = operational && releasedStates.includes(equipment.metrology_status)
    if (!operational) {
        return {
            tone: 'bad',
            label: equipment.metrology_label || equipment.optionDetail || 'Equipamento indisponível',
            detail: 'Seleccione outro equipamento ou conclua o seguimento antes do ensaio.',
            released,
        }
    }
    const verification = shortDate(equipment.verification_due_on)
    const next = shortDate(equipment.next_calibration_date)
    const tone = { validated: 'ok', review_due: 'wait', not_required: 'neutral' }[equipment.metrology_status] ?? 'bad'

    return {
        tone,
        label: released && equipment.control?.verified_on ? 'Uso autorizado' : stateLabels[equipment.metrology_status] ?? equipment.metrology_status,
        detail: released
            ? [next && 'Próxima calibração: ' + next, verification && 'Verificação válida até ' + verification].filter(Boolean).join(' · ')
            : 'Não está liberado para ensaio. O resultado será recusado até a metrologia ser regularizada.',
        released,
    }
}

/**
 * Cites one equipment on every result that has none yet (calculated results
 * are derived values and cite nothing).
 *
 * @returns {number} how many results were filled
 */
export function applyEquipmentToAll(results, equipment) {
    if (!equipment || equipment.disabled || equipmentState(equipment)?.released === false) return 0
    let filled = 0

    for (const result of results ?? []) {
        if (!result.requires_calculation && !equipmentOfResult(result)) {
            result.equipment_id = equipment
            filled += 1
        }
    }

    return filled
}
