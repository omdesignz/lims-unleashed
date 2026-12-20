<script setup>
import { computed, nextTick, onMounted, ref } from "vue";
import BaseTextarea from "@/Components/base/BaseTextarea.vue";
import Combobox from "@/Components/combobox.vue";
import ToggleField from "@/Components/base/ToggleField.vue";
import { laboratoryDate } from "@/Utils/presentation.mjs";

/**
 * The whole treatment of an occurrence in one form. Registering one only asks for what
 * happened; the treatment stays folded until someone says it is already under way.
 */
const props = defineProps({
  form: { type: Object, required: true },
  fresh: { type: Boolean, default: false },
});

const today = laboratoryDate(new Date());
const showTreatment = ref(!props.fresh);

async function loadOptions(endpoint, query, setOptions) {
  try {
    const response = await fetch(`${endpoint}?q=${encodeURIComponent(query ?? "")}`);
    const results = await response.json();
    const options = results.map((result) => ({
      value: result.id,
      label: result.name,
    }));

    setOptions(options);
    return options;
  } catch {
    setOptions([]);
    return [];
  }
}

const loadUsers = (query, setOptions) => loadOptions("/users/getUser", query, setOptions);
const loadStatuses = (query, setOptions) => loadOptions("/occurrencestatuses/getOccurrenceStatus", query, setOptions);
const loadOrigins = (query, setOptions) => loadOptions("/occurrenceorigins/getOccurrenceOrigin", query, setOptions);
const loadDepartments = (query, setOptions) => loadOptions("/departments/getDepartment", query, setOptions);
const loadCategories = (query, setOptions) => loadOptions("/occurrencecategories/getOccurrenceCategory", query, setOptions);

const descriptionHint = computed(() => `O que foi visto, onde e com que consequência. ${(props.form.issue_description ?? "").length} de 255 caracteres.`);

// The dossier links to the part that is missing; focus lands on its first field.
onMounted(async () => {
  const section = window.location.hash.slice(1);
  if (!section) return;
  await nextTick();
  const target = document.getElementById(section);
  target?.scrollIntoView({ block: "start" });
  target?.querySelector("textarea, input, select")?.focus({ preventScroll: true });
});
</script>

<template>
  <div>
    <section id="identificacao" class="pl-form-section scroll-mt-20">
      <header>
        <h2 class="pl-d3">O que aconteceu</h2>
        <p>Factos primeiro. A causa e a acção registam-se durante o tratamento.</p>
      </header>
      <div class="pl-form-grid">
        <div class="pl-span-2"><BaseTextarea v-model="form.issue_description" label="Descrição" :hint="descriptionHint" :error="form.errors.issue_description" :rows="4" maxlength="255" required /></div>
        <BaseInput v-model="form.date_reported" type="date" label="Data do registo" :max="today" :error="form.errors.date_reported" required />
        <div class="ds-field-group">
          <Combobox v-model="form.category_id" title-label="Categoria" :has-error="Boolean(form.errors.category_id)" :load-options="loadCategories" placeholder="Pesquisar categoria" />
          <p v-if="form.errors.category_id" class="ds-field-error" role="alert">{{ form.errors.category_id }}</p>
        </div>
        <div class="ds-field-group">
          <Combobox v-model="form.origin_id" title-label="Origem" :has-error="Boolean(form.errors.origin_id)" :load-options="loadOrigins" placeholder="Pesquisar origem" />
          <p v-if="form.errors.origin_id" class="ds-field-error" role="alert">{{ form.errors.origin_id }}</p>
        </div>
        <div class="ds-field-group">
          <Combobox v-model="form.department_id" title-label="Departamento" :has-error="Boolean(form.errors.department_id)" :load-options="loadDepartments" placeholder="Pesquisar departamento" />
          <p v-if="form.errors.department_id" class="ds-field-error" role="alert">{{ form.errors.department_id }}</p>
        </div>
        <div class="ds-field-group">
          <Combobox v-model="form.user_id" title-label="Responsável" :has-error="Boolean(form.errors.user_id)" :load-options="loadUsers" placeholder="Pesquisar no laboratório" />
          <p v-if="form.errors.user_id" class="ds-field-error" role="alert">{{ form.errors.user_id }}</p>
        </div>
        <BaseInput v-model="form.responsible_name" label="Responsável externo" hint="Só quando não tem conta no sistema." :error="form.errors.responsible_name" maxlength="255" />
      </div>
    </section>

    <section v-if="!showTreatment" class="pl-form-section">
      <header>
        <h2 class="pl-d3">Tratamento</h2>
        <p>Pode ficar para depois. A ocorrência entra no quadro em “Por tratar”.</p>
      </header>
      <div><button type="button" class="ds-button ds-button-secondary" @click="showTreatment = true">Já foi tratada: registar agora</button></div>
    </section>

    <template v-if="showTreatment">
      <section id="investigacao" class="pl-form-section scroll-mt-20">
        <header>
          <h2 class="pl-d3">Análise de causa e efeito</h2>
          <p>Porque aconteceu e o que afectou. Sem causa, a acção só resolve o sintoma.</p>
        </header>
        <div class="pl-form-grid">
          <BaseTextarea v-model="form.cause_corrective_actions" label="Causa identificada" :error="form.errors.cause_corrective_actions" :rows="4" />
          <BaseTextarea v-model="form.effect_corrective_actions" label="Efeito observado" :error="form.errors.effect_corrective_actions" :rows="4" />
          <div class="pl-span-2"><BaseTextarea v-model="form.analysis" label="Análise" hint="Como se chegou à causa: dados vistos, pessoas ouvidas, ensaios repetidos." :error="form.errors.analysis" :rows="4" /></div>
        </div>
      </section>

      <section id="accao" class="pl-form-section scroll-mt-20">
        <header>
          <h2 class="pl-d3">Acção correctiva e eficácia</h2>
          <p>O que muda, até quando, e se resultou.</p>
        </header>
        <div class="pl-form-grid">
          <div class="pl-span-2"><BaseTextarea v-model="form.corrective_action" label="Acção correctiva" :error="form.errors.corrective_action" :rows="4" /></div>
          <BaseInput v-model="form.implementation_date" type="date" label="Prazo de implementação" :error="form.errors.implementation_date" />
          <BaseSelect v-model="form.was_effective" label="A acção resultou?" :error="form.errors.was_effective">
            <option :value="null">Por verificar</option>
            <option :value="true">Sim, eficaz</option>
            <option :value="false">Não resultou</option>
          </BaseSelect>
        </div>
      </section>

      <section id="estado" class="pl-form-section scroll-mt-20">
        <header>
          <h2 class="pl-d3">Estado e datas</h2>
          <p>As datas movem a ocorrência no quadro: resolvida passa a “Por verificar”, encerrada sai das abertas.</p>
        </header>
        <div class="pl-form-grid">
          <div class="space-y-2">
            <BaseInput v-model="form.date_resolved" type="date" label="Data de resolução" :min="form.date_reported" :error="form.errors.date_resolved" />
            <button v-if="!form.date_resolved" type="button" class="ds-chip" @click="form.date_resolved = today">Resolvida hoje</button>
          </div>
          <div class="space-y-2">
            <BaseInput v-model="form.date_closed" type="date" label="Data de encerramento" :min="form.date_resolved || form.date_reported" :error="form.errors.date_closed" />
            <button v-if="!form.date_closed && form.date_resolved" type="button" class="ds-chip" @click="form.date_closed = today">Encerrada hoje</button>
          </div>
          <BaseInput v-model="form.notification_date" type="date" label="Notificação interna" :error="form.errors.notification_date" />
          <div class="ds-field-group">
            <Combobox v-model="form.status_id" title-label="Estado interno" :has-error="Boolean(form.errors.status_id)" :load-options="loadStatuses" placeholder="Pesquisar estado" />
            <p v-if="form.errors.status_id" class="ds-field-error" role="alert">{{ form.errors.status_id }}</p>
          </div>
        </div>
      </section>

      <section id="cliente" class="pl-form-section scroll-mt-20">
        <header>
          <h2 class="pl-d3">Processo com o cliente</h2>
          <p>Preencha só quando a ocorrência envolve o cliente.</p>
        </header>
        <div class="pl-form-grid">
          <BaseInput v-model="form.client_process_open_notification_date" type="date" label="Cliente avisado da abertura" :error="form.errors.client_process_open_notification_date" />
          <BaseInput v-model="form.client_process_close_notification_date" type="date" label="Cliente avisado do fecho" :error="form.errors.client_process_close_notification_date" />
          <BaseSelect v-model="form.client_acceptance" label="Aceitação do cliente" :error="form.errors.client_acceptance">
            <option :value="null">Não registada</option>
            <option :value="true">Aceite</option>
            <option :value="false">Rejeitada</option>
          </BaseSelect>
          <div class="pl-span-2"><BaseTextarea v-model="form.client_acceptance_comments" label="Comentários do cliente" :error="form.errors.client_acceptance_comments" :rows="3" /></div>
        </div>
      </section>

      <section id="conformidade" class="pl-form-section scroll-mt-20">
        <header>
          <h2 class="pl-d3">Risco e conformidade</h2>
          <p>O que a ocorrência obriga a rever fora dela.</p>
        </header>
        <div class="space-y-6">
          <div class="divide-y divide-[var(--pl-line)] border border-[var(--pl-line)]">
            <ToggleField id="occurrence-terms" v-model="form.has_non_conformity_terms" label="Cumpre os critérios de não conformidade" description="Abra a não conformidade a partir do dossier." />
            <ToggleField id="occurrence-risk-matrix" v-model="form.update_risk_matrix" label="Obriga a rever a matriz de risco" description="A avaliação de risco deixou de estar certa." />
            <ToggleField id="occurrence-budget" v-model="form.has_risk_correction_budget" label="Tem orçamento de correcção" description="Existe verba aprovada para a acção." />
          </div>
          <BaseTextarea v-if="!form.has_risk_correction_budget" v-model="form.reason_for_no_risk_correction_budget" label="Porque não tem orçamento" :error="form.errors.reason_for_no_risk_correction_budget" :rows="2" />
          <BaseTextarea v-model="form.obs" label="Observações internas" :error="form.errors.obs" :rows="3" />
        </div>
      </section>
    </template>
  </div>
</template>
