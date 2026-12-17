<script setup lang="ts">
import { onClickOutside, onKeyStroke } from '@vueuse/core'
import { BarChart3, ChevronLeft, ChevronRight, HandHelping, LogOut, Search, Settings, Shield, UserRound, X } from 'lucide-vue-next'
import { computed, nextTick, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { t } from '@/lib/i18n'
import { useAuth } from '@/stores/auth'
import Avatar from './Avatar.vue'

/**
 * Computers: the bar at the top of the middle column, with back / forward, the search box and the profile
 * menu. Phones have their own top bar and bottom tabs instead.
 */
const auth = useAuth()
const route = useRoute()
const router = useRouter()

// The search box drives the search page through its address (?q=), so the page follows as you type.
const input = ref<HTMLInputElement>()
const query = ref('')
watch(() => [route.name, route.query.q] as const, ([name, q]) => {
  query.value = name === 'search' ? String(q ?? '') : ''
}, { immediate: true })
function search(q: string) {
  query.value = q
  const to = { name: 'search', query: q ? { q } : {} }
  if (route.name === 'search') router.replace(to)
  else router.push(to)
}
// Opening the search page (the sidebar, or "/") puts the cursor here.
watch(() => route.name, async (name) => {
  if (name !== 'search' || query.value || !window.matchMedia('(min-width: 64rem)').matches) return
  await nextTick()
  input.value?.focus()
}, { immediate: true })
onKeyStroke('Escape', () => document.activeElement === input.value && input.value?.blur())

// Back / forward like a browser (the app has no address bar of its own).
const canBack = ref(false)
const canForward = ref(false)
watch(() => route.fullPath, () => {
  canBack.value = !!window.history.state?.back
  canForward.value = !!window.history.state?.forward
}, { immediate: true })

const menuOpen = ref(false)
const menu = ref<HTMLElement>()
onClickOutside(menu, () => (menuOpen.value = false))
watch(() => route.fullPath, () => (menuOpen.value = false))
const items = computed(() => [
  { to: '/profile', icon: UserRound, label: t('nav.profile') },
  { to: '/requests', icon: HandHelping, label: t('requests.title') },
  { to: '/settings', icon: Settings, label: t('settings.title') },
  ...(auth.isAdmin
    ? [
        { to: '/admin/reports', icon: BarChart3, label: t('reports.title') },
        { to: '/admin', icon: Shield, label: t('nav.admin') },
      ]
    : []),
])

async function logout() {
  menuOpen.value = false
  await auth.logout()
  router.replace('/login')
}
</script>

<template>
  <header class="relative z-30 hidden shrink-0 items-center gap-3 px-4 pb-2 pt-3 lg:flex">
    <div class="flex gap-1">
      <button class="icon-btn size-9 bg-fg/5 disabled:opacity-40" :disabled="!canBack" :aria-label="t('common.back')" @click="router.back()">
        <ChevronLeft class="size-5 rtl:rotate-180" />
      </button>
      <button class="icon-btn size-9 bg-fg/5 disabled:opacity-40" :disabled="!canForward" :aria-label="t('common.forward')" @click="router.forward()">
        <ChevronRight class="size-5 rtl:rotate-180" />
      </button>
    </div>

    <div class="relative mx-auto w-full max-w-md">
      <Search class="pointer-events-none absolute start-3.5 top-1/2 size-4.5 -translate-y-1/2 text-muted" />
      <input
        ref="input"
        :value="query"
        type="search"
        class="input h-11 rounded-full bg-fg/[0.07] ps-11 pe-10"
        :placeholder="t('search.placeholder')"
        @input="search(($event.target as HTMLInputElement).value)"
        @focus="route.name !== 'search' && search(query)"
      />
      <button v-if="query" class="icon-btn absolute end-1 top-1/2 size-9 -translate-y-1/2" :aria-label="t('common.clear')" @click="search(''); input?.focus()">
        <X class="size-4.5" />
      </button>
    </div>

    <div ref="menu" class="relative">
      <button class="flex items-center rounded-full bg-fg/5 p-1 transition hover:bg-fg/10" :aria-label="t('nav.profile')" :aria-expanded="menuOpen" @click="menuOpen = !menuOpen">
        <Avatar :name="auth.user?.name" :src="auth.user?.avatar_url" size="size-8 text-sm" />
      </button>
      <Transition name="pop">
        <div v-if="menuOpen" class="liquid liquid-strong absolute end-0 top-full z-50 mt-2 w-60 rounded-2xl p-2 shadow-2xl">
          <RouterLink to="/profile" class="flex items-center gap-3 rounded-xl p-2 transition hover:bg-fg/5">
            <Avatar :name="auth.user?.name" :src="auth.user?.avatar_url" />
            <span class="min-w-0">
              <span class="block truncate text-sm font-bold">{{ auth.user?.name }}</span>
              <span class="block truncate text-xs text-subtle" dir="ltr">@{{ auth.user?.username }}</span>
            </span>
          </RouterLink>
          <div class="my-1 h-px bg-line" />
          <RouterLink
            v-for="item in items"
            :key="item.to"
            :to="item.to"
            class="flex items-center gap-3 rounded-xl px-3 py-2 text-sm font-medium transition hover:bg-fg/5"
          >
            <component :is="item.icon" class="size-4.5 text-muted" />{{ item.label }}
          </RouterLink>
          <div class="my-1 h-px bg-line" />
          <button class="flex w-full items-center gap-3 rounded-xl px-3 py-2 text-sm font-semibold text-danger transition hover:bg-fg/5" @click="logout">
            <LogOut class="size-4.5" />{{ t('auth.logout') }}
          </button>
        </div>
      </Transition>
    </div>
  </header>
</template>
