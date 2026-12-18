<script setup>
import Layout from '@/Shared/Layouts/Layout.vue';
import PageHeader from '@/Components/plano/PageHeader.vue';
import BaseInput from '@/Components/base/BaseInput.vue';
import BaseTextarea from '@/Components/base/BaseTextarea.vue';
import CheckboxInput from '@/Components/base/CheckboxInput.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';

defineOptions({ layout: Layout });
const props = defineProps({ analysis: Object, message: String, recovery_message: String, proposal: Object, can_regularize: Boolean });
const form = useForm({ source_reference: '', reason: '', confirmation: false, fingerprint: props.proposal?.fingerprint || '' });
function submit() {
  if (!props.can_regularize || form.processing || !form.confirmation) return;
  form.post(route('analysis.regularize-scope', props.analysis.id), { preserveScroll: true });
}
</script>

<template>
  <div class="pl-page">
    <Head title="Revisão do âmbito analítico" />
    <PageHeader title="Âmbito analítico por regularizar" :lede="`${analysis.sample_code || 'Amostra'} · ${analysis.profile}`">
      <template #actions><Link :href="route('analysis.index')" class="ds-button ds-button-secondary">Voltar às análises</Link></template>
    </PageHeader>
    <section class="ds-panel space-y-5 p-5 sm:p-6">
      <div role="status">
        <h2 class="text-lg font-semibold">Os resultados estão protegidos</h2>
        <p class="ds-copy mt-2">{{ message }} A inserção de resultados está bloqueada para evitar ensaios sem um âmbito verificável.</p>
        <p v-if="recovery_message" class="ds-copy mt-2">{{ recovery_message }} Contacte o responsável técnico para investigar o registo e consultar a documentação original.</p>
      </div>
      <div v-if="proposal" class="space-y-3">
        <h3 class="font-semibold">Proposta do catálogo actual para revisão</h3>
        <p class="ds-copy">Esta proposta não comprova o pedido histórico. Um revisor técnico qualificado deve confrontar cada perfil, método e parâmetro com a fonte original antes de confirmar. A regularização só é permitida antes de existirem resultados ou trabalho iniciado.</p>
        <div v-for="profile in proposal.scope.resolved_profiles" :key="profile.id" class="rounded-lg border border-[var(--ds-border)] p-4">
          <h4 class="font-semibold">{{ profile.name }} · {{ profile.parameter_count }} {{ profile.parameter_count === 1 ? 'parâmetro' : 'parâmetros' }}</h4>
          <ul class="mt-2 space-y-2">
            <li v-for="parameter in proposal.scope.required_parameters.filter(item => item.profile_ids.includes(profile.id))" :key="parameter.id" class="text-sm">
              <strong>{{ parameter.name }}</strong> · {{ parameter.code || 'Sem código' }}
              <div v-for="definition in parameter.profile_definitions.filter(item => item.profile_id === profile.id)" :key="definition.profile_id" class="ds-copy">
                Método: {{ definition.protocol_label || 'Não indicado' }} · Norma: {{ definition.standard_label || 'Não indicada' }} · Procedimento: {{ definition.nwp_label || 'Não indicado' }} · Unidade: {{ definition.unit_label || 'Não indicada' }} · Limites: {{ definition.min_ref_value ?? '—' }} / {{ definition.max_ref_value ?? '—' }}
              </div>
            </li>
          </ul>
        </div>
        <p v-if="!can_regularize" class="ds-copy">A confirmação exige autorização para aprovar resultados e qualificação activa neste departamento. Encaminhe esta amostra ao responsável técnico.</p>
        <form v-else class="space-y-4" @submit.prevent="submit">
          <BaseInput v-model="form.source_reference" label="Referência da fonte original" required maxlength="500" placeholder="Número do pedido, proposta aceite ou registo de recepção" :error="form.errors.source_reference" />
          <BaseTextarea v-model="form.reason" label="Justificação da regularização" required minlength="10" maxlength="2000" :rows="3" :error="form.errors.reason" />
          <label class="flex items-start gap-3"><CheckboxInput v-model="form.confirmation" class="mt-1" /><span>Confirmei os perfis, parâmetros, métodos e limites acima contra a fonte original. Não estou a reconstruir resultados nem a substituir um âmbito já emitido.</span></label>
          <div v-if="Object.keys(form.errors).length" role="alert" class="ds-field-error"><p v-for="(error, field) in form.errors" :key="field">{{ error }}</p></div>
          <button class="ds-button ds-button-primary" :disabled="form.processing || !form.confirmation">{{ form.processing ? 'A registar…' : 'Confirmar âmbito e registar revisão' }}</button>
        </form>
      </div>
    </section>
  </div>
</template>
