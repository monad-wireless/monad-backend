<script setup lang="ts">
// QUESTS: every quest with its window state, revision, and how it fared in the selected range.
// A row opens the editor. "New quest" starts an empty one; import takes a lab_quest_read JSON.
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { api } from '../api'
import { usePoll } from '../poll'
import { toast } from '../toast'
import { duration } from '../format'
import DataTable, { type Column } from '../components/DataTable.vue'
import State from '../components/State.vue'
import When from '../components/When.vue'
import { rangeLabel } from '../range'

interface Q { name: string; status: string; audience: string; revision: number; points: number; available_from: string | null; available_to: string | null; steps: number; activity: null | { started: number; completed: number; failed: number; abandoned: number; median_seconds: number | null } }
const router = useRouter()
const list = usePoll(() => api.ranged<{ quests: Q[]; summary: { total: number; live: number } }>('/quests'), 60_000)

const cols: Column<Q>[] = [
  { key: 'name', label: 'Quest', wrap: true },
  { key: 'status', label: 'Window', filter: true },
  { key: 'audience', label: 'Audience', filter: true },
  { key: 'revision', label: 'Rev.', align: 'right', hideBelow: 900 },
  { key: 'steps', label: 'Steps', align: 'right', hideBelow: 900 },
  { key: 'started', label: 'Runs (range)', align: 'right', value: (q) => q.activity?.started ?? 0 },
  { key: 'rate', label: 'Completion', align: 'right', value: (q) => (q.activity?.started ? `${Math.round((q.activity.completed / q.activity.started) * 100)} %` : '—'), sort: (q) => (q.activity?.started ? q.activity.completed / q.activity.started : -1) },
  { key: 'median', label: 'Median time', align: 'right', value: (q) => duration(q.activity?.median_seconds), sort: (q) => q.activity?.median_seconds ?? -1, hideBelow: 1100 },
  { key: 'available_to', label: 'Closes', sort: (q) => q.available_to ?? '9999', hideBelow: 1100 },
]

const importing = ref(false)
const json = ref('')
async function doImport(): Promise<void> {
  let q: Record<string, unknown>
  try { q = JSON.parse(json.value) } catch { toast('warning', 'That is not JSON.'); return }
  try {
    const r = await api.post<{ level: 'success'; message: string }>('/quests', q)
    toast(r.level, r.message)
    importing.value = false
    void router.push(`/quests/${encodeURIComponent(String(q.name))}`)
  } catch (e) {
    const b = (e as { body?: { violations?: string[] } }).body
    toast('warning', [e instanceof Error ? e.message : String(e), ...(b?.violations ?? [])].join(' '), 9000)
  }
}
</script>

<template>
  <div class="page">
    <header class="page-head person-head">
      <div>
        <h1>Quests</h1>
        <p class="lede">Participant scripts. A quest name is unique; every changed step set is its next revision, and each run keeps the steps it was served. Runs follow the range ({{ rangeLabel }}).</p>
      </div>
      <div class="head-actions">
        <RouterLink class="btn primary small" to="/quests/new">New quest</RouterLink>
        <button class="btn small" type="button" @click="importing = !importing">Import JSON</button>
      </div>
    </header>
    <form v-if="importing" class="panel" @submit.prevent="doImport">
      <h3>Import</h3>
      <p class="ui-note">Paste a quest in the shape Export (or MCP lab_quest_read) gives. A taken name REPLACES that quest as its next revision.</p>
      <textarea v-model="json" rows="10" class="code-area" spellcheck="false" />
      <div class="actions"><button class="btn primary" type="submit">Write</button></div>
    </form>
    <DataTable :rows="list.data.value?.quests ?? []" :columns="cols" :row-key="(q) => q.name" :row-to="(q) => `/quests/${encodeURIComponent(q.name)}`"
               label="quests" :loading="list.loading.value" :page-size="50" empty="No quest yet.">
      <template #cell-status="{ row }"><State :value="row.status" :tone="row.status === 'live' ? 'live' : 'muted'" /></template>
      <template #cell-audience="{ row }"><State :value="row.audience" :tone="row.audience === 'operator' ? 'muted' : 'ok'" /></template>
      <template #cell-available_to="{ row }"><span v-if="!row.available_to" class="muted">never</span><When v-else :at="row.available_to" /></template>
    </DataTable>
  </div>
</template>
