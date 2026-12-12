<script setup lang="ts">
// LAB: the instrument. Fleet vitals (metrics store), the arming matrix (quests × nodes), the
// placement board (the mirror of PostGIS, written only by MCP), the lab bundle (Ansible's,
// read-only) and the ground-truth sessions. Nothing on this page writes.
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '../api'
import { usePoll } from '../poll'
import { duration } from '../format'
import DataTable, { type Column } from '../components/DataTable.vue'
import State from '../components/State.vue'
import When from '../components/When.vue'

const TABS = [
  { key: 'fleet', label: 'Fleet' }, { key: 'arming', label: 'Arming' }, { key: 'placements', label: 'Placements' },
  { key: 'ground-truth', label: 'Ground truth' }, { key: 'bundle', label: 'Lab bundle' },
] as const
const route = useRoute()
const router = useRouter()
const tab = computed(() => (TABS.some((t) => t.key === route.query.tab) ? String(route.query.tab) : 'fleet'))
function setTab(t: string): void { router.replace({ query: { ...route.query, tab: t } }) }
const floor = computed(() => String(route.query.floor ?? ''))

// One loader for the visible tab; ground truth follows the range.
const page = usePoll(() => (tab.value === 'ground-truth'
  ? api.ranged<any>('/lab/ground-truth')
  : api.get<any>(`/lab/${tab.value}${tab.value === 'placements' && floor.value ? `?floor=${encodeURIComponent(floor.value)}` : ''}`)), 30_000)
const d = computed(() => page.data.value)
function go(t: string): void { setTab(t); void page.refresh() }

// Fleet: one row per node, readings as columns. "Unreachable" is a sentence, never zeros.
const fleetRows = computed<Record<string, any>[]>(() => Object.entries((d.value?.nodes ?? {}) as Record<string, Record<string, unknown>>).map(([host, r]) => ({ host, ...r })))
const num = (v: unknown, digits = 1) => (typeof v === 'number' ? v.toFixed(digits) : v == null ? '—' : String(v))
const fleetCols: Column<any>[] = [
  { key: 'host', label: 'Node' },
  { key: 'capture_active', label: 'Capture', value: (r) => (Number(r.capture_active) > 0 ? 'capturing' : 'resting'), filter: true },
  { key: 'capture_rate_hz', label: 'CSI Hz', align: 'right', value: (r) => num(r.capture_rate_hz) },
  { key: 'monitor_frames_per_s', label: 'Frames/s', align: 'right', value: (r) => num(r.monitor_frames_per_s) },
  { key: 'soc_temp_c', label: 'SoC °C', align: 'right', value: (r) => num(r.soc_temp_c) },
  { key: 'nic_temp_c', label: 'NIC °C', align: 'right', value: (r) => num(r.nic_temp_c), hideBelow: 1100 },
  { key: 'cpu_busy_pct', label: 'CPU %', align: 'right', value: (r) => num(r.cpu_busy_pct), hideBelow: 1100 },
  { key: 'memory_used_pct', label: 'Mem %', align: 'right', value: (r) => num(r.memory_used_pct), hideBelow: 1300 },
  { key: 'uptime_seconds', label: 'Up', align: 'right', value: (r) => (typeof r.uptime_seconds === 'number' ? duration(r.uptime_seconds) : '—'), sort: (r) => Number(r.uptime_seconds ?? -1) },
]
const placementCols: Column<any>[] = [
  { key: 'key', label: 'Key' }, { key: 'kind', label: 'Kind', filter: true }, { key: 'room', label: 'Room', filter: true },
  { key: 'verdict', label: 'Verdict', filter: true },
  { key: 'quests', label: 'Named by', value: (r) => (r.quests ?? []).map((q: { name: string }) => q.name).join(', '), wrap: true },
]
const gtCols: Column<any>[] = [
  { key: 'lab_session_id', label: 'Ground-truth session' }, { key: 'scans', label: 'Scans', align: 'right' },
  { key: 'participants', label: 'Participants', align: 'right' }, { key: 'last_seen', label: 'Last scan' },
]
</script>

<template>
  <div class="page">
    <header class="page-head">
      <h1>Lab</h1>
      <p class="lede">The instrument: the fleet, which quests are armed where, the printed markers, the ground-truth sessions and the bundle the app loads. Read-only here.</p>
    </header>
    <nav class="tabs" aria-label="Lab">
      <button v-for="t in TABS" :key="t.key" type="button" class="tab" :class="{ on: tab === t.key }" @click="go(t.key)">{{ t.label }}</button>
    </nav>
    <div v-if="!d" class="skeleton-block" />

    <template v-else-if="tab === 'fleet'">
      <p v-if="!d.reachable" class="banner">The metrics store is unreachable. This is "could not ask", not "the fleet is quiet": no reading below would be true.</p>
      <template v-else>
        <div class="strip">
          <div v-for="(v, k) in d.scalars" :key="k" class="tile"><span class="k">{{ String(k).replace(/_/g, ' ') }}</span><span class="v">{{ num(v, Number.isInteger(v) ? 0 : 1) }}</span></div>
        </div>
        <DataTable :rows="fleetRows" :columns="fleetCols" :row-key="(r) => r.host" label="nodes" empty="No node reported.">
          <template #cell-host="{ row }"><code>{{ row.host }}</code></template>
          <template #cell-capture_active="{ row }"><State :value="Number(row.capture_active) > 0 ? 'capturing' : 'resting'" :tone="Number(row.capture_active) > 0 ? 'live' : 'muted'" /></template>
        </DataTable>
        <p class="ui-note">Read <When :at="typeof d.read_at === 'number' ? new Date(d.read_at * 1000).toISOString() : d.read_at" rel /> from the closed PromQL allow-list the public site uses (cached).</p>
      </template>
    </template>

    <template v-else-if="tab === 'arming'">
      <div class="dt"><div class="dt-scroll"><table>
        <thead><tr><th><span class="th">Quest</span></th><th v-for="n in d.devices" :key="n"><span class="th">{{ n }}</span></th></tr></thead>
        <tbody>
          <tr v-for="q in d.rows" :key="q.id">
            <td class="wrap"><RouterLink :to="`/quests/${encodeURIComponent(q.name)}`">{{ q.name }}</RouterLink> <State :value="q.audience" tone="muted" /></td>
            <td v-for="c in q.devices" :key="c.slug" :title="JSON.stringify(c.availability)"><State :value="c.armed ? 'armed' : '—'" :tone="c.armed ? 'ok' : 'muted'" /></td>
          </tr>
        </tbody>
      </table></div></div>
      <p class="ui-note">Armed and available are independent facts: hover a cell for the availability the server computed for that node.</p>
    </template>

    <template v-else-if="tab === 'placements'">
      <p class="lede">Floor
        <select :value="d.floor" @change="router.replace({ query: { ...route.query, floor: ($event.target as HTMLSelectElement).value } }).then(() => page.refresh())">
          <option v-for="f in d.floors" :key="f" :value="f">{{ f }}</option>
        </select>
        · <a class="btn small" :href="`/admin/print/placements?floor=${encodeURIComponent(d.floor)}`" target="_blank">Print marker sheet</a>
      </p>
      <div class="strip"><div v-for="(v, k) in d.counts" :key="k" class="tile" :class="{ bad: String(k) === 'mismatch' && Number(v) > 0 }"><span class="k">{{ String(k).replace('_', ' ') }}</span><span class="v">{{ v }}</span></div></div>
      <p v-if="!d.synced_at" class="banner">Never synced. Run <code>{{ d.export_command }}</code>, then <code>lab_placements_write</code>.</p>
      <p v-else class="ui-note">Mirror synced <When :at="d.synced_at" />. Placements are written only by MCP <code>lab_placements_write</code>; PostGIS is the position of record.</p>
      <section v-if="d.mismatch.length" class="section"><h2>Values a live quest names that no placement has</h2>
        <ul class="note-list"><li v-for="m in d.mismatch" :key="m.key"><code>{{ m.key }}</code><span>{{ (m.quests ?? []).map((q: any) => q.name).join(', ') }}</span></li></ul></section>
      <section class="section"><DataTable :rows="d.rows" :columns="placementCols" :row-key="(r) => r.key" label="placements" :page-size="50">
        <template #cell-key="{ row }"><code>{{ row.key }}</code></template>
        <template #cell-verdict="{ row }"><State :value="row.verdict" :tone="row.verdict === 'matched' ? 'ok' : 'muted'" /></template>
      </DataTable></section>
    </template>

    <template v-else-if="tab === 'ground-truth'">
      <DataTable :rows="d.rows" :columns="gtCols" :row-key="(r) => r.lab_session_id" :row-to="(r) => `/lab/ground-truth/${encodeURIComponent(r.lab_session_id)}`"
                 label="sessions" :initial-sort="{ key: 'last_seen', dir: 'desc' }" empty="No scan in this range.">
        <template #cell-lab_session_id="{ row }"><code>{{ row.lab_session_id }}</code></template>
        <template #cell-last_seen="{ row }"><When :at="row.last_seen" /></template>
      </DataTable>
      <p class="ui-note">Ground truth counts PEOPLE (a scan at a door), never phones; it is not mixed into any other number on this console.</p>
    </template>

    <template v-else>
      <ul v-if="d.warnings.length" class="note-list"><li v-for="w in d.warnings" :key="w"><State value="warning" tone="warn" /><span>{{ w }}</span></li></ul>
      <p v-else class="ui-note">No warning.</p>
      <p class="ui-note">Rendered by Ansible and bind-mounted read-only; an edit on the server would be reverted by the next run.</p>
      <pre class="json-block">{{ d.json }}</pre>
    </template>
  </div>
</template>
