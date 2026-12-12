<script setup lang="ts">
// Ctrl/⌘ K: jump to a page or find a person, quest, pass, run or recording.
// Pages are listed locally; records come from /admin/api/search, debounced, two characters up.
import { computed, nextTick, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { api, auth } from '../api'

interface Hit { kind: string; id: string; title: string; subtitle?: string | null; to?: string; href?: string }

const open = defineModel<boolean>({ required: true })
const router = useRouter()
const q = ref('')
const remote = ref<Hit[]>([])
const busy = ref(false)
const cursor = ref(0)
const input = ref<HTMLInputElement | null>(null)

const pages = computed<Hit[]>(() => {
  return [
    { kind: 'page', id: 'today', title: 'Today', to: '/' },
    { kind: 'page', id: 'event', title: 'Event day', to: '/event' },
    { kind: 'page', id: 'people', title: 'People', to: '/people' },
    { kind: 'page', id: 'awaiting', title: 'People · Needs an account', to: '/people?stage=awaiting' },
    { kind: 'page', id: 'guests', title: 'People · Guests', to: '/people?stage=guest' },
    { kind: 'page', id: 'runs', title: 'Runs', to: '/runs' },
    { kind: 'page', id: 'recordings', title: 'Runs · Recordings', to: '/runs?tab=recordings' },
    { kind: 'page', id: 'devices', title: 'Devices · Phones', to: '/devices' },
    { kind: 'page', id: 'nodes', title: 'Devices · Nodes', to: '/devices?tab=nodes' },
    { kind: 'page', id: 'quests', title: 'Quests', to: '/quests' },
    { kind: 'page', id: 'quest-new', title: 'Quests · New quest', to: '/quests/new' },
    { kind: 'page', id: 'passes', title: 'Access passes', to: '/passes' },
    { kind: 'page', id: 'notifications', title: 'Notifications', to: '/notifications' },
    { kind: 'page', id: 'fleet', title: 'Lab · Fleet', to: '/lab' },
    { kind: 'page', id: 'arming', title: 'Lab · Arming', to: '/lab?tab=arming' },
    { kind: 'page', id: 'placements', title: 'Lab · Placements', to: '/lab?tab=placements' },
    { kind: 'page', id: 'ground-truth', title: 'Lab · Ground truth', to: '/lab?tab=ground-truth' },
    { kind: 'page', id: 'bundle', title: 'Lab · Lab bundle', to: '/lab?tab=bundle' },
    { kind: 'page', id: 'settings', title: 'Settings', to: '/settings' },
  ]
})

const hits = computed<Hit[]>(() => {
  const n = q.value.trim().toLowerCase()
  const local = pages.value.filter((p) => n === '' || p.title.toLowerCase().includes(n))
  return [...local, ...remote.value]
})

let timer: number | undefined
watch(q, (v) => {
  cursor.value = 0
  window.clearTimeout(timer)
  if (v.trim().length < 2) { remote.value = []; busy.value = false; return }
  busy.value = true
  timer = window.setTimeout(async () => {
    try {
      const r = await api.get<{ q: string; results: Hit[] }>(`/search?q=${encodeURIComponent(v.trim())}`)
      if (r.q === q.value.trim()) remote.value = r.results
    } catch { remote.value = [] } finally { busy.value = false }
  }, 180)
})

watch(open, async (v) => {
  if (v) { q.value = ''; remote.value = []; cursor.value = 0; await nextTick(); input.value?.focus() }
})

function go(h: Hit | undefined): void {
  if (!h) return
  open.value = false
  if (h.to) router.push(h.to)
  else if (h.href) window.location.href = h.href
}

function key(e: KeyboardEvent): void {
  if (e.key === 'ArrowDown') { cursor.value = Math.min(hits.value.length - 1, cursor.value + 1); e.preventDefault() }
  else if (e.key === 'ArrowUp') { cursor.value = Math.max(0, cursor.value - 1); e.preventDefault() }
  else if (e.key === 'Enter') { go(hits.value[cursor.value]); e.preventDefault() }
  else if (e.key === 'Escape') { open.value = false }
}
</script>

<template>
  <Transition name="fade">
    <div v-if="open" class="palette-backdrop" @mousedown.self="open = false">
      <div class="palette" role="dialog" aria-modal="true" aria-label="Go to">
        <input ref="input" v-model="q" type="search" placeholder="Go to a page, or find a person, quest, pass, run…" aria-label="Search" @keydown="key" />
        <ul role="listbox">
          <li v-for="(h, i) in hits" :key="h.kind + h.id" role="option" :aria-selected="i === cursor"
              :class="{ on: i === cursor }" @mouseenter="cursor = i" @click="go(h)">
            <span class="kind">{{ h.kind }}</span>
            <span class="title">{{ h.title }}</span>
            <span v-if="h.subtitle" class="sub">{{ h.subtitle }}</span>
          </li>
          <li v-if="hits.length === 0" class="none">{{ busy ? 'Searching…' : 'Nothing matches.' }}</li>
        </ul>
        <div class="palette-foot"><kbd>↑</kbd><kbd>↓</kbd> move <kbd>↵</kbd> open <kbd>esc</kbd> close</div>
      </div>
    </div>
  </Transition>
</template>
