<script setup>
import PasswordForm from '@/Components/auth/PasswordForm.vue'
import EmptyLayout from '@/Shared/EmptyLayout.vue'

defineOptions({ layout: EmptyLayout })
</script>

<template>
  <PasswordForm portal purpose="confirm" />
</template>
