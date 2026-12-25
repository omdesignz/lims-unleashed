<script setup>
import RequestConversation from '@/Components/customer-requests/RequestConversation.vue'
import PortalLayout from '@/Shared/Layouts/PortalLayout.vue'

defineOptions({ layout: PortalLayout, inheritAttrs: false })
</script>

<template>
  <RequestConversation portal />
</template>
