<script setup>
import AuthExperienceShell from '@/Components/auth/AuthExperienceShell.vue'
import LoginForm from '@/Components/auth/LoginForm.vue'
import EmptyLayout from '@/Shared/EmptyLayout.vue'
import { Head } from '@inertiajs/vue3'

defineOptions({ layout: EmptyLayout })
defineProps({ status: String })
</script>

<template>
  <AuthExperienceShell
    mode="portal" title="Entrar no portal" eyebrow="Portal do cliente"
    description="Consulte pedidos, resultados e certificados com o correio electrónico ou NIF da sua conta."
    context-title="Acesso da organização" context-description="Consulte os registos do cliente e do local associados à sua conta."
  >
    <Head title="Portal do cliente" />
    <LoginForm portal :status="status" />
  </AuthExperienceShell>
</template>
