<script setup>
import PasswordForm from '@/Components/auth/PasswordForm.vue'
import EmptyLayout from '@/Shared/EmptyLayout.vue'

defineOptions({ layout: EmptyLayout })
defineProps({ token: { type: String, required: true }, email: String })
</script>

<template>
  <PasswordForm portal purpose="reset" :token="token" :email="email" />
</template>
