<script setup>
import PasswordForm from '@/Components/auth/PasswordForm.vue'
import EmptyLayout from '@/Shared/EmptyLayout.vue'

defineOptions({ layout: EmptyLayout })
defineProps({ status: String })
</script>

<template>
  <PasswordForm portal purpose="request" :status="status" />
</template>
