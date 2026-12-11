<script setup lang="ts">
// The latest enrollments, filterable by state, quest, node and participant kind. A row opens the
// console run page, where its state and study membership are set.
import { computed, ref } from 'vue'
import { api } from '../api'
import { usePoll } from '../poll'
import { bytes, duration } from '../format'
import type { Run, RunsResponse } from '../types'
import DataTable, { type Column } from './DataTable.vue'
import State from './State.vue'
import When from './When.vue'

const limit = ref(500)
const runs = usePoll(() => api.get<RunsResponse>(`/runs?limit=${limit.value}`), 20_000)
const win = ref<'24h' | '7d' | 'all'>('7d')
const w = computed(() => runs.data.value?.windows[win.value])

function seconds(r: Run): number | null {
  return r.started_at && r.completed_at ? (new Date(r.completed_at).getTime() - new Date(r.started_at).getTime()) / 1000 : null
}
const cols: Column<Run>[] = [
  { key: 'started_at', label: 'Started' },
  { key: 'who', label: 'Participant', value: (r) => r.user?.name || r.user?.email || 'account removed', wrap: true },
  { key: 'kind', label: 'Kind', value: (r) => (r.user?.guest ? 'guest' : r.user?.operator ? 'operator' : r.user ? 'participant' : 'removed'), filter: true, hideBelow: 1100 },
  { key: 'quest', label: 'Quest', filter: true, wrap: true },
  { key: 'node', label: 'Node', filter: true, hideBelow: 1100 },
  { key: 'handset', label: 'Handset', hideBelow: 1300 },
  { key: 'status', label: 'State', filter: true },
  { key: 'completed_at', label: 'Completed', hideBelow: 900 },
  { key: 'duration', label: 'Took', align: 'right', value: (r) => (seconds(r) == null ? '' : duration(seconds(r))), sort: (r) => seconds(r) ?? -1, hideBelow: 900 },
]
async function more(): Promise<void> { limit.value = Math.min(2000, limit.value * 2); await runs.refresh() }
</script>

<template>
  <div>
    <div class="seg" role="group" aria-label="Window">
      <button v-for="k in (['24h', '7d', 'all'] as const)" :key="k" type="button" :class="{ on: win === k }" @click="win = k">{{ k === 'all' ? 'All time' : k }}</button>
    </div>
    <div class="strip" v-if="w">
      <div class="tile"><span class="k">Started</span><span class="v">{{ w.started }}</span></div>
      <div class="tile"><span class="k">Completed</span><span class="v">{{ w.completed }}</span></div>
      <div class="tile"><span class="k">In progress</span><span class="v">{{ w.in_progress }}</span></div>
      <div class="tile" :class="{ bad: w.failed > 0 }"><span class="k">Failed</span><span class="v">{{ w.failed }}</span></div>
      <div class="tile"><span class="k">Abandoned</span><span class="v">{{ w.abandoned }}</span></div>
      <div class="tile"><span class="k">Uploaded</span><span class="v">{{ w.sessions }} · {{ bytes(w.bytes) }}</span></div>
      <div class="tile" :class="{ warn: w.incomplete > 0 }"><span class="k">Without sidecar</span><span class="v">{{ w.incomplete }}</span></div>
    </div>

    <DataTable :rows="runs.data.value?.rows ?? []" :columns="cols" :row-key="(r) => r.id" :row-to="(r) => `/runs/${r.id}`"
               label="runs" :loading="runs.loading.value" :page-size="50" :initial-sort="{ key: 'started_at', dir: 'desc' }"
               :search-text="(r) => [r.id, r.user?.name, r.user?.email, r.quest, r.node, r.handset, r.status].filter(Boolean).join(' ')"
               empty="No run yet. A row appears when someone starts a quest.">
      <template #cell-started_at="{ row }"><When :at="row.started_at" /></template>
      <template #cell-who="{ row }">
        <RouterLink v-if="row.user" :to="`/people/${row.user.id}`" class="identity"><span>{{ row.user.name || row.user.email }}</span></RouterLink>
        <State v-else value="account removed" tone="muted" />
      </template>
      <template #cell-node="{ row }"><code v-if="row.node">{{ row.node }}</code><span v-else class="muted">—</span></template>
      <template #cell-status="{ row }"><State :value="row.status" /><State v-if="row.quarantined" value="quarantined" /></template>
      <template #cell-completed_at="{ row }"><When :at="row.completed_at" /></template>
    </DataTable>
    <p v-if="runs.data.value && runs.data.value.rows.length >= runs.data.value.limit && limit < 2000" class="ui-note">
      Older runs exist. <button class="btn small" type="button" @click="more">Load {{ Math.min(2000, limit * 2) }}</button>
    </p>
  </div>
</template>
