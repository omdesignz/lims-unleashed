<script setup>
import BrandMark from '@/Components/brand/BrandMark.vue'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Link, router, usePage } from '@inertiajs/vue3'
import { Menu, MenuButton, MenuItem, MenuItems } from '@headlessui/vue'
import { Bell, BookOpen, Check, CircleUser, Ellipsis, Languages, ListChecks, LogOut, Menu as MenuIcon, Moon, Palette, Plus, Search, Sun } from '@lucide/vue'
import { initials } from '@/Utils/brandingPalette'
import { areaGlyphs, fitAreaStrip } from '@/Support/navigationAreas'
import { usePermission } from '@/Composables/usePermissions'

const props = defineProps({
  areas: { type: Array, default: () => [] },
  activeAreaKey: { type: String, default: null },
  unreadCount: { type: Number, default: 0 },
  isDark: { type: Boolean, default: false },
  canManageBranding: { type: Boolean, default: false },
})

const emit = defineEmits(['open-command-palette', 'open-menu', 'toggle-theme', 'switch-language', 'open-branding'])

const page = usePage()
const { canReceiveSamples } = usePermission()
const receiving = computed(() => page.component === 'VAPSamples/Index')

const settings = computed(() => page.props?.settings ?? {})
const user = computed(() => page.props?.auth?.user ?? null)
const languages = computed(() => page.props.languages?.data ?? [])
const appName = computed(() => settings.value.app_name || 'VAP LIMS')
const unreadLabel = computed(() => props.unreadCount > 99 ? '99+' : String(props.unreadCount))

function logout() {
  router.post(route('logout'))
}

// Below 1280px the eight areas can outgrow the bar. Every area that fits stays in
// the bar; the rest move, in order, to a "more areas" list after the last one, so
// no area is ever hidden behind a scroll. The current area always keeps its place
// in the bar (see fitAreaStrip). This is site navigation, not an application menu:
// the list holds plain links that stay in the Tab order.
const bar = ref(null)
const areaStrip = ref(null)
const moreAreas = ref(null)
const moreButton = ref(null)
const keptIndexes = ref(null)
const moreOpen = ref(false)
let barObserver = null

const isKept = (index) => keptIndexes.value === null || keptIndexes.value.includes(index)
const overflowAreas = computed(() => props.areas.filter((_, index) => !isKept(index)))

function fitAreas() {
  const header = bar.value
  const strip = areaStrip.value

  // Phones hide the strip and use the bottom bar instead.
  if (!header || !strip || !strip.getClientRects().length) {
    return
  }

  // Lay every area and the "more" button out for one synchronous measurement;
  // nothing is painted in between.
  header.classList.add('is-measuring-areas')
  const widths = [...strip.querySelectorAll('.pl-area')].map((link) => link.getBoundingClientRect().width)
  const roomWithMore = strip.getBoundingClientRect().width
  const moreWidth = moreAreas.value?.getBoundingClientRect().width ?? 0
  header.classList.remove('is-measuring-areas')

  const activeIndex = props.areas.findIndex((area) => area.key === props.activeAreaKey)
  const kept = fitAreaStrip(widths, roomWithMore + moreWidth, roomWithMore, activeIndex)
  keptIndexes.value = kept.length === props.areas.length ? null : kept

  if (keptIndexes.value === null) {
    moreOpen.value = false
  }
}

function closeMore({ restoreFocus = false } = {}) {
  if (!moreOpen.value) {
    return
  }

  moreOpen.value = false

  if (restoreFocus) {
    moreButton.value?.focus()
  }
}

function closeMoreOnEscape(event) {
  if (moreOpen.value) {
    event.stopPropagation()
    closeMore({ restoreFocus: true })
  }
}

function closeMoreOnOutsidePointer(event) {
  if (!moreAreas.value?.contains(event.target)) {
    closeMore()
  }
}

function closeMoreWhenFocusLeaves(event) {
  if (event.relatedTarget && !moreAreas.value?.contains(event.relatedTarget)) {
    closeMore()
  }
}

watch(moreOpen, (open) => {
  if (open) {
    document.addEventListener('pointerdown', closeMoreOnOutsidePointer)
  } else {
    document.removeEventListener('pointerdown', closeMoreOnOutsidePointer)
  }
})

onMounted(() => {
  fitAreas()

  if (typeof ResizeObserver !== 'undefined' && bar.value) {
    barObserver = new ResizeObserver(() => fitAreas())
    barObserver.observe(bar.value)
    const trailing = bar.value.querySelector('.pl-top-end')

    if (trailing) {
      barObserver.observe(trailing)
    }
  }

  document.fonts?.ready.then(() => fitAreas())
})

onBeforeUnmount(() => {
  barObserver?.disconnect()
  document.removeEventListener('pointerdown', closeMoreOnOutsidePointer)
})

watch(() => [props.activeAreaKey, props.areas.length], () => {
  closeMore()
  nextTick(fitAreas)
})
</script>

<template>
  <header ref="bar" class="pl-top">
    <button type="button" class="pl-top-menu" aria-controls="area-column" aria-label="Abrir menu da área" @click="emit('open-menu')">
      <MenuIcon aria-hidden="true" /><span>Menu</span>
    </button>

    <Link :href="route('dashboard')" class="pl-brand" :aria-label="`LIMS — ${appName} — Início`">
      <BrandMark :src="settings.logo_url" :width="48" />
      <span class="pl-k">LIMS</span>
    </Link>

    <nav class="pl-areas" aria-label="Áreas">
      <div ref="areaStrip" class="pl-areas-strip">
        <Link
          v-for="(area, index) in props.areas"
          :key="area.key"
          :href="area.href"
          class="pl-area"
          :data-overflow="isKept(index) ? undefined : ''"
          :aria-current="area.key === props.activeAreaKey ? 'page' : undefined"
        >
          {{ area.label }}
        </Link>
      </div>

      <div
        ref="moreAreas"
        class="pl-areas-more"
        :data-empty="overflowAreas.length ? undefined : ''"
        @focusout="closeMoreWhenFocusLeaves"
        @keydown.esc="closeMoreOnEscape"
      >
        <button
          ref="moreButton"
          type="button"
          class="pl-more"
          aria-controls="more-areas"
          :aria-expanded="moreOpen ? 'true' : 'false'"
          :aria-label="`Mais áreas (${overflowAreas.length})`"
          @click="moreOpen = !moreOpen"
        >
          <Ellipsis aria-hidden="true" />
        </button>
        <transition
          enter-active-class="transition-[opacity,translate] duration-160 ease-[cubic-bezier(0.23,1,0.32,1)]"
          enter-from-class="-translate-y-1 opacity-0"
          leave-active-class="transition-opacity duration-100 ease-out"
          leave-to-class="opacity-0"
        >
          <ul v-show="moreOpen" id="more-areas" class="ds-floating-panel pl-more-panel">
            <li v-for="area in overflowAreas" :key="area.key">
              <Link
                :href="area.href"
                class="pl-menu-item"
                :aria-current="area.key === props.activeAreaKey ? 'page' : undefined"
                @click="closeMore()"
              >
                <component :is="areaGlyphs[area.key]?.icon" v-if="areaGlyphs[area.key]" aria-hidden="true" />
                {{ area.label }}
              </Link>
            </li>
          </ul>
        </transition>
      </div>
    </nav>

    <div class="pl-top-end">
      <button type="button" class="pl-find" aria-label="Procurar módulos e registos" @click="emit('open-command-palette')">
        <Search aria-hidden="true" /><span class="pl-find-label">Procurar</span><kbd class="pl-kbd">⌘K</kbd>
      </button>

      <button
        type="button"
        class="ds-icon-button pl-theme"
        :aria-pressed="props.isDark"
        :aria-label="props.isDark ? 'Mudar para tema claro' : 'Mudar para tema escuro'"
        :title="`${props.isDark ? 'Tema claro' : 'Tema escuro'} (⇧D)`"
        @click="emit('toggle-theme')"
      >
        <Sun v-if="props.isDark" aria-hidden="true" /><Moon v-else aria-hidden="true" />
      </button>

      <Link
        :href="route('notifications.index')"
        class="ds-icon-button pl-bell"
        :aria-label="props.unreadCount ? `Notificações, ${props.unreadCount} por ler` : 'Notificações'"
      >
        <Bell aria-hidden="true" />
        <span v-if="props.unreadCount" class="pl-badge" aria-hidden="true">{{ unreadLabel }}</span>
      </Link>

      <Link v-if="canReceiveSamples" :href="receiving ? route('vap_samples.queue') : route('vap_samples.index')"
        :aria-label="receiving ? 'Fila de amostras' : 'Receber amostra'" class="ds-button ds-button-primary pl-receive">
        <span>{{ receiving ? 'Fila de amostras' : 'Receber amostra' }}</span>
        <ListChecks v-if="receiving" aria-hidden="true" /><Plus v-else aria-hidden="true" />
      </Link>

      <Menu as="div" class="relative">
        <MenuButton class="pl-avatar" :title="user?.name">
          <img v-if="user?.profile_photo_url" :src="user.profile_photo_url" alt="" />
          <template v-else>{{ initials(user?.name) }}</template>
          <span class="sr-only"> Conta de {{ user?.name ?? 'utilizador' }}</span>
        </MenuButton>
        <transition
          enter-active-class="transition-[opacity,translate] duration-160 ease-[cubic-bezier(0.23,1,0.32,1)]"
          enter-from-class="-translate-y-1 opacity-0"
          leave-active-class="transition-opacity duration-100 ease-out"
          leave-to-class="opacity-0"
        >
          <MenuItems class="ds-floating-panel absolute right-0 z-50 mt-1 w-72 origin-top-right focus:outline-none">
            <div class="pl-menu-head">
              <p class="truncate text-sm font-semibold text-[var(--pl-fg)]">{{ user?.name }}</p>
              <p class="truncate text-xs text-[var(--pl-faint)]">{{ user?.email }}</p>
            </div>
            <MenuItem v-slot="{ active }">
              <Link :href="route('security')" class="pl-menu-item" :data-active="active"><CircleUser aria-hidden="true" />Perfil e segurança</Link>
            </MenuItem>
            <MenuItem v-slot="{ active }">
              <Link :href="route('users.help')" class="pl-menu-item" :data-active="active"><BookOpen aria-hidden="true" />Manual do utilizador</Link>
            </MenuItem>
            <MenuItem v-slot="{ active }">
              <button type="button" class="pl-menu-item" :data-active="active" @click="emit('toggle-theme')">
                <Sun v-if="props.isDark" aria-hidden="true" /><Moon v-else aria-hidden="true" />
                <span class="flex-1 text-left">{{ props.isDark ? 'Tema claro' : 'Tema escuro' }}</span>
                <kbd class="pl-kbd">⇧D</kbd>
              </button>
            </MenuItem>
            <MenuItem v-if="props.canManageBranding" v-slot="{ active }">
              <button type="button" class="pl-menu-item" :data-active="active" @click="emit('open-branding')">
                <Palette aria-hidden="true" />Selo do laboratório
              </button>
            </MenuItem>
            <template v-if="languages.length > 1">
              <div class="pl-menu-sep" />
              <MenuItem v-for="language in languages" :key="language.value" v-slot="{ active }">
                <button type="button" class="pl-menu-item" :data-active="active" @click="emit('switch-language', language.value)">
                  <Languages aria-hidden="true" />
                  <span class="flex-1 text-left">{{ language.label }}</span>
                  <Check v-if="language.value === page.props.language" class="text-[var(--pl-accent-text)]" aria-hidden="true" />
                </button>
              </MenuItem>
            </template>
            <div class="pl-menu-sep" />
            <MenuItem v-slot="{ active }">
              <button type="button" class="pl-menu-item pl-menu-item-danger" :data-active="active" @click="logout">
                <LogOut aria-hidden="true" />Terminar sessão
              </button>
            </MenuItem>
          </MenuItems>
        </transition>
      </Menu>
    </div>
  </header>
</template>
