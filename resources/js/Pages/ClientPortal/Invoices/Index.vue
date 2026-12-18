<script setup>
import { formatCurrency, formatDate, paymentStatuses } from "@/Utils/presentation.mjs";
import PortalDocumentLibrary from "@/Components/portal/PortalDocumentLibrary.vue";
import PortalLayout from "@/Shared/Layouts/PortalLayout.vue";
import { Banknote as BanknotesIcon } from "@lucide/vue";

defineOptions({ layout: PortalLayout });

defineProps({
  record: { type: Object, default: () => ({ data: [], meta: {} }) },
  query: { type: Object, default: () => ({}) },
});

function mapInvoice(invoice) {
  const payment = paymentStatuses[invoice.payment_status];

  return {
    id: invoice.id,
    reference: invoice.inv_no,
    date: invoice.date,
    total: invoice.total,
    status: payment?.label ?? "Por confirmar",
    tone: payment?.tone ?? "neutral",
    description: invoice.description,
    details: [
      { label: "Vencimento", value: formatDate(invoice.due_date) },
      { label: "Em aberto", value: invoice.payment_status === "unpaid" ? formatCurrency(invoice.amount_due) : null },
      { label: "Referência interna", value: invoice.internal_ref },
    ],
  };
}

</script>

<template>
  <PortalDocumentLibrary
    :record="record"
    :query="query"
    title="Facturas"
    kicker="Conta corrente"
    description="Consulte documentos emitidos, saldos pendentes e o PDF fiscal associado a cada factura."
    entity-label="factura"
    :icon="BanknotesIcon"
    download-route="portal.invoices.getInvoicePDF"
    support-type="billing_support"
    support-title="Apoio sobre facturação"
    value-metric-label="Facturado nesta página"
    :map-record="mapInvoice"
  />
</template>
