<script setup>
import ComplaintFiles from "@/Components/customer-requests/ComplaintFiles.vue";
import { complaintCategories } from "@/Support/complaints.mjs";
import AnalysisSelection from "@/Components/portal/AnalysisSelection.vue";
import RecordSelect from "@/Components/plano/RecordSelect.vue";
import { computed, nextTick, ref, watch } from "vue";
import { readSamples, sampleWindow } from "@/Support/analysisRequest.mjs";
import {
  Download as ArrowDownTrayIcon,
  MapPin as MapPinIcon,
  Plus as PlusIcon,
  Trash2 as TrashIcon,
  CircleUser as UserCircleIcon,
} from "@lucide/vue";

const props = defineProps({
  form: { type: Object, required: true },
  compactSelection: Boolean,
  correcting: Boolean,
  feedback: Object,
  services: { type: Array, default: () => [] },
  categories: { type: Array, default: () => [] },
  profiles: { type: Array, default: () => [] },
  profileDetails: { type: [Array, Object], default: () => ({}) },
  products: { type: Array, default: () => [] },
  matrixes: { type: Array, default: () => [] },
  packagingCategories: { type: Array, default: () => [] },
  warehouse: { type: Object, default: () => ({}) },
});

const emit = defineEmits(["request-type-change"]);

const complaint = computed(() => props.form.request_type === "complaint");
const compact = computed(() => !["analysis_request", "collection_request"].includes(props.form.request_type));
const showOptions = computed(() => Boolean(props.form.errors.title || props.form.errors.preferred_date || props.form.errors.category_id || props.form.errors.priority));

const analysis = computed(() => props.form.request_type === "analysis_request");
const customTitle = computed({
  get: () => props.form.title === props.services.find(service => service.type === "analysis_request")?.title ? "" : props.form.title,
  set: (title) => { props.form.title = title; },
});
const details = computed(() => props.form.details);
const importNotice = ref("");
const importError = ref("");
const samplesPerPage = 10;
const flaggedSample = props.feedback?.row != null ? details.value.samples[props.feedback.row] : null;
const flaggedIndex = computed(() => flaggedSample ? details.value.samples.indexOf(flaggedSample) : -1);
const samplePage = ref(pageFor(Math.max(0, flaggedIndex.value)));
const batch = computed(() => sampleWindow(details.value.samples, samplePage.value, samplesPerPage));
const errorIndex = computed(() => Object.keys(props.form.errors).map(key => key.match(/^details\.samples\.(\d+)/)?.[1]).find(Boolean));
const sampleHeading = ref(null);

function pageFor(index) {
  return Math.floor(index / samplesPerPage) + 1;
}

function showCorrection() {
  const index = flaggedIndex.value;
  if (index < 0) return;
  samplePage.value = pageFor(index);
  nextTick(() => document.getElementById("sample-row-" + index)?.focus());
}

function viewSamples(page) {
  samplePage.value = page;
  nextTick(() => sampleHeading.value?.focus());
}

watch(errorIndex, index => {
  if (index != null) samplePage.value = pageFor(Number(index));
});

function selectPackaging(id) {
  details.value.packaging_id = id;
  details.value.packaging = props.packagingCategories.find(item => item.id === id)?.name ?? "";
}

function firstSample() {
  const { sample_name, lot, quantity } = details.value;
  return { sample_name, lot, quantity };
}

function addBatchSample() {
  if (!details.value.samples.length) {
    details.value.samples.push(firstSample());
  }
  details.value.samples.push({ sample_name: "", lot: "", quantity: "", notes: "" });
  const index = details.value.samples.length - 1;
  samplePage.value = pageFor(index);
  nextTick(() => document.getElementById("sample-name-" + index)?.focus());
}

function removeBatchSample(index) {
  details.value.samples.splice(index, 1);
  samplePage.value = batch.value.current;
  const errors = Object.keys(props.form.errors).filter(key => key.startsWith("details.samples"));
  if (errors.length) props.form.clearErrors(...errors);
  importNotice.value = "";
  if (!details.value.samples.length) {
    Object.assign(details.value, { sample_name: "", lot: "", quantity: "" });
  }
}

function downloadBatchTemplate() {
  const content = "sample_name,lot,quantity,packaging,notes\n";
  const url = URL.createObjectURL(new Blob([content], { type: "text/csv;charset=utf-8" }));
  const link = document.createElement("a");
  link.href = url;
  link.download = "template-pedido-analises.csv";
  link.click();
  URL.revokeObjectURL(url);
}

async function importBatchSamples(event) {
  const file = event.target.files?.[0];
  if (!file) return;
  event.target.value = "";
  importNotice.value = "";
  importError.value = "";
  try {
    const rows = readSamples(await file.text());
    if (!details.value.samples.length && Object.values(firstSample()).some(Boolean)) details.value.samples.push(firstSample());
    samplePage.value = pageFor(details.value.samples.length);
    details.value.samples = details.value.samples.concat(rows);
    importNotice.value = (rows.length === 1 ? "1 linha adicionada." : rows.length + " linhas adicionadas.") + " Confirme os lotes antes do envio.";
  } catch (error) {
    importError.value = error.message || "Não foi possível ler o ficheiro.";
  }
}

function rowError(index) {
  return Object.entries(props.form.errors).find(([key]) => key.startsWith("details.samples." + index + "."))?.[1];
}

function addCollectionItem() {
  props.form.details.items.push({ name: "", quantity: 1, lot: "" });
}

function removeCollectionItem(index) {
  props.form.details.items.splice(index, 1);

  if (!props.form.details.items.length) {
    props.form.details.items.push({ name: "", quantity: 1, lot: "" });
  }
}

</script>

<template>
  <div class="divide-y divide-[var(--ds-border)]">
    <div v-if="feedback" class="px-5 py-4 sm:px-6">
      <div class="space-y-2 border-l-2 border-[var(--pl-accent)] pl-4 text-sm">
        <strong>O laboratório pediu uma correcção</strong>
        <p class="whitespace-pre-wrap wrap-anywhere">{{ feedback.body }}</p>
        <button v-if="flaggedIndex >= 0" type="button" class="ds-link min-h-10" @click="showCorrection">Ir à amostra {{ flaggedIndex + 1 }}</button>
      </div>
    </div>
    <section class="grid gap-3 px-5 sm:grid-cols-2 sm:px-6" :class="compactSelection ? 'py-1' : 'py-4'">
      <div v-if="!compactSelection && !correcting" class="ds-field-group" :class="{ 'sm:col-span-2': analysis }">
        <label for="portal-request-request-type" class="ds-field-label">Serviço <span class="ds-field-required">*</span></label>
        <BaseSelect id="portal-request-request-type" v-model="form.request_type" class="ds-field" @change="emit('request-type-change')">
          <option v-for="service in services" :key="service.type" :value="service.type">{{ service.title }}</option>
        </BaseSelect>
        <p v-if="form.errors.request_type" class="ds-field-error">{{ form.errors.request_type }}</p>
      </div>
      <div v-if="!analysis" class="ds-field-group">
        <label for="portal-request-title" class="ds-field-label">Assunto <span class="ds-field-required">*</span></label>
        <BaseInput id="portal-request-title" v-model="form.title" maxlength="255" type="text" class="ds-field"  :placeholder="complaint ? 'Ex. Relatório sem o anexo de resultados' : 'Resumo claro do que precisa'" :aria-invalid="Boolean(form.errors.title)" />
        <p v-if="form.errors.title" class="ds-field-error">{{ form.errors.title }}</p>
      </div>
      <div v-if="!analysis" class="ds-field-group sm:col-span-2">
        <label for="portal-request-description" class="ds-field-label">{{ complaint ? 'O que aconteceu?' : compact ? 'Mensagem para o laboratório' : 'Descrição do pedido' }} <span class="ds-field-required">*</span></label>
        <textarea id="portal-request-description" v-model="form.description" rows="3" maxlength="5000" class="ds-field min-h-24 resize-y"
          :placeholder="complaint ? 'Indique quando aconteceu, o que esperava e como a situação o afectou.' : compact ? 'Que informação precisa de obter?' : 'Indique o objectivo e as condições especiais do pedido.'" :aria-invalid="Boolean(form.errors.description)" />
        <p v-if="form.errors.description" class="ds-field-error">{{ form.errors.description }}</p>
      </div>
      <template v-if="complaint">
        <BaseSelect v-model="form.complaint_category" label="Tipo de reclamação" :error="form.errors.complaint_category" required>
          <option v-for="(label, value) in complaintCategories" :key="value" :value="value">{{ label }}</option>
        </BaseSelect>
        <BaseInput v-model="form.subject_reference" label="Lote, amostra ou documento" placeholder="Referência, se conhecida" maxlength="255" :error="form.errors.subject_reference" />
        <label class="ds-field-group sm:col-span-2">
          <span class="ds-field-label">Que solução pretende?</span>
          <textarea v-model="form.expected_outcome" rows="2" maxlength="2000" class="ds-field resize-y" placeholder="Opcional · Por exemplo, receber o anexo em falta" />
          <span v-if="form.errors.expected_outcome" class="ds-field-error">{{ form.errors.expected_outcome }}</span>
        </label>
        <ComplaintFiles :form="form" class="sm:col-span-2" label="Fotografias ou documentos" hint="A equipa do laboratório recebe estes ficheiros com a reclamação." />
        <label class="flex min-h-11 items-center gap-3 text-sm sm:col-span-2">
          <CheckboxInput :model-value="form.priority === 'high'" class="ds-checkbox" @update:model-value="form.priority = $event ? 'high' : 'normal'" />
          O problema impede a utilização do serviço ou dos resultados.
        </label>
      </template>
      <details v-else class="sm:col-span-2" :open="(!compact && !analysis) || showOptions">
        <summary class="pl-acc cursor-pointer py-2 text-sm font-semibold">{{ analysis ? 'Data, prioridade e outras opções' : 'Data preferencial, prioridade e categoria' }}</summary>
        <div class="mt-2 grid gap-4 sm:grid-cols-2">
          <div v-if="analysis" class="ds-field-group">
            <label for="portal-request-analysis-title" class="ds-field-label">Assunto personalizado</label>
            <BaseInput id="portal-request-analysis-title" v-model="customTitle" maxlength="255" class="ds-field" placeholder="O título é gerado a partir do produto" />
            <p v-if="form.errors.title" class="ds-field-error">{{ form.errors.title }}</p>
          </div>
          <div class="ds-field-group">
            <label for="portal-request-preferred-date" class="ds-field-label">Data preferencial</label>
            <DateTimePicker id="portal-request-preferred-date" v-model="form.preferred_date" type="date" class="ds-field" :aria-invalid="Boolean(form.errors.preferred_date)" />
            <p v-if="form.errors.preferred_date" class="ds-field-error">{{ form.errors.preferred_date }}</p>
          </div>
          <div class="ds-field-group">
            <label for="portal-request-priority" class="ds-field-label">Prioridade</label>
            <BaseSelect id="portal-request-priority" v-model="form.priority" class="ds-field">
              <option value="low">Baixa</option>
              <option value="normal">Normal</option>
              <option value="high">Alta</option>
            </BaseSelect>
          </div>
          <div class="ds-field-group">
            <label for="portal-request-category-id" class="ds-field-label">Categoria</label>
            <BaseSelect id="portal-request-category-id" v-model="form.category_id" class="ds-field">
              <option :value="null">Selecção automática</option>
              <option v-for="category in categories" :key="category.id" :value="category.id">{{ category.name }}</option>
            </BaseSelect>
            <p v-if="form.errors.category_id" class="ds-field-error">{{ form.errors.category_id }}</p>
          </div>
        </div>
      </details>
    </section>

    <AnalysisSelection v-if="analysis && !compactSelection" class="px-5 py-5 sm:px-6" :form="form" :profiles="profiles"
      :profile-details="profileDetails" :products="products" :matrixes="matrixes" />

    <section v-if="analysis" class="min-w-0 space-y-4 px-5 py-5 sm:px-6">
      <div class="flex flex-wrap items-start justify-between gap-2">
        <div>
          <h3 ref="sampleHeading" tabindex="-1" class="font-semibold">Amostras <span class="pl-num pl-muted ml-1">{{ form.details.samples.length || 1 }}</span></h3>
          <p class="ds-copy mt-1 text-sm">Cada linha corresponde a uma amostra do mesmo produto.</p>
        </div>
        <div class="flex flex-wrap gap-2">
          <button type="button" class="ds-button ds-button-secondary" @click="downloadBatchTemplate"><ArrowDownTrayIcon class="size-4" aria-hidden="true" />Modelo CSV</button>
          <label class="ds-button ds-button-secondary cursor-pointer focus-within:ring-2">Importar CSV<FileInput type="file" accept=".csv,text/csv" class="sr-only" @change="importBatchSamples" /></label>
        </div>
      </div>
      <p v-if="importNotice" class="ds-field-hint" role="status">{{ importNotice }}</p>
      <p v-if="importError || form.errors['details.samples']" class="ds-field-error" role="alert">{{ importError || form.errors['details.samples'] }}</p>
      <div v-if="!form.details.samples.length" class="grid gap-3 sm:grid-cols-3">
        <div class="ds-field-group">
          <label for="portal-request-sample-name" class="ds-field-label">Nome da amostra</label>
          <BaseInput id="portal-request-sample-name" v-model="form.details.sample_name" type="text" class="ds-field" :placeholder="form.details.product_name || 'Referência interna'" />
          <p v-if="form.errors['details.sample_name']" class="ds-field-error">{{ form.errors['details.sample_name'] }}</p>
        </div>
        <div class="ds-field-group"><label for="portal-request-lot" class="ds-field-label">Lote</label><BaseInput id="portal-request-lot" v-model="form.details.lot" type="text" class="ds-field" /></div>
        <div class="ds-field-group"><label for="portal-request-quantity" class="ds-field-label">Quantidade</label><BaseInput id="portal-request-quantity" v-model="form.details.quantity" type="text" class="ds-field" placeholder="2 L ou 250 g" /></div>
      </div>
      <div v-else class="divide-y divide-[var(--pl-line)]">
        <nav v-if="batch.pages > 1" class="flex flex-wrap items-center justify-between gap-2 py-2 text-sm" aria-label="Páginas do lote">
          <button type="button" class="ds-link min-h-10 disabled:opacity-50" :disabled="batch.current === 1" @click="viewSamples(batch.current - 1)">Anteriores</button>
          <span class="pl-num" aria-live="polite">{{ batch.first }}–{{ batch.last }} de {{ form.details.samples.length }}</span>
          <button type="button" class="ds-link min-h-10 disabled:opacity-50" :disabled="batch.current === batch.pages" @click="viewSamples(batch.current + 1)">Seguintes</button>
        </nav>
        <div v-for="{ sample, index } in batch.rows" :key="index" class="space-y-2 py-3" :id="'sample-row-' + index" tabindex="-1">
          <div class="flex items-center justify-between gap-3">
            <strong class="text-sm">Amostra {{ index + 1 }}<span v-if="flaggedIndex === index" class="ds-chip ml-2">A confirmar</span></strong>
            <button type="button" class="ds-icon-button text-rose-600" :aria-label="'Remover amostra ' + (index + 1)" @click="removeBatchSample(index)"><TrashIcon class="size-4" aria-hidden="true" /></button>
          </div>
          <div class="grid gap-2 sm:grid-cols-3">
            <BaseInput :id="'sample-name-' + index" v-model="sample.sample_name" type="text" class="ds-field" placeholder="Nome da amostra" :aria-label="`Nome da amostra · amostra ${index + 1}`" />
            <BaseInput v-model="sample.lot" type="text" class="ds-field" placeholder="Lote" :aria-label="`Lote · amostra ${index + 1}`" />
            <BaseInput v-model="sample.quantity" type="text" class="ds-field" placeholder="Quantidade" :aria-label="`Quantidade · amostra ${index + 1}`" />
          </div>
          <details :open="Boolean(sample.product_name || sample.matrix || sample.packaging || sample.notes || rowError(index))">
            <summary class="ds-link cursor-pointer py-2 text-sm">Embalagem e observações desta amostra</summary>
            <div class="grid gap-2 sm:grid-cols-2">
              <BaseInput v-if="sample.product_name !== undefined" v-model="sample.product_name" type="text" class="ds-field" placeholder="Produto" :aria-label="`Produto · amostra ${index + 1}`" />
              <BaseInput v-if="sample.matrix !== undefined" v-model="sample.matrix" type="text" class="ds-field" placeholder="Matriz" :aria-label="`Matriz · amostra ${index + 1}`" />
              <BaseInput v-model="sample.packaging" type="text" @input="sample.packaging_id = null" class="ds-field" placeholder="Embalagem diferente" :aria-label="`Embalagem · amostra ${index + 1}`" />
              <BaseInput v-model="sample.notes" type="text" class="ds-field" placeholder="Observações" :aria-label="`Observações · amostra ${index + 1}`" />
            </div>
          </details>
          <p v-if="rowError(index)" class="ds-field-error">{{ rowError(index) }}</p>
        </div>
      </div>
      <div class="flex flex-wrap items-center gap-3">
        <button type="button" class="ds-button ds-button-secondary" @click="addBatchSample"><PlusIcon aria-hidden="true" />Adicionar amostra</button>
        <button v-if="batch.current < batch.pages" type="button" class="ds-button ds-button-quiet ml-auto" @click="viewSamples(batch.current + 1)">Ver próximas amostras</button>
      </div>
      <div class="grid gap-4 sm:grid-cols-2">
        <RecordSelect :model-value="form.details.packaging_id" :records="packagingCategories" label="Embalagem comum"
          placeholder="Escolher embalagem" :error="form.errors['details.packaging_id']" @update:model-value="selectPackaging" />
        <div v-if="!form.details.packaging_id" class="ds-field-group">
          <label for="portal-request-packaging" class="ds-field-label">Outra embalagem</label>
          <BaseInput id="portal-request-packaging" v-model="form.details.packaging" type="text" class="ds-field" />
        </div>
        <div class="ds-field-group sm:col-span-2">
          <label for="portal-request-notes" class="ds-field-label">Observações para o laboratório</label>
          <textarea id="portal-request-notes" v-model="form.details.notes" rows="2" maxlength="2000" class="ds-field resize-y" placeholder="Objectivo do controlo, transporte ou outras condições" />
        </div>
      </div>
      <label class="flex items-start gap-3 text-sm font-medium"><CheckboxInput v-model="form.details.collection_required" type="checkbox" class="ds-checkbox mt-0.5" />Preciso que a equipa do laboratório recolha as amostras.</label>
    </section>

    <section v-if="form.request_type === 'collection_request'" class="grid gap-5 px-5 py-5 sm:px-6 lg:grid-cols-[14rem_minmax(0,1fr)] lg:gap-8">
      <div><div class="flex items-center gap-2 text-sm font-bold text-[var(--ds-text)]"><MapPinIcon class="h-5 w-5 text-[rgb(var(--primary-700-rgb))]" />Plano de colheita</div><p class="ds-copy mt-2 text-sm">Defina o local, a janela e os itens a recolher.</p></div>
      <div class="space-y-5"><div class="grid gap-4 sm:grid-cols-2"><div class="ds-field-group"><label for="portal-request-collection-location" class="ds-field-label">Local</label><BaseInput id="portal-request-collection-location" v-model="form.details.collection_location" type="text" class="ds-field" /><p v-if="form.errors['details.collection_location']" class="ds-field-error">{{ form.errors['details.collection_location'] }}</p></div><div class="ds-field-group"><label for="portal-request-collection-address" class="ds-field-label">Endereço</label><BaseInput id="portal-request-collection-address" v-model="form.details.collection_address" type="text" class="ds-field" /></div><div class="ds-field-group"><label for="portal-request-collection-contact-name" class="ds-field-label">Pessoa no local</label><BaseInput id="portal-request-collection-contact-name" v-model="form.details.collection_contact_name" type="text" class="ds-field" /></div><div class="ds-field-group"><label for="portal-request-collection-contact-phone" class="ds-field-label">Telefone no local</label><BaseInput id="portal-request-collection-contact-phone" v-model="form.details.collection_contact_phone" type="tel" class="ds-field" /></div><div class="ds-field-group sm:col-span-2"><label for="portal-request-preferred-time-window" class="ds-field-label">Janela horária</label><BaseInput id="portal-request-preferred-time-window" v-model="form.details.preferred_time_window" type="text" class="ds-field" placeholder="Ex.: 08:00-11:00" /></div></div><div class="border-t border-[var(--ds-border)] pt-5"><div class="flex items-center justify-between gap-3"><h3 class="text-sm font-bold text-[var(--ds-text)]">Itens a recolher</h3><button type="button" class="ds-button ds-button-secondary" @click="addCollectionItem"><PlusIcon class="h-4 w-4" />Adicionar item</button></div><p v-if="form.errors['details.items']" class="ds-field-error mt-2">{{ form.errors['details.items'] }}</p><div class="mt-4 space-y-3"><div v-for="(item, index) in form.details.items" :key="index" class="grid gap-3 rounded-lg border border-[var(--ds-border)] bg-[var(--ds-panel-subtle)] p-4 sm:grid-cols-[minmax(0,1fr)_8rem_minmax(0,1fr)_auto]"><BaseInput v-model="item.name" type="text" class="ds-field" placeholder="Item" :aria-label="`Item · item ${index + 1}`" /><BaseInput v-model="item.quantity" type="number" min="0" step="0.01" class="ds-field" placeholder="Qtd." :aria-label="`Quantidade · item ${index + 1}`" /><BaseInput v-model="item.lot" type="text" class="ds-field" placeholder="Lote" :aria-label="`Lote · item ${index + 1}`" /><button type="button" class="ds-icon-button text-rose-600" title="Remover item" @click="removeCollectionItem(index)"><TrashIcon class="h-4 w-4" /></button></div></div></div></div>
    </section>

    <section v-if="form.request_type === 'document_request'" class="grid gap-5 px-5 py-5 sm:px-6 lg:grid-cols-[14rem_minmax(0,1fr)] lg:gap-8"><div><h3 class="text-sm font-bold text-[var(--ds-text)]">Documento</h3><p class="ds-copy mt-2 text-sm">Identifique o tipo e a referência.</p></div><div class="grid gap-4 sm:grid-cols-2"><div class="ds-field-group"><label for="portal-request-document-type" class="ds-field-label">Tipo de documento</label><BaseInput id="portal-request-document-type" v-model="form.details.document_type" type="text" class="ds-field" /></div><div class="ds-field-group"><label for="portal-request-document-reference" class="ds-field-label">Referência</label><BaseInput id="portal-request-document-reference" v-model="form.details.document_reference" type="text" class="ds-field" /></div></div></section>
    <section v-if="form.request_type === 'billing_support'" class="grid gap-5 px-5 py-5 sm:px-6 lg:grid-cols-[14rem_minmax(0,1fr)] lg:gap-8"><div><h3 class="text-sm font-bold text-[var(--ds-text)]">Facturação</h3><p class="ds-copy mt-2 text-sm">Informe a referência do documento.</p></div><div class="ds-field-group"><label for="portal-request-invoice-reference" class="ds-field-label">Referência de facturação</label><BaseInput id="portal-request-invoice-reference" v-model="form.details.invoice_reference" type="text" class="ds-field" /></div></section>
    <section v-if="form.request_type === 'certificate_support'" class="grid gap-5 px-5 py-5 sm:px-6 lg:grid-cols-[14rem_minmax(0,1fr)] lg:gap-8"><div><h3 class="text-sm font-bold text-[var(--ds-text)]">Certificado</h3><p class="ds-copy mt-2 text-sm">Informe o código ou referência.</p></div><div class="ds-field-group"><label for="portal-request-certificate-reference" class="ds-field-label">Referência do certificado</label><BaseInput id="portal-request-certificate-reference" v-model="form.details.certificate_reference" type="text" class="ds-field" /></div></section>
    <section class="grid gap-4 px-5 py-5 sm:grid-cols-2 sm:px-6">
      <div class="sm:col-span-2">
        <h3 class="flex items-center gap-2 text-sm font-bold"><UserCircleIcon class="size-5" aria-hidden="true" />{{ warehouse?.name || "Local autenticado" }}</h3>
        <p class="ds-copy mt-2 text-sm">Confirme os seus contactos. Consulte a resposta em Pedidos e mensagens.</p>
      </div>
      <div class="ds-field-group">
        <label for="portal-request-email" class="ds-field-label">Correio electrónico <span class="ds-field-required">*</span></label>
        <BaseInput id="portal-request-email" v-model="form.email" type="email" class="ds-field" :aria-invalid="Boolean(form.errors.email)" />
        <p v-if="form.errors.email" class="ds-field-error">{{ form.errors.email }}</p>
      </div>
      <div class="ds-field-group">
        <label for="portal-request-contact" class="ds-field-label">Telefone <span class="ds-field-required">*</span></label>
        <BaseInput id="portal-request-contact" v-model="form.contact" type="tel" class="ds-field" :aria-invalid="Boolean(form.errors.contact)" />
        <p v-if="form.errors.contact" class="ds-field-error">{{ form.errors.contact }}</p>
      </div>
    </section>
  </div>
</template>
