<script setup>
import ProfileForm from "@/Components/profiles/ProfileForm.vue";
import PageHeader from "@/Components/plano/PageHeader.vue";
import NextStepBar from "@/Components/plano/NextStepBar.vue";
import { parameterOption } from "@/Support/catalogue.mjs";
import { createEmptyProfileData, createEmptyProfileParameter } from "@/Components/profiles/profileFormData";
import Layout from "@/Shared/Layouts/Layout.vue";
import { Link, router, useForm } from "@inertiajs/vue3";
import { counted } from "@/Utils/presentation.mjs";

defineOptions({ layout: Layout });

const props = defineProps({ selection: { type: Array, default: () => [] }, unavailable: Number, baseProfile: Object });
const form = useForm({
  ...createEmptyProfileData(),
  category_id: props.baseProfile?.category_id ?? null,
  parameters: props.selection.map(item => ({
    ...createEmptyProfileParameter(), parameter_id: parameterOption(item),
    unit_id: item.unit_id ?? null, category_id: item.category_id ?? null,
    price: Number(item.price || 0), optimal_analysis_time: item.optimal_analysis_time || "",
  })),
});

function submit() {
  form.post(route("profiles.store"), {
    preserveScroll: true,
    onSuccess: () => router.visit(route("profiles.index")),
  });
}
</script>

<template>
  <form class="pl-page space-y-6" @submit.prevent="submit">
    <PageHeader :trail="[{ title: 'Perfis analíticos', url: route('profiles.index') }, { title: 'Adicionar perfil' }]" title="Adicionar perfil" lede="Defina o âmbito departamental e componha os ensaios com métodos, critérios e rastreabilidade." />

    <p v-if="baseProfile" class="border-l-2 border-[var(--pl-accent)] pl-4 text-sm">
      Base · <strong>{{ baseProfile.name }}</strong>. Reutilizámos os parâmetros activos e as classificações disponíveis.
      Defina o nome, os limites, os métodos e a acreditação deste perfil.
    </p>
    <p v-if="unavailable" class="ds-field-error" role="alert">Há {{ counted(unavailable, 'parâmetro indisponível', 'parâmetros indisponíveis') }} na selecção. Reveja a composição.</p>
    <section class="ds-card overflow-hidden">
      <ProfileForm :form="form" />
    </section>
    <NextStepBar>
      {{ form.processing ? 'A guardar…' : form.isDirty ? 'Alterações por guardar.' : 'Sem alterações por guardar.' }}
      <template #actions>
        <Link :href="route('profiles.index')" class="ds-button ds-button-secondary">Cancelar</Link>
        <button type="submit" class="ds-button ds-button-primary" :disabled="form.processing || !form.isDirty">
          {{ form.processing ? "A guardar..." : "Adicionar perfil" }}
        </button>
      </template>
    </NextStepBar>
  </form>
</template>
