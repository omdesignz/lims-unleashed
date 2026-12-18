<template>
  <div class="flex flex-wrap items-center gap-2">
    <button
      v-for="action in props.actions"
      :key="action.id"
      type="button"
      class="ds-button ds-button-secondary"
      :disabled="props.processing"
      :aria-busy="props.processing"
      @click="bulkAction(action.id)"
    >
      {{ $t(action.label) }}
    </button>
  </div>
</template>

<script setup>
  const props = defineProps({
    actions: Array,
    processing: Boolean,
  });
  
  const emit = defineEmits(['bulk-action']);
  
  const bulkAction = (action) => {
    if (props.processing) {
      return;
    }

    emit('bulk-action', action);
  };
</script>
