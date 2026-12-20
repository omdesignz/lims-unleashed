<script setup>
import Layout from "@/Shared/Layouts/Layout.vue";
import PageHeader from "@/Components/plano/PageHeader.vue";
import NextStepBar from "@/Components/plano/NextStepBar.vue";
import StatusChip from "@/Components/plano/StatusChip.vue";
import DocumentShareModal from "@/Components/documents/DocumentShareModal.vue";
import CertificateResults from "@/Components/certificates/CertificateResults.vue";
import CertificateRequirements from "@/Components/certificates/CertificateRequirements.vue";
import { computed, onBeforeUnmount, ref } from "vue";
import { Link } from "@inertiajs/vue3";
import { usePermission } from "@/Composables/usePermissions";
import { ArrowRight as ArrowRightIcon, Download as DocumentArrowDownIcon } from "@lucide/vue";
import { deliveryStates, openRequirements, unusual } from "@/Support/certificates.mjs";
import { counted, formatDate, timeFromNow } from "@/Utils/presentation.mjs";

defineOptions({ layout: Layout });

/**
 * The certificate dossier. It is generated from approved results, validated once with
 * the validator's signature and, after that, changed only through ISO revisions. The
 * release gate shown here is the same rule the validation enforces.
 */
const props = defineProps({
  record: { type: Object, default: () => ({ data: {} }) },
  release: { type: Object, default: () => ({}) },
  // Null when the person may read certificates but not results.
  results: { type: Array, default: null },
  requirements: { type: Array, default: () => [] },
  deliveries: { type: Array, default: () => [] },
  verificationUrl: { type: String, default: null },
});

const { hasPermission } = usePermission();
const shareOpen = ref(false);

const certificate = computed(() => props.record?.data ?? {});
const validated = computed(() => Boolean(certificate.value.validated_at));
const ready = computed(() => Boolean(props.release?.ready));
const pending = computed(() => Math.max(0, (props.release?.results ?? 0) - (props.release?.approved ?? 0)));
const pdfUrl = computed(() => (certificate.value.id && !props.release.withdrawn && hasPermission("validate_quality_certificates") ? route("qualitycertificates.getPDF", { id: certificate.value.id }) : null));
const title = computed(() => `Boletim ${certificate.value.code || `#${certificate.value.id}`}`);

const state = computed(() => {
  if (certificate.value.deleted) {
    return { tone: "neutral", label: "Arquivado" };
  }
  if (props.release.withdrawn) {
    return { tone: "bad", label: "Retirado" };
  }
  if (validated.value) {
    return { tone: "done", label: "Validado" };
  }

  return ready.value ? { tone: "ok", label: "Pronto a validar" } : { tone: "wait", label: pending.value > 0 ? "Aguarda aprovação" : "Requer revisão técnica" };
});

const identity = computed(() => [
  ["Cliente", certificate.value.customer],
  ["Local", certificate.value.warehouse],
  ["Produto", certificate.value.product],
  ["Código laboratorial", certificate.value.lab_code],
  ["Emitido em", formatDate(certificate.value.created_at, true)],
  ["Emitido por", certificate.value.user?.name],
]);

const resultStages = computed(() => [
  ["Resultados", props.release?.results ?? 0],
  ["Inseridos", props.release?.inserted ?? 0],
  ["Verificados", props.release?.verified ?? 0],
  ["Aprovados", props.release?.approved ?? 0],
]);

const validation = computed(() => {
  if (!validated.value) {
    return null;
  }

  return {
    by: certificate.value.validated_by_user || "—",
    onBehalfOf: certificate.value.validated_on_behalf_of_user,
    at: formatDate(certificate.value.validated_at, true),
  };
});

const places = computed(() => ({
  sample: props.release.sample && { label: "Abrir amostra", url: props.release.sample.url },
  results: props.release.sample && { label: "Abrir amostra", url: props.release.sample.url },
  customer: certificate.value.customer_id && hasPermission("view_customers") && { label: "Abrir cliente", url: route("customers.show", certificate.value.customer_id) },
  settings: hasPermission("view_settings") && { label: "Abrir definições", url: route("generalsettings.index") },
}));
const reservations = computed(() => {
  const missing = openRequirements(props.requirements).filter((one) => one.state === "missing").length;
  const odd = unusual(props.results).length;

  return [missing && counted(missing, "ponto da norma em falta", "pontos da norma em falta"), odd && counted(odd, "valor fora do habitual", "valores fora do habitual")].filter(Boolean).join(" e ");
});
const delivered = computed(() => props.deliveries.find((delivery) => delivery.status === "sent"));
const toSend = computed(() => validated.value && !props.release.withdrawn && (!delivered.value || delivered.value.outdated));

const copied = ref("");
let forget;
async function copyAddress() {
  clearTimeout(forget);
  copied.value = await navigator.clipboard.writeText(props.verificationUrl).then(() => "Copiado", () => "Não foi possível copiar");
  forget = setTimeout(() => { copied.value = ""; }, 2500);
}
onBeforeUnmount(() => clearTimeout(forget));
</script>

<template>
  <div class="pl-page" data-template="dossier">
    <PageHeader
      :crumbs="[{ title: 'Certificados', url: route('qualitycertificates.index') }, { title: certificate.code || `#${certificate.id}` }]"
      :title="title"
      :lede="[certificate.customer, certificate.product, certificate.lab_code].filter(Boolean).join(' · ') || 'Boletim de resultados'"
    >
      <template #badges><StatusChip :tone="state.tone">{{ state.label }}</StatusChip></template>
      <template #actions>
        <a v-if="pdfUrl" :href="pdfUrl" target="_blank" rel="noopener" class="ds-button ds-button-secondary">PDF<span class="sr-only"> (abre noutra janela)</span></a>
        <button v-if="!release.withdrawn" type="button" class="ds-button ds-button-secondary" @click="shareOpen = true">Enviar</button>
        <Link
          v-if="!validated && hasPermission('edit_quality_certificates')"
          :href="route('qualitycertificates.edit', { certificate: certificate.id })"
          class="ds-button ds-button-quiet"
        >Observação</Link>
      </template>
    </PageHeader>

    <div class="pl-dossier-grid">
      <div class="grid min-w-0 gap-6">
        <p v-if="!validated && release.blocking_reason" role="status" class="pl-banner pl-banner-warn text-sm">{{ release.blocking_reason }}</p>
        <CertificateResults v-if="results" :results="results" :approved="release.approved" />
        <section v-else class="pl-panel" aria-labelledby="release-title">
          <div class="pl-panel-head">
            <h2 id="release-title" class="pl-k">Resultados</h2>
            <StatusChip :tone="ready ? 'ok' : 'wait'">{{ ready ? "Todos aprovados" : pending > 0 ? `${pending} por aprovar` : "Requer revisão técnica" }}</StatusChip>
          </div>
          <dl class="pl-facts pl-facts-2">
            <div v-for="[label, value] in resultStages" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd class="pl-num">{{ value }}</dd></div>
          </dl>
        </section>

        <CertificateRequirements v-if="requirements.length" :requirements="requirements" :places="places" />

        <section class="pl-panel" aria-labelledby="identity-title">
          <div class="pl-panel-head"><h2 id="identity-title" class="pl-k">Identificação</h2><span class="pl-k pl-faint">Fixa desde a recepção</span></div>
          <dl class="pl-facts pl-facts-2">
            <div v-for="[label, value] in identity" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd>{{ value || "—" }}</dd></div>
          </dl>
          <div class="grid gap-2 border-t border-[var(--pl-line)] p-4">
            <h3 class="pl-k pl-muted">Observação</h3>
            <p class="text-sm">{{ certificate.obs || "Sem observação." }}</p>
          </div>
        </section>

      </div>

      <aside class="grid min-w-0 gap-6">
        <section class="pl-panel">
          <div class="pl-panel-head"><h2 class="pl-k">Dossier</h2><span class="pl-k pl-faint">{{ certificate.lab_code || "Sem código" }}</span></div>
          <Link v-if="release.sample" :href="release.sample.url" class="pl-row"><span>Amostra <span class="pl-num">{{ release.sample.code }}</span></span><ArrowRightIcon class="h-4 w-4" aria-hidden="true" /></Link>
          <Link v-if="release.proposal" :href="release.proposal.url" class="pl-row"><span>Proposta <span class="pl-num">{{ release.proposal.code }}</span></span><ArrowRightIcon class="h-4 w-4" aria-hidden="true" /></Link>
          <Link :href="route('qualitycertificates.iso-revisions.index', { certificate: certificate.id })" class="pl-row">
            <span>Revisões ISO<span v-if="release.revision" class="pl-num pl-muted"> · v{{ release.revision }}</span></span><ArrowRightIcon class="h-4 w-4" aria-hidden="true" />
          </Link>
          <a v-if="pdfUrl" :href="pdfUrl" target="_blank" rel="noopener" class="pl-row"><span>PDF do boletim<span class="sr-only"> (abre noutra janela)</span></span><DocumentArrowDownIcon class="h-4 w-4" aria-hidden="true" /></a>
        </section>

        <section v-if="validated" class="pl-panel" aria-labelledby="delivery-title">
          <div class="pl-panel-head"><h2 id="delivery-title" class="pl-k">Entregas por e-mail</h2><button v-if="!release.withdrawn" type="button" class="ds-link" @click="shareOpen = true">Enviar</button></div>
          <p v-if="toSend" class="border-b border-[var(--pl-line)] p-4 text-sm" :class="{ 'text-[var(--pl-bad)]': delivered }">{{ delivered ? "O cliente recebeu uma revisão anterior. Envie a que está em vigor." : "Ainda não foi enviado." }}</p>
          <ul v-if="deliveries.length">
            <li v-for="delivery in deliveries" :key="delivery.id" class="grid grid-cols-[minmax(0,1fr)_auto] gap-x-3 border-b border-[var(--pl-line)] p-4 text-sm last:border-b-0">
              <span class="min-w-0 [overflow-wrap:anywhere]">{{ delivery.recipients.join(", ") }}<span class="block text-xs text-[var(--pl-muted)]">{{ [timeFromNow(delivery.at), delivery.sender].filter(Boolean).join(" · ") }}</span></span>
              <StatusChip :tone="deliveryStates[delivery.status]?.tone">{{ deliveryStates[delivery.status]?.label ?? delivery.status }}</StatusChip>
            </li>
          </ul>
        </section>

        <section v-if="verificationUrl" class="pl-panel" aria-labelledby="genuine-title">
          <div class="pl-panel-head"><h2 id="genuine-title" class="pl-k">Autenticidade</h2><button type="button" class="ds-link" @click="copyAddress">{{ copied || "Copiar endereço" }}</button></div>
          <p class="p-4 text-sm text-[var(--pl-muted)]">O código QR do PDF abre uma página que confirma o número, a revisão e o estado do boletim. Não mostra cliente nem resultados.</p>
          <a :href="verificationUrl" target="_blank" rel="noopener" class="pl-row border-t border-[var(--pl-line)]"><span>Ver a página<span class="sr-only"> (abre noutra janela)</span></span><ArrowRightIcon class="h-4 w-4" aria-hidden="true" /></a>
        </section>

        <section v-if="validation" class="pl-panel" aria-labelledby="validation-title">
          <div class="pl-panel-head"><h2 id="validation-title" class="pl-k">Validação</h2><StatusChip tone="done">Assinado</StatusChip></div>
          <dl class="pl-facts">
            <div class="pl-fact"><dt>Validado por</dt><dd>{{ validation.by }}</dd></div>
            <div class="pl-fact"><dt>Em</dt><dd class="pl-num">{{ validation.at }}</dd></div>
            <div v-if="validation.onBehalfOf" class="pl-fact"><dt>Em nome de</dt><dd>{{ validation.onBehalfOf }}</dd></div>
          </dl>
        </section>
      </aside>
    </div>

    <NextStepBar>
      <template v-if="release.withdrawn">Boletim retirado. A entrega ao cliente está suspensa até à reemissão.</template>
      <template v-else-if="validated">
        Validado por {{ validation.by }}<template v-if="validation.onBehalfOf"> em nome de {{ validation.onBehalfOf }}</template> · {{ validation.at }}. Correcções seguem a revisão ISO.
      </template>
      <template v-else-if="ready && hasPermission('validate_quality_certificates')">{{ reservations ? `Os resultados estão aprovados, mas há ${reservations}. Reveja antes de assinar.` : `Todos os ${release.results} resultados estão aprovados. Reveja-os e assine o boletim.` }}</template>
      <template v-else-if="ready">Todos os resultados estão aprovados. Aguarda um validador com permissão para assinar.</template>
      <template v-else>{{ release.blocking_reason || `Faltam aprovar ${pending} de ${release.results ?? 0} resultados antes da validação.` }}</template>
      <template #actions>
        <Link
          v-if="validated"
          :href="route('qualitycertificates.iso-revisions.index', { certificate: certificate.id })"
          class="ds-button ds-button-secondary"
        >Revisões ISO</Link>
        <Link
          v-else-if="ready && hasPermission('validate_quality_certificates')"
          :href="route('qualitycertificates.getApprove', { id: certificate.id })"
          class="ds-button ds-button-primary"
          preserve-scroll
        >Validar boletim</Link>
        <Link v-else-if="release.sample" :href="release.sample.url" class="ds-button ds-button-secondary">Ver amostra</Link>
      </template>
    </NextStepBar>

    <DocumentShareModal
      :open="shareOpen"
      document-type="quality_certificate"
      :document-id="certificate.id"
      document-label="Boletim analítico"
      :document-number="certificate.code"
      :default-recipients="certificate.recipient_emails || []"
      @close="shareOpen = false"
    />
  </div>
</template>
