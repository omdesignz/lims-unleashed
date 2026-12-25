<script setup>
import { computed, nextTick, onMounted, ref, useId, watch } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import { activeNavigationHref } from '@/Support/navigationAreas'
import { Bell, BookOpen, CalendarDays, ChartColumn, CircleUser, ChevronDown, ClipboardList, Compass, FileCheck2, FileChartColumn, FlaskConical, Microscope, Network, Package, Settings, ShieldCheck, Users } from '@lucide/vue'

const props = defineProps({
  area: { type: Object, default: null },
})

const emit = defineEmits(['open-command-palette', 'navigate'])
const page = usePage()
const groupId = useId()

const icons = {
  '/dashboard': CalendarDays, '/laboratory-reports': FileChartColumn, '/analytics': ChartColumn, '/notifications': Bell, '/lab-networks': Network, '/primeiros-passos': Compass,
  '/security': CircleUser, '/users/help': BookOpen, '/notification-preferences': Settings,
  '/vap-samples/queue': ClipboardList, '/vap-samples': FlaskConical, '/laboratory-workflow': ClipboardList, '/analysis': Microscope,
  '/qualitycertificates': FileCheck2, '/customers': Users, '/vap-inventory/items': Package,
  '/qms': ShieldCheck, '/general-settings': Settings,
}

const activeHref = computed(() => activeNavigationHref(props.area, page.url, page.props.item?.category?.inventory_type))

// Catalogues and configuration fold away; they open by themselves when you are inside them.
const closed = ref(new Set())
const isOpen = (section) => !section.collapsible || !closed.value.has(section.key)

function resetClosed() {
  closed.value = new Set((props.area?.sections ?? []).filter((section) => section.collapsible && !section.items.some(item => item.href === activeHref.value)).map((section) => section.key))
}

function toggle(section) {
  if (!closed.value.delete(section.key)) {
    closed.value.add(section.key)
  }
}

watch([() => props.area?.key, activeHref], resetClosed, { immediate: true })

// A long area leaves the current page below the fold: bring its link into view without moving the page.
const root = ref(null)
async function revealActive() {
  await nextTick()
  const column = root.value?.closest('.pl-side')
  const link = root.value?.querySelector('[aria-current="page"]')
  if (!column || !link) return
  const frame = column.getBoundingClientRect()
  const place = link.getBoundingClientRect()
  if (place.top < frame.top || place.bottom > frame.bottom) column.scrollTop += place.top - frame.top - (frame.height - place.height) / 2
}
onMounted(revealActive)
watch(activeHref, revealActive)
</script>

<template>
  <nav ref="root" class="pl-side-nav" :aria-label="props.area?.label || 'Navegação'">
    <section v-for="section in props.area?.sections ?? []" :key="section.key" class="pl-side-group">
      <button
        v-if="section.collapsible"
        type="button"
        class="pl-side-head pl-side-head-toggle"
        :aria-expanded="isOpen(section)"
        :aria-controls="`${groupId}-${section.key}`"
        @click="toggle(section)"
      >
        <span>{{ section.label }}</span><ChevronDown aria-hidden="true" />
      </button>
      <p v-else-if="section.label" class="pl-side-head">{{ section.label }}</p>
      <div v-show="isOpen(section)" :id="`${groupId}-${section.key}`" class="pl-side-links">
        <Link
          v-for="item in section.items"
          :key="item.href"
          :href="item.href"
          class="pl-side-link"
          :aria-current="activeHref === item.href ? 'page' : undefined"
          @click="emit('navigate')"
        >
          <component :is="icons[item.path]" v-if="icons[item.path]" class="relative size-4 shrink-0" aria-hidden="true" />
          <span class="pl-side-link-label">{{ item.label }}</span>
          <span v-if="item.count" class="pl-side-count">{{ item.count > 99 ? '99+' : item.count }}</span>
        </Link>
      </div>
    </section>
  </nav>
</template>
