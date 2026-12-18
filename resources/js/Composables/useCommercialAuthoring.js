const optionValue = (value) => value && typeof value === 'object' ? value.value || null : value || null;

export function quoteSiteLabel(quote) {
    return quote.warehouse?.trim() || quote.warehouse_id?.address?.trim() || quote.warehouse_id?.name?.trim()
        || quote.warehouse_id?.code || 'Local não disponível';
}

export function quoteBillingLabel(quote) {
    return quote.invoice_id || quote.converted_to_invoice ? 'Facturada' : 'Não facturada';
}

export function prepareQuoteLine(line = {}) {
    return {
        ...line,
        catalog_type: line.catalog_type ?? line.item_id?.catalog_type ?? '',
        agreed_unit_price: line.agreed_unit_price ?? line.item_id?.price ?? 0,
        discount_mode: line.discount_mode ?? (line.discount_id === 2 ? 'fixed' : 'percentage'),
        discount_value: line.discount_value ?? line.discount_amount ?? 0,
        qty: line.qty ?? 1,
    };
}

export function selectQuoteCatalog(line) {
    line.catalog_type = line.item_id?.catalog_type ?? '';
    line.agreed_unit_price = line.item_id?.price ?? 0;
}

export function quotePayload(data) {
    const payload = {};
    for (const key of ['customer_id', 'warehouse_id', 'date', 'due_date', 'internal_ref', 'description', 'obs', 'use_matrix_price', 'is_service']) {
        if (data[key] !== undefined) payload[key] = ['customer_id', 'warehouse_id'].includes(key) ? optionValue(data[key]) : data[key];
    }
    payload.items = data.items.map((line) => ({
        catalog_type: line.catalog_type,
        item_id: optionValue(line.item_id),
        unit_id: optionValue(line.unit_id),
        collection_product_id: line.itemable_type === 'collectionproduct' ? optionValue(line.itemable_id) : null,
        qty: line.qty,
        agreed_unit_price: line.agreed_unit_price,
        discount_mode: line.discount_mode,
        discount_value: line.discount_value,
        obs: line.obs || null,
    }));
    return payload;
}

const limit = 9999999999n;
const amount = (value) => Number(value) / 100;
function scaled(value) {
    const text = String(value ?? '');
    if (!/^\d{1,8}(\.\d{1,2})?$/.test(text)) return null;
    const [integer, fraction = ''] = text.split('.');
    return BigInt(integer) * 100n + BigInt(fraction.padEnd(2, '0'));
}

// Pro forma and direct invoice discounts are per unit. Proposal discounts apply once to the extended line.
function priceLine(item, perUnit) {
    const price = scaled(perUnit ? item.agreed_unit_price : item.unit_price);
    const quantity = scaled(item.qty);
    const value = scaled(item.discount_value);
    const source = perUnit ? item.item_id : item;
    const rate = source?.charge_tax ? scaled(source.tax_percentage ?? 0) : 0n;
    if (price == null || !quantity || value == null || rate == null || rate > 10000n) return null;
    if (item.discount_mode === 'percentage' && value > 10000n) return null;

    const basis = perUnit ? price : (price * quantity + 50n) / 100n;
    const discount = item.discount_mode === 'percentage' ? (basis * value + 5000n) / 10000n : value;
    if (basis > limit || discount > basis) return null;
    const subtotal = perUnit ? ((price - discount) * quantity + 50n) / 100n : basis - discount;
    const discountTotal = perUnit ? (discount * quantity + 50n) / 100n : discount;
    const tax = (subtotal * rate + 5000n) / 10000n;
    if (subtotal + tax > limit || discountTotal > limit) return null;

    return {
        product_price: amount(price), unit_price: amount(perUnit ? price - discount : price),
        total: amount(subtotal), discount_amount: amount(discount), discount_total: amount(discountTotal),
        tax_amount: amount(tax), gross: amount(subtotal + tax), tax: amount(rate), valid: true,
    };
}

export function quoteLinePreview(item) {
    const prices = priceLine(item, true);
    return {
        item, id: item.id, qty: item.qty, obs: item.obs, item_id: item.item_id, item_description: item.item_id?.label ?? item.item_description,
        unit_id: item.unit_id,
        ...(prices ?? { unit_price: 0, total: 0, discount_amount: 0, discount_total: 0, tax_amount: 0, valid: false }),
    };
}

export function prepareProposalLine(item = {}) {
    const fixed = Number(item.discount_amount) > 0 && !Number(item.discount_percentage);
    const sourceId = item.itemable_id ?? null;
    return {
        service: sourceId ? { value: sourceId, label: item.label ?? item.item_description, itemable_type: item.itemable_type } : null,
        item_description: item.item_description ?? '',
        item_id: item.item_id ?? sourceId,
        standard_id: item.standard_id ?? null, unit_id: item.unit_id ?? null,
        qty: item.qty ?? 1, unit_price: item.unit_price ?? item.price ?? '',
        discount_mode: fixed ? 'fixed' : 'percentage', discount_value: fixed ? item.discount_amount : item.discount_percentage ?? 0,
        discount_id: item.discount_id ?? null, tax_id: item.tax_id ?? null,
        charge_tax: item.charge_tax ?? false, tax_percentage: item.tax_percentage ?? 0,
        withhold_tax: item.withhold_tax ?? false, exemption_id: item.exemption_id ?? null, exemption_code: item.exemption_code ?? null,
        obs: item.obs ?? '',
    };
}

export function proposalPreview(items) {
    const rows = items.map(item => priceLine(item, false));
    const complete = items.filter((item, index) => item.item_description.trim() && item.unit_id && rows[index]).length;
    return { rows, complete, totals: rows.length ? sumPrices(rows) : null };
}

export function proposalPayload(data) {
    const { revision, revision_reason, customer_id, warehouse_id, department_id, template_id, items, ...shared } = data;
    return {
        ...shared,
        ...(revision ? { revision, revision_reason } : {
            customer_id: optionValue(customer_id), warehouse_id: optionValue(warehouse_id),
            department_id: optionValue(department_id), template_id: optionValue(template_id),
        }),
        items: items.map(({ key, service, discount_mode, discount_value, ...line }) => ({
            ...line, itemable_id: service?.value ?? null, itemable_type: service?.itemable_type ?? null,
            discount_amount: discount_mode === 'fixed' ? discount_value : 0,
            discount_percentage: discount_mode === 'percentage' ? discount_value : 0,
        })),
    };
}

export function invoicePayload(data) {
    return {
        ...quotePayload(data),
        type_id: data.type_id,
        assign_lab_code: data.assign_lab_code,
        labcode_id: data.assign_lab_code ? optionValue(data.labcode_id) : null,
    };
}

export function quoteTotals(rows) {
    return rows.some(row => !row.item_id?.value) ? null : sumPrices(rows);
}

function sumPrices(rows) {
    const totals = { subtotal: 0, discount: 0, tax: 0, total: 0 };
    for (const row of rows) {
        if (!row?.valid) return null;
        totals.subtotal += Math.round(row.total * 100);
        totals.discount += Math.round(row.discount_total * 100);
        totals.tax += Math.round(row.tax_amount * 100);
    }
    totals.total = totals.subtotal + totals.tax;
    if (Object.values(totals).some(value => value > 9999999999)) return null;
    return { subtotal: totals.subtotal / 100, discount: totals.discount / 100, tax: totals.tax / 100, total: totals.total / 100 };
}

export function receiptPreview(items) {
    let paid = 0n;
    let due = 0n;
    let valid = items.length > 0;
    const seen = new Set();
    const lines = items.map(item => {
        const balance = scaled(item.invoice.amount_due);
        const payment = scaled(String(item.paid_amount).trim().replace(',', '.'));
        let problem = '';
        if (seen.has(item.invoice.id)) problem = 'Esta factura já está incluída.';
        else if (!balance) problem = 'Seleccione uma factura com saldo em dívida.';
        else if (!payment) problem = 'Indique um montante positivo com até duas casas decimais.';
        else if (payment > balance) problem = 'O valor recebido excede o saldo em dívida.';
        seen.add(item.invoice.id);
        if (problem) {
            valid = false;
            return { problem, remaining: null };
        }
        paid += payment;
        due += balance;
        return { problem, remaining: amount(balance - payment) };
    });
    return { lines, valid, total: valid ? amount(paid) : null, remaining: valid ? amount(due - paid) : null };
}

export function receiptPayload(data) {
    return {
        customer_id: optionValue(data.customer_id), warehouse_id: optionValue(data.warehouse_id),
        obs: data.obs || null, context_lab_id: data.context_lab_id,
        formatted_items: data.items.map(item => ({
            invoice_id: item.invoice.id, payment_id: optionValue(item.payment_id),
            paid_amount: String(item.paid_amount).trim().replace(',', '.'), obs: item.obs || null,
        })),
    };
}

export function creditPreview(invoice, draft) {
    const cancel = draft.reason === 'A';
    const due = scaled(invoice?.amount_due);
    let subtotal = 0n;
    let vat = 0n;
    let count = 0;
    const lines = draft.items.map((line, index) => {
        if (!cancel && !line.selected) return null;
        const original = invoice.items[index];
        const position = count++;
        const net = scaled(original.total);
        const tax = scaled(original.tax_amount);
        const units = scaled(original.qty);
        const previous = scaled(original.credited_total);
        const previousTax = scaled(original.credited_tax);
        const monetary = !cancel && line.mode === 'amount';
        const available = scaled(original.remaining_qty);
        const value = cancel ? units : scaled(String(line.value).trim().replace(',', '.'));
        if (!value || !units) return { problem: 'Indique um valor positivo com até duas casas decimais.' };
        if (value > (monetary ? net - previous : available)) return { problem: 'O valor excede o disponível para este artigo.' };

        // Allocate cumulatively so that the last credit absorbs any fractional cent.
        const totalNet = cancel ? net : monetary ? previous + value : (net * (units - available + value) + units / 2n) / units;
        const totalVat = totalNet === net ? tax : (tax * totalNet + net / 2n) / net;
        const credit = totalNet - previous;
        const lineTax = totalVat - previousTax;
        if (!cancel && credit <= 0n) return { problem: 'A quantidade indicada não gera crédito.' };
        subtotal += credit;
        vat += lineTax;
        return { position, net: amount(credit), tax: amount(lineTax), total: amount(credit + lineTax) };
    });
    const total = subtotal + vat;
    const problem = !invoice ? 'Seleccione uma factura em dívida.'
        : invoice.problem ? invoice.problem
        : cancel && !invoice.can_cancel ? 'Esta factura já tem pagamentos ou notas anteriores.'
        : !count ? 'Seleccione pelo menos um artigo a creditar.'
        : count > 500 && !cancel ? 'Pode rectificar até 500 artigos por nota.'
        : lines.some(line => line?.problem) ? 'Reveja os valores dos artigos seleccionados.'
        : !total || total > due ? 'O crédito deve ser positivo e não pode exceder o saldo em dívida.'
        : '';
    return {
        lines, count, problem, subtotal: problem ? null : amount(subtotal), tax: problem ? null : amount(vat),
        total: problem ? null : amount(total), remaining: problem ? null : amount(due - total),
    };
}

export function creditPayload(data) {
    const payload = {
        context_lab_id: data.context_lab_id, invoice_id: data.invoice_id, revision: data.revision,
        reason: data.reason, internal_ref: data.internal_ref || null, obs: data.obs || null,
    };
    if (data.reason === 'R') {
        payload.items = data.items.filter(line => line.selected).map(line => ({
            invoice_item_id: line.invoice_item_id, mode: line.mode, value: String(line.value).trim().replace(',', '.'), obs: line.obs || null,
        }));
    }
    return payload;
}

export function saveCommercialForm(form, url, method, onSuccess = () => {}, serialize = quotePayload) {
    if (form.processing) return;
    form.clearErrors('request');
    try {
        form.transform(serialize)[method](url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess,
            onNetworkError: () => {
                form.setError('request', 'Ligação interrompida. O rascunho foi preservado. Verifique o registo antes de repetir.');
                return false;
            },
            onHttpException: () => {
                form.setError('request', 'Não foi possível confirmar a gravação. O rascunho foi preservado. Verifique o registo antes de repetir.');
                return false;
            },
        });
    } catch {
        form.setError('request', 'Não foi possível iniciar o pedido. O rascunho foi preservado.');
    }
}
