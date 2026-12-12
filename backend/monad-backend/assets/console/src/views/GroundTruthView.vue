<script setup lang="ts">
// ONE GROUND-TRUTH SESSION: the live tally through the same service the phones read, the E3
// conflicts (never reconciled), the scans, and the recordings that name it.
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import { api } from '../api'
import { usePoll } from '../poll'
import DataTable, { type Column } from '../components/DataTable.vue'
import When from '../components/When.vue'

const route = useRoute()
const id = computed(() => String(route.params.id))
const s = usePoll(() => api.get<any>(`/lab/ground-truth/${encodeURIComponent(id.value)}`), 10_000)
const scanCols: Column<any>[] = [
  { key: 'received_at', label: 'Received' }, { key: 'zone', label: 'Zone', filter: true }, { key: 'direction', label: 'Direction', filter: true },
  { key: 'token', label: 'Participant token' }, { key: 'recording', label: 'Recording' }, { key: 'mono_ns', label: 'mono_ns', align: 'right', hideBelow: 1100 },
]
const conflictCols: Column<any>[] = [
  { key: 'observed_at', label: 'Observed' }, { key: 'zone', label: 'Zone' }, { key: 'accepted', label: 'Stored claim', wrap: true }, { key: 'rejected', label: 'Refused claim', wrap: true },
]
const flat = (o: unknown): [string, string][] => Object.entries((o ?? {}) as Record<string, unknown>).map(([k, v]) => [k, typeof v === 'object' ? JSON.stringify(v) : String(v)])
</script>

<template>
  <div class="page">
    <RouterLink to="/lab?tab=ground-truth" class="crumb">← Ground truth</RouterLink>
    <div v-if="!s.data.value" class="skeleton-block" />
    <template v-else>
      <h1>Session <code>{{ id }}</code></h1>
      <section class="panel"><h3>Live tally</h3>
        <table class="plain"><tbody><tr v-for="[k, v] in flat(s.data.value.aggregate)" :key="k"><th>{{ k }}</th><td><code>{{ v }}</code></td></tr></tbody></table>
        <p class="ui-note"><code>checked_in</code> counts each person once by their latest scan; <code>net_sum</code> is the literal cumulative sum. The gap is people who entered a zone without scanning out of the last one.</p>
      </section>
      <section class="section"><h2>Conflicts (E3)</h2>
        <DataTable :rows="s.data.value.conflicts" :columns="conflictCols" :row-key="(c) => c.scan_nonce + c.observed_at" label="conflicts" empty="No conflict: no scan nonce was claimed twice differently.">
          <template #cell-observed_at="{ row }"><When :at="row.observed_at" seconds /></template>
        </DataTable></section>
      <section class="section"><h2>Scans</h2>
        <DataTable :rows="s.data.value.scans" :columns="scanCols" :row-key="(r) => r.received_at + r.token + r.mono_ns" label="scans" :page-size="50">
          <template #cell-received_at="{ row }"><When :at="row.received_at" seconds /></template>
          <template #cell-recording="{ row }"><RouterLink v-if="row.recording" :to="`/recordings/${encodeURIComponent(row.recording)}`"><code>{{ row.recording.slice(0, 8) }}</code></RouterLink><span v-else class="muted">—</span></template>
        </DataTable></section>
    </template>
  </div>
</template>
