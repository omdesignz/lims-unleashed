<script setup>
import TwoFactorForm from '@/Components/auth/TwoFactorForm.vue'
import EmptyLayout from '@/Shared/EmptyLayout.vue'

defineOptions({ layout: EmptyLayout })
</script>

<template>
  <TwoFactorForm portal />
</template>
