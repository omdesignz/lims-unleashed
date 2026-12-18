<script setup>
import VerificationForm from '@/Components/auth/VerificationForm.vue'
import EmptyLayout from '@/Shared/EmptyLayout.vue'

defineOptions({ layout: EmptyLayout })
defineProps({ status: String })
</script>

<template>
  <VerificationForm portal :status="status" />
</template>
