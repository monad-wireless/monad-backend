<script setup lang="ts">
// Operator notes on a run or a recording (run_notes): append-only, newest first. Quarantine,
// release and state changes write one by themselves; this adds a free note.
import { ref } from 'vue'
import { api } from '../api'
import { toast } from '../toast'
import type { Note, Result } from '../types'
import When from './When.vue'
import State from './State.vue'

const props = defineProps<{ base: string; notes: Note[] }>()
const emit = defineEmits<{ changed: [] }>()
const text = ref('')
const busy = ref(false)
const TONE: Record<string, 'bad' | 'ok' | 'muted' | 'live'> = { quarantine: 'bad', release: 'ok', state: 'live', note: 'muted' }

async function add(): Promise<void> {
  busy.value = true
  try {
    const r = await api.post<Result>(`${props.base}/notes`, { text: text.value })
    toast(r.level, r.message)
    text.value = ''
    emit('changed')
  } catch (e) { toast('warning', e instanceof Error ? e.message : String(e)) } finally { busy.value = false }
}
</script>

<template>
  <section class="panel notes">
    <h3>Notes <small class="muted">{{ notes.length }}</small></h3>
    <form class="inline-form" @submit.prevent="add">
      <input v-model="text" type="text" maxlength="2000" placeholder="Add a note (e.g. phone left on the desk for 3 min)" />
      <button class="btn small" type="submit" :disabled="busy || text.trim() === ''">Add note</button>
    </form>
    <ol v-if="notes.length" class="note-list">
      <li v-for="n in notes" :key="n.id">
        <State :value="n.kind" :tone="TONE[n.kind] ?? 'muted'" />
        <span class="note-text">{{ n.text }}</span>
        <span class="muted note-meta">{{ n.author }} · {{ n.source }} · <When :at="n.at" /></span>
      </li>
    </ol>
    <p v-else class="ui-note">No note yet. Append-only: a note is never edited or deleted.</p>
  </section>
</template>
