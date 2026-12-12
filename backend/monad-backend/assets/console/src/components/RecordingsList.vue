<script setup lang="ts">
// The recording-session register (lab_sessions), newest first: one row per session the app
// uploaded. Written by the upload path only; a row opens the console recording page.
import { ref } from 'vue'
import { api } from '../api'
import { usePoll } from '../poll'
import { bytes } from '../format'
import type { SessionRow } from '../types'
import DataTable, { type Column } from './DataTable.vue'
import State from './State.vue'
import When from './When.vue'

const limit = ref(500)
const recs = usePoll(() => api.ranged<{ rows: SessionRow[]; limit: number }>(`/recordings?limit=${limit.value}`), 30_000)

const cols: Column<SessionRow>[] = [
  { key: 'first_at', label: 'Uploaded' },
  { key: 'short', label: 'Session' },
  { key: 'participant', label: 'Participant', wrap: true },
  { key: 'quest', label: 'Quest', filter: true },
  { key: 'platform', label: 'Platform', filter: true, hideBelow: 1100 },
  { key: 'artefacts_count', label: 'Files', align: 'right', hideBelow: 900 },
  { key: 'bytes', label: 'Size', align: 'right', value: (s) => bytes(s.bytes), sort: (s) => s.bytes },
  { key: 'complete', label: 'Sidecar', value: (s) => (s.complete ? 'complete' : 'missing'), filter: true },
  { key: 'study', label: 'Study', value: (s) => (s.out_of_study ? 'out' : 'in'), filter: true },
]
async function more(): Promise<void> { limit.value = Math.min(2000, limit.value * 2); await recs.refresh() }
</script>

<template>
  <div>
    <DataTable :rows="recs.data.value?.rows ?? []" :columns="cols" :row-key="(s) => s.id" :row-to="(s) => `/recordings/${encodeURIComponent(s.id)}`"
               label="recordings" :loading="recs.loading.value" :page-size="50" :initial-sort="{ key: 'first_at', dir: 'desc' }"
               :search-text="(s) => `${s.id} ${s.participant} ${s.quest ?? ''} ${s.machine ?? ''}`"
               empty="No recording uploaded yet.">
      <template #cell-first_at="{ row }"><When :at="row.first_at" /></template>
      <template #cell-short="{ row }"><code>{{ row.short }}</code></template>
      <template #cell-participant="{ row }">
        <RouterLink v-if="row.user_id" :to="`/people/${row.user_id}`">{{ row.participant }}</RouterLink>
        <code v-else>{{ row.participant }}</code>
      </template>
      <template #cell-complete="{ row }"><State :value="row.complete ? 'complete' : 'no sidecar'" :tone="row.complete ? 'ok' : 'warn'" /></template>
      <template #cell-study="{ row }"><State :value="row.out_of_study ? 'quarantined' : 'in study'" :tone="row.out_of_study ? 'bad' : 'ok'" /></template>
    </DataTable>
    <p v-if="recs.data.value && recs.data.value.rows.length >= recs.data.value.limit && limit < 2000" class="ui-note">
      Older recordings exist. <button class="btn small" type="button" @click="more">Load {{ Math.min(2000, limit * 2) }}</button>
    </p>
  </div>
</template>
