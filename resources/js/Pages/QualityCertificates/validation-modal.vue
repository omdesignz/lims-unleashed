<script setup>
import Modal from "@/Components/modal.vue";
import Combobox from "@/Components/combobox.vue";
import DocumentValidationSignature from "@/Components/document-validation-signature.vue";
import StatusChip from "@/Components/plano/StatusChip.vue";
import { computed } from "vue";
import { Link, useForm } from "@inertiajs/vue3";
import { DialogTitle } from "@headlessui/vue";
import { sampleDate } from "@/Utils/samplePresentation";
import { historyText, limitsText, unusual } from "@/Support/certificates.mjs";

/**
 * Validating a certificate signs every result behind it, so the validator sees each
 * result with who inserted, verified and approved it. When the responsible validator
 * is absent, a colleague signs on their behalf: the signer stays accountable and the
 * absent validator is recorded alongside.
 */
const props = defineProps({
  show: { type: Boolean, default: true },
  record: { type: Object, default: () => ({}) },
  action: { type: String, default: "approve" },
  title: { type: String, default: "" },
  url: { type: String, required: true },
  release: { type: Object, default: () => ({}) },
  results: { type: Array, default: () => [] },
  // What ISO/IEC 17025 asks the report to carry and is not there yet.
  requirements: { type: Array, default: () => [] },
  validators: { type: Array, default: () => [] },
});

const emit = defineEmits(["close", "after-leave"]);

const certificate = computed(() => props.record?.data ?? {});
const validated = computed(() => Boolean(certificate.value.validated_at));
const ready = computed(() => !validated.value && props.release.ready);
const pending = computed(() => Math.max(0, (props.release?.results ?? 0) - (props.release?.approved ?? 0)));

const odd = computed(() => unusual(props.results));

const form = useForm({
  signature: null,
  approve_on_behalf_of: false,
  signed_by_user_id: null,
});

const identity = computed(() => [
  ["Boletim", certificate.value.code || `#${certificate.value.id}`],
  ["Código laboratorial", certificate.value.lab_code || "—"],
  ["Cliente", certificate.value.customer || "—"],
  ["Produto", certificate.value.product || "—"],
]);

function closeModal() {
  emit("close");
}

function toggleOnBehalfOf() {
  form.approve_on_behalf_of = !form.approve_on_behalf_of;

  if (!form.approve_on_behalf_of) {
    form.signed_by_user_id = null;
  }
}

function submit() {
  if (!ready.value || form.processing || !form.signature || (form.approve_on_behalf_of && !form.signed_by_user_id)) return;
  form
    .transform((data) => ({
      signature: data.signature,
      approve_on_behalf_of: data.approve_on_behalf_of,
      signed_by_user_id: data.approve_on_behalf_of ? data.signed_by_user_id : null,
    }))
    .post(props.url, { preserveScroll: true, preserveState: false, onSuccess: closeModal });
}

</script>

<template>
  <Modal :show="show" :closeable="!form.processing" max-width="5xl" @close="closeModal" @after-leave="emit('after-leave')">
    <form class="min-w-0 space-y-6 p-5 sm:p-6" @submit.prevent="submit">
      <header class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0">
          <p class="pl-k pl-muted">Validação e assinatura</p>
          <DialogTitle as="h2" class="pl-d3 mt-1">{{ title || "Validação do Boletim de Resultados" }}</DialogTitle>
          <p v-if="validated" class="mt-1 text-sm text-[var(--pl-muted)]">
            Validado por {{ certificate.validated_by_user || 'validador registado' }} em {{ sampleDate(certificate.validated_at, true) }}.
            Para corrigir o boletim, consulte as revisões ISO.
          </p>
          <p v-else class="mt-1 text-sm text-[var(--pl-muted)]">Ao assinar, confirma todos os resultados abaixo. Depois de validado, o boletim só muda através de uma revisão ISO.</p>
        </div>
        <StatusChip :tone="ready || validated ? 'ok' : 'wait'">{{ validated ? "Validado" : ready ? "Pronto a validar" : pending ? `${pending} por aprovar` : "Validação bloqueada" }}</StatusChip>
      </header>

      <dl class="pl-panel pl-facts pl-facts-2">
        <div v-for="[label, value] in identity" :key="label" class="pl-fact"><dt>{{ label }}</dt><dd>{{ value }}</dd></div>
      </dl>

      <section v-if="!validated && (odd.length || requirements.length)" class="pl-panel" aria-labelledby="certificate-attention">
        <div class="pl-panel-head"><h3 id="certificate-attention" class="pl-k">Veja antes de assinar</h3></div>
        <ul class="text-sm">
          <li v-for="result in odd" :key="`odd-${result.id}`" class="border-b border-[var(--pl-line)] px-4 py-3"><strong>{{ result.parameter }}: {{ result.value }} {{ result.unit }}</strong> está fora do habitual. {{ historyText(result.history) }}.</li>
          <li v-for="one in requirements" :key="one.label" class="border-b border-[var(--pl-line)] px-4 py-3 last:border-b-0"><strong>{{ one.label }}</strong> <span class="pl-num text-xs text-[var(--pl-muted)]">{{ one.clause }}</span><span class="block" :class="one.state === 'missing' ? 'text-[var(--pl-bad)]' : 'text-[var(--pl-muted)]'">{{ one.detail }}</span></li>
        </ul>
      </section>

      <section class="pl-panel" tabindex="0" aria-labelledby="certificate-results">
        <div class="pl-panel-head">
          <h3 id="certificate-results" class="pl-k">{{ validated ? "Resultados do boletim" : "Resultados a validar" }}</h3>
          <span class="pl-k pl-faint pl-num">{{ release.approved ?? 0 }} / {{ release.results ?? results.length }} aprovados</span>
        </div>
        <DataTable v-if="results.length">
          <thead>
            <tr>
              <th scope="col">Parâmetro</th>
              <th scope="col">Resultado</th>
              <th scope="col">Limite</th>
              <th scope="col">Inserido</th>
              <th scope="col">Verificado</th>
              <th scope="col">Aprovado</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="result in results" :key="result.id">
              <td>{{ result.parameter || `Resultado #${result.id}` }}</td>
              <td class="pl-num">
                {{ result.value ?? "—" }}<template v-if="result.uncertainty"> ± {{ result.uncertainty }}</template>
                <span v-if="result.unit" class="ml-1 text-[var(--pl-muted)]">{{ result.unit }}</span>
              </td>
              <td><span v-if="limitsText(result)" class="pl-num">{{ limitsText(result) }}</span><span v-else class="text-[var(--pl-muted)]">Sem limite</span><span v-if="result.conforms === false" class="block text-xs font-semibold text-[var(--pl-bad)]">Não conforme</span></td>
              <td v-for="stage in ['inserted', 'verified', 'approved']" :key="stage">
                <template v-if="result[stage]?.at">
                  <span class="block">{{ result[stage].by || "—" }}</span>
                  <span class="pl-num block text-xs text-[var(--pl-muted)]">{{ sampleDate(result[stage].at, true) }}</span>
                </template>
                <StatusChip v-else tone="wait">Pendente</StatusChip>
              </td>
            </tr>
          </tbody>
        </DataTable>
        <p v-else class="p-4 text-sm text-[var(--pl-muted)]">Este boletim ainda não tem resultados registados.</p>
      </section>

      <p v-if="!validated && !ready" class="ds-field-error" role="alert">{{ release.blocking_reason || "Confirme o âmbito e as aprovações antes de validar o boletim." }}</p>

      <template v-if="ready">
        <DocumentValidationSignature title="Assinatura do validador" @save="form.signature = $event" />
        <p v-if="form.errors.signature" class="ds-field-error" role="alert">{{ form.errors.signature }}</p>

        <section v-if="validators.length" class="pl-panel">
          <div class="flex items-center justify-between gap-4 p-4">
            <div class="min-w-0">
              <h3 class="text-sm font-semibold">Assinar em nome de outro validador</h3>
              <p class="mt-1 text-sm text-[var(--pl-muted)]">Para ausências do validador responsável. A sua assinatura e identidade ficam registadas, junto com o validador ausente.</p>
            </div>
            <button
              type="button"
              role="switch"
              :aria-checked="form.approve_on_behalf_of"
              aria-label="Assinar em nome de outro validador"
              :class="['relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-[var(--ds-focus)]', form.approve_on_behalf_of ? 'bg-[var(--pl-accent)]' : 'bg-[var(--pl-line-strong)]']"
              @click="toggleOnBehalfOf"
            >
              <span :class="['h-4 w-4 rounded-full bg-[var(--pl-raised)] transition-transform', form.approve_on_behalf_of ? 'translate-x-6' : 'translate-x-1']" />
            </button>
          </div>
          <div v-if="form.approve_on_behalf_of" class="ds-field-group border-t border-[var(--pl-line)] p-4">
            <Combobox title-label="Validador ausente" :options="validators" :has-error="Boolean(form.errors.signed_by_user_id)"
              :model-value="validators.find(user => user.value === form.signed_by_user_id) ?? null" placeholder="Pesquisar validador do laboratório"
              @update:model-value="form.signed_by_user_id = $event?.value ?? null" />
            <p v-if="form.errors.signed_by_user_id" class="ds-field-error" role="alert">{{ form.errors.signed_by_user_id }}</p>
          </div>
        </section>
      </template>

      <footer class="flex flex-col-reverse gap-2 border-t border-[var(--pl-line)] pt-5 sm:flex-row sm:items-center sm:justify-end">
        <button type="button" class="ds-button ds-button-quiet" :disabled="form.processing" @click="closeModal">{{ ready ? "Cancelar" : "Fechar" }}</button>
        <Link v-if="validated" :href="route('qualitycertificates.iso-revisions.index', { certificate: certificate.id })" class="ds-button ds-button-primary">Revisões ISO</Link>
        <button
          v-if="ready"
          type="submit"
          class="ds-button ds-button-primary"
          :disabled="form.processing || !ready || !form.signature || (form.approve_on_behalf_of && !form.signed_by_user_id)"
        >
          {{ form.processing ? "A validar…" : "Validar e assinar boletim" }}
        </button>
      </footer>
    </form>
  </Modal>
</template>
