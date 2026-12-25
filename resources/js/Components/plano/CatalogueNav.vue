<script setup>
import { Link } from '@inertiajs/vue3'
import { usePermission } from '@/Composables/usePermissions'
import { X } from '@lucide/vue'

defineProps({ current: { type: String, required: true }, context: String })
const { hasPermission } = usePermission()
const parts = [
  { key: 'parameters', name: 'Parâmetros' },
  { key: 'profiles', name: 'Perfis' },
  { key: 'matrixes', name: 'Matrizes' },
]
</script>

<template>
  <div class="space-y-3">
    <nav aria-label="Catálogo de análises" class="flex flex-wrap gap-x-6 border-b border-[var(--pl-line)]">
      <template v-for="part in parts" :key="part.key">
        <Link v-if="hasPermission('view_' + part.key)" :href="route(part.key + '.index')"
          class="border-b-2 py-3 text-sm font-semibold" :aria-current="part.key === current ? 'page' : undefined"
          :class="part.key === current ? 'border-[var(--pl-accent)] text-[var(--pl-accent-text)]' : 'pl-muted border-transparent'">
          {{ part.name }}
        </Link>
      </template>
    </nav>
    <div v-if="context || $slots.default" class="flex flex-wrap items-center justify-between gap-3 text-sm">
      <Link v-if="context" :href="route(current + '.index')" class="ds-chip min-h-9">
        Ligação a {{ context }} <X aria-label="Limpar ligação" class="size-4" />
      </Link>
      <slot />
    </div>
  </div>
</template>
