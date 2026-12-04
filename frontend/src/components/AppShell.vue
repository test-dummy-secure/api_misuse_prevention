<script setup>
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter, RouterLink, RouterView } from 'vue-router'
import Button from 'primevue/button'
import { useAuthStore } from '../stores/auth'

const route = useRoute()
const router = useRouter()
const auth = useAuthStore()

const mobileOpen = ref(false)
const isDark = ref(document.documentElement.classList.contains('dark'))
const loggingOut = ref(false)

const navItems = [
  { name: 'dashboard', label: 'Dashboard', icon: 'pi pi-home' },
  { name: 'projects', label: 'Projects', icon: 'pi pi-folder' },
  { name: 'gateway-connections', label: 'Gateway Connections', icon: 'pi pi-link' },
  { name: 'discovered-apis', label: 'Discovered APIs', icon: 'pi pi-search' },
  { name: 'assessments', label: 'Assessments', icon: 'pi pi-shield' },
  { name: 'findings', label: 'Findings', icon: 'pi pi-flag' },
]

const pageTitle = computed(() => route.meta.title || 'API Security Assessment')
const userInitial = computed(() => {
  const source = auth.user?.name || auth.user?.email || '?'
  return String(source).trim().charAt(0).toUpperCase() || '?'
})

watch(
  () => route.fullPath,
  () => {
    mobileOpen.value = false
  },
)

function toggleTheme() {
  isDark.value = !isDark.value
  document.documentElement.classList.toggle('dark', isDark.value)
  localStorage.setItem('theme', isDark.value ? 'dark' : 'light')
}

async function handleLogout() {
  loggingOut.value = true
  try {
    await auth.logout()
    await router.push({ name: 'login' })
  } finally {
    loggingOut.value = false
  }
}
</script>

<template>
  <div class="min-h-screen bg-slate-50 dark:bg-slate-950">
    <transition
      enter-active-class="transition-opacity duration-200"
      enter-from-class="opacity-0"
      enter-to-class="opacity-100"
      leave-active-class="transition-opacity duration-200"
      leave-from-class="opacity-100"
      leave-to-class="opacity-0"
    >
      <div
        v-if="mobileOpen"
        class="fixed inset-0 z-40 bg-slate-950/60 backdrop-blur-sm lg:hidden"
        aria-hidden="true"
        @click="mobileOpen = false"
      ></div>
    </transition>

    <aside
      class="fixed inset-y-0 left-0 z-50 flex w-64 flex-col border-r border-slate-200/80 bg-white/95 backdrop-blur-sm transition-transform duration-200 dark:border-slate-800 dark:bg-slate-900/95 lg:translate-x-0"
      :class="mobileOpen ? 'translate-x-0' : '-translate-x-full'"
    >
      <div class="flex h-16 items-center gap-3 border-b border-slate-200/80 px-5 dark:border-slate-800">
        <div
          class="flex h-10 w-10 items-center justify-center rounded-xl bg-gradient-to-br from-brand-500 to-brand-700 text-white shadow-md shadow-brand-500/25 ring-1 ring-white/20"
        >
          <i class="pi pi-shield text-base"></i>
        </div>
        <div class="min-w-0">
          <p class="truncate text-sm font-semibold text-slate-900 dark:text-white">
            API Security
          </p>
          <p class="truncate text-[11px] uppercase tracking-[0.14em] text-slate-500 dark:text-slate-400">
            Assessment Platform
          </p>
        </div>
      </div>

      <nav class="flex-1 space-y-1 overflow-y-auto px-3 py-5">
        <p class="px-3 pb-3 text-[11px] font-semibold uppercase tracking-[0.16em] text-slate-400 dark:text-slate-500">
          Workspace
        </p>
        <RouterLink
          v-for="item in navItems"
          :key="item.name"
          :to="{ name: item.name }"
          custom
          v-slot="{ href, navigate, isActive }"
        >
          <a
            :href="href"
            class="group flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition-all duration-150"
            :class="
              isActive
                ? 'bg-brand-50 text-brand-700 shadow-sm shadow-brand-100/60 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20 dark:shadow-none'
                : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-400 dark:hover:bg-slate-800/70 dark:hover:text-slate-100'
            "
            @click="navigate"
          >
            <span
              class="flex h-8 w-8 items-center justify-center rounded-lg transition-colors"
              :class="isActive ? 'bg-brand-100/80 text-brand-600 dark:bg-brand-500/15 dark:text-brand-300' : 'text-slate-400 group-hover:text-slate-600 dark:text-slate-500 dark:group-hover:text-slate-300'"
            >
              <i :class="[item.icon, 'text-[15px]']" :aria-hidden="true"></i>
            </span>
            <span class="truncate">{{ item.label }}</span>
            <span
              v-if="isActive"
              class="ml-auto h-1.5 w-1.5 rounded-full bg-brand-500 shadow-sm shadow-brand-400/50"
            ></span>
          </a>
        </RouterLink>
      </nav>

      <div class="border-t border-slate-200 p-3 dark:border-slate-800">
        <div class="mb-2 flex items-center gap-3 rounded-lg px-2 py-2">
          <div
            class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-slate-200 text-xs font-semibold text-slate-700 dark:bg-slate-800 dark:text-slate-200"
          >
            {{ userInitial }}
          </div>
          <div class="min-w-0">
            <p class="truncate text-sm font-medium text-slate-800 dark:text-slate-100">
              {{ auth.user?.name || 'Signed in' }}
            </p>
            <p class="truncate text-xs text-slate-500 dark:text-slate-400">
              {{ auth.user?.email || '' }}
            </p>
          </div>
        </div>
        <Button
          label="Sign out"
          icon="pi pi-sign-out"
          severity="secondary"
          text
          class="w-full !justify-start"
          :loading="loggingOut"
          @click="handleLogout"
        />
      </div>
    </aside>

    <div class="lg:pl-64">
      <header
        class="sticky top-0 z-30 flex h-16 items-center gap-3 border-b border-slate-200/80 bg-white/80 px-4 backdrop-blur-md dark:border-slate-800 dark:bg-slate-900/80 sm:px-6 lg:px-8"
      >
        <Button
          icon="pi pi-bars"
          severity="secondary"
          text
          rounded
          aria-label="Open navigation"
          class="lg:hidden"
          @click="mobileOpen = true"
        />

        <div class="min-w-0 flex-1">
          <h1 class="truncate text-base font-semibold text-slate-900 dark:text-white sm:text-lg">
            {{ pageTitle }}
          </h1>
          <p class="hidden text-xs text-slate-500 dark:text-slate-400 sm:block">
            Gateway discovery and API risk visibility
          </p>
        </div>

        <Button
          :icon="isDark ? 'pi pi-sun' : 'pi pi-moon'"
          severity="secondary"
          text
          rounded
          :aria-label="isDark ? 'Switch to light theme' : 'Switch to dark theme'"
          :title="isDark ? 'Switch to light theme' : 'Switch to dark theme'"
          @click="toggleTheme"
        />
        <div
          class="hidden h-8 w-8 items-center justify-center rounded-full bg-slate-200 text-xs font-semibold text-slate-700 dark:bg-slate-800 dark:text-slate-200 sm:flex"
          :title="auth.user?.email || ''"
        >
          {{ userInitial }}
        </div>
      </header>

      <main class="mx-auto w-full max-w-7xl px-4 py-6 sm:px-6 lg:px-8 lg:py-8">
        <RouterView />
      </main>
    </div>
  </div>
</template>
