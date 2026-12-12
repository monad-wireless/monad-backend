<script setup lang="ts">
// The runs in the selected range: totals, how they started over time, how each quest fared, and
// the rows. A row opens the run page, where its state and study membership are set.
import { computed, ref } from 'vue'
import { api } from '../api'
import { usePoll } from '../poll'
import { bytes, duration } from '../format'
import type { Activity, Run, StatsResponse } from '../types'
import DataTable, { type Column } from './DataTable.vue'
import State from './State.vue'
import When from './When.vue'
import TimelineChart from './TimelineChart.vue'
import { RUN_SERIES } from '../charts'

const limit = ref(500)
const runs = usePoll(() => api.ranged<{ rows: Run[]; activity: Activity; limit: number }>(`/runs?limit=${limit.value}`), 20_000)
const stats = usePoll(() => api.ranged<StatsResponse>('/stats'), 60_000, { live: false })
const w = computed(() => runs.data.value?.activity)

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
type Q = StatsResponse['by_quest'][number]
const questCols: Column<Q>[] = [
  { key: 'quest', label: 'Quest', wrap: true },
  { key: 'started', label: 'Started', align: 'right' },
  { key: 'completed', label: 'Completed', align: 'right' },
  { key: 'rate', label: 'Completion', align: 'right', value: (q) => (q.started ? `${Math.round((q.completed / q.started) * 100)} %` : '—'), sort: (q) => (q.started ? q.completed / q.started : -1) },
  { key: 'failed', label: 'Failed', align: 'right' },
  { key: 'abandoned', label: 'Abandoned', align: 'right' },
  { key: 'participants', label: 'People', align: 'right' },
  { key: 'median', label: 'Median time', align: 'right', value: (q) => duration(q.median_seconds), sort: (q) => q.median_seconds ?? -1 },
]
async function more(): Promise<void> { limit.value = Math.min(2000, limit.value * 2); await runs.refresh() }
</script>

<template>
  <div>
    <div class="strip" v-if="w">
      <div class="tile"><span class="k">Started</span><span class="v">{{ w.started }}</span></div>
      <div class="tile"><span class="k">Completed</span><span class="v">{{ w.completed }}</span></div>
      <div class="tile"><span class="k">In progress</span><span class="v">{{ w.in_progress }}</span></div>
      <div class="tile" :class="{ bad: w.failed > 0 }"><span class="k">Failed</span><span class="v">{{ w.failed }}</span></div>
      <div class="tile"><span class="k">Abandoned</span><span class="v">{{ w.abandoned }}</span></div>
      <div class="tile"><span class="k">Uploaded</span><span class="v">{{ w.sessions }} · {{ bytes(w.bytes) }}</span></div>
      <div class="tile" :class="{ warn: w.incomplete > 0 }"><span class="k">Without sidecar</span><span class="v">{{ w.incomplete }}</span></div>
    </div>

    <TimelineChart v-if="stats.data.value" title="Runs started" :bucket="stats.data.value.timeline.bucket"
                   :rows="stats.data.value.timeline.series" :series="RUN_SERIES" unit="runs"
                   how-to="Each column is one time bucket; its height is the runs that started in it, coloured by how each run stands now (a run started yesterday and still open counts as in progress)." />

    <section class="section" v-if="stats.data.value">
      <h2>By quest</h2>
      <DataTable :rows="stats.data.value.by_quest" :columns="questCols" :row-key="(q) => q.quest_id" label="quests"
                 :row-to="(q) => `/quests/${encodeURIComponent(q.quest)}`" empty="No run in this range." />
    </section>

    <section class="section">
      <h2>Runs</h2>
      <DataTable :rows="runs.data.value?.rows ?? []" :columns="cols" :row-key="(r) => r.id" :row-to="(r) => `/runs/${r.id}`"
                 label="runs" :loading="runs.loading.value" :page-size="50" :initial-sort="{ key: 'started_at', dir: 'desc' }"
                 :search-text="(r) => [r.id, r.user?.name, r.user?.email, r.quest, r.node, r.handset, r.status].filter(Boolean).join(' ')"
                 empty="No run in this range.">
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
        More runs in this range. <button class="btn small" type="button" @click="more">Load {{ Math.min(2000, limit * 2) }}</button>
      </p>
    </section>
  </div>
</template>
