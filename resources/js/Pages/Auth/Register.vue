<script setup>
import PasswordForm from '@/Components/auth/PasswordForm.vue'
import EmptyLayout from '@/Shared/EmptyLayout.vue'

defineOptions({ layout: EmptyLayout })
defineProps({ commitment: { type: String, required: true } })
</script>

<template>
  <PasswordForm purpose="register" :commitment="commitment" />
</template>
