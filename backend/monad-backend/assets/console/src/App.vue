<script setup lang="ts">
// The console shell: one rail, one top bar, one content column. Pages swap in place; the rail,
// the live indicator and the palette never reload.
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { auth } from './api'
import { liveState } from './poll'
import { prefs } from './prefs'
import { toasts, dismiss } from './toast'
import { ago } from './format'
import { now } from './tick'
import CommandPalette from './components/CommandPalette.vue'
import RangePicker from './components/RangePicker.vue'
import { rangeParams } from './range'

const route = useRoute()
const palette = ref(false)
const railOpen = ref(false)
// A plain GET of the current console page while signed out: the firewall saves it as the target
// and sends the browser to the login, which then returns here.
const router = useRouter()
const here = computed(() => router.resolve(route.fullPath).href)

// Grouped by job: what is happening, what was recorded, what participants are given, the instrument.
const nav: { head?: string; items: { to: string; label: string; exact?: boolean }[] }[] = [
  { items: [{ to: '/', label: 'Today', exact: true }, { to: '/event', label: 'Event day' }] },
  { head: 'Study', items: [{ to: '/runs', label: 'Runs' }, { to: '/people', label: 'People' }, { to: '/devices', label: 'Devices' }] },
  { head: 'Content', items: [{ to: '/quests', label: 'Quests' }, { to: '/passes', label: 'Access passes' }, { to: '/notifications', label: 'Notifications' }] },
  { head: 'Instrument', items: [{ to: '/lab', label: 'Lab' }, { to: '/settings', label: 'Settings' }] },
]

function isActive(to: string, exact = false): boolean {
  return exact ? route.path === to : route.path === to || route.path.startsWith(to + '/')
}

function onKey(e: KeyboardEvent): void {
  if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); palette.value = !palette.value }
  else if (e.key === '/' && !(e.target as HTMLElement).closest('input,textarea,select')) { e.preventDefault(); palette.value = true }
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
const mac = /Mac|iPhone|iPad/.test(navigator.platform)
</script>

<template>
  <a class="skip" href="#main">Skip to content</a>
  <div class="shell" :class="{ 'rail-open': railOpen }">
    <aside class="rail">
      <RouterLink to="/" class="brand" @click="railOpen = false">
        <span class="word">MonadCount</span><span class="sub">lab console</span>
      </RouterLink>
      <nav aria-label="Sections">
        <template v-for="g in nav" :key="g.head ?? 'top'">
          <div v-if="g.head" class="rail-head">{{ g.head }}</div>
          <RouterLink v-for="n in g.items" :key="n.to" :to="{ path: n.to, query: rangeParams }" :class="{ on: isActive(n.to, n.exact) }"
                      :aria-current="isActive(n.to, n.exact) ? 'page' : undefined" @click="railOpen = false">{{ n.label }}</RouterLink>
        </template>
      </nav>
      <div class="rail-foot">
        <span>Clock</span><strong>{{ auth.session?.timezone ?? '…' }}</strong>
        <a v-if="auth.session" class="mobile-only" :href="auth.session.logout">Sign out ({{ auth.session.user.email }})</a>
      </div>
    </aside>

    <div class="main-col">
      <header class="top">
        <button class="btn ghost rail-toggle" type="button" aria-label="Menu" @click="railOpen = !railOpen">☰</button>
        <button class="search-trigger" type="button" @click="palette = true">
          <span>Go to or find…</span><kbd>{{ mac ? '⌘' : 'Ctrl' }} K</kbd>
        </button>
        <RangePicker />
        <div class="top-right">
          <button v-if="liveState.active" type="button" class="live" :class="{ paused: !prefs.live, busy: liveState.refreshing }"
                  :title="prefs.live ? 'Auto-refresh is on. Click to pause.' : 'Auto-refresh is paused. Click to resume.'"
                  @click="prefs.live = !prefs.live">
            <span class="dot" aria-hidden="true" />
            <span>{{ prefs.live ? 'Live' : 'Paused' }}</span>
            <span v-if="liveState.updatedAt" class="muted">· {{ ago(new Date(liveState.updatedAt).toISOString(), Math.max(now, liveState.updatedAt)) }}</span>
          </button>
          <button v-if="liveState.active" type="button" class="btn ghost small" title="Refresh now" @click="liveState.refresh?.()">↻</button>
          <button type="button" class="btn ghost small" :aria-pressed="prefs.dense" title="Row density" @click="prefs.dense = !prefs.dense">{{ prefs.dense ? 'Dense rows' : 'Comfortable rows' }}</button>
          <span v-if="auth.session" class="who" :title="auth.session.user.email">{{ auth.session.user.name || auth.session.user.email }}</span>
          <a v-if="auth.session" class="btn ghost small" :href="auth.session.logout">Sign out</a>
        </div>
      </header>

      <div v-if="auth.expired" class="banner bad" role="alert">
        Your session ended. <a :href="here">Sign in again</a> and you return to this page.
      </div>

      <main id="main">
        <RouterView v-slot="{ Component, route: r }">
          <Transition name="page" mode="out-in">
            <component :is="Component" :key="r.fullPath.split('?')[0]" />
          </Transition>
        </RouterView>
      </main>
    </div>
  </div>

  <CommandPalette v-model="palette" />

  <div class="toasts" aria-live="polite">
    <TransitionGroup name="toast">
      <div v-for="t in toasts" :key="t.id" class="toast" :class="`toast-${t.level}`" role="status">
        <span>{{ t.message }}</span>
        <button type="button" aria-label="Dismiss" @click="dismiss(t.id)">×</button>
      </div>
    </TransitionGroup>
  </div>
</template>
