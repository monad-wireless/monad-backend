<script setup lang="ts">
// ONE INSTALLATION of the app. A reinstall is a new row, so one phone can appear more than once;
// the inventory table groups installations by machine. The blocks are the LATEST descriptor; the
// evidence for a given run is the snapshot on that run. The label is the one editable field.
import { computed, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { api } from '../api'
import { usePoll } from '../poll'
import { toast } from '../toast'
import { bytes } from '../format'
import type { HandsetDetail, Result, SessionRow } from '../types'
import DataTable, { type Column } from '../components/DataTable.vue'
import State from '../components/State.vue'
import When from '../components/When.vue'
import FactBlocks from '../components/FactBlocks.vue'

const route = useRoute()
const id = computed(() => String(route.params.id))
const hs = usePoll(() => api.get<HandsetDetail>(`/handsets/${id.value}`), 60_000)
const h = computed(() => hs.data.value)

const label = ref('')
const editing = ref(false)
watch(h, (v) => { if (v && !editing.value) label.value = v.label ?? '' })
async function saveLabel(): Promise<void> {
  try {
    const r = await api.post<Result>(`/handsets/${id.value}/label`, { label: label.value })
    toast(r.level, r.message)
    editing.value = false
    await hs.refresh()
  } catch (e) { toast('warning', e instanceof Error ? e.message : String(e)) }
}

type R = HandsetDetail['runs'][number]
const runCols: Column<R>[] = [
  { key: 'started_at', label: 'Started' },
  { key: 'who', label: 'Participant', value: (r) => r.user?.name || r.user?.email || 'account removed', wrap: true },
  { key: 'quest', label: 'Quest', filter: true },
  { key: 'node', label: 'Node', hideBelow: 1100 },
  { key: 'status', label: 'State', filter: true },
  { key: 'completed_at', label: 'Completed', hideBelow: 900 },
]
const sessionCols: Column<SessionRow>[] = [
  { key: 'first_at', label: 'Uploaded' },
  { key: 'short', label: 'Session' },
  { key: 'quest', label: 'Quest', filter: true },
  { key: 'bytes', label: 'Size', align: 'right', value: (s) => bytes(s.bytes), sort: (s) => s.bytes },
  { key: 'complete', label: 'Sidecar', value: (s) => (s.complete ? 'complete' : 'missing'), filter: true },
]
type M = HandsetDetail['by_machine'][number]
const machineCols: Column<M>[] = [
  { key: 'platform', label: 'Platform', filter: true },
  { key: 'machine', label: 'Machine' },
  { key: 'installations', label: 'Installations', align: 'right' },
  { key: 'enrollments', label: 'Runs', align: 'right' },
]
</script>

<template>
  <div class="page">
    <RouterLink to="/runs" class="crumb">← Runs</RouterLink>
    <div v-if="hs.error.value && !h" class="banner bad">{{ hs.error.value }}</div>
    <div v-else-if="!h" class="skeleton-block" />
    <template v-else>
      <header class="page-head person-head">
        <div>
          <h1>{{ h.name }}</h1>
          <p class="lede">{{ h.platform }} <code>{{ h.machine ?? '—' }}</code> · OS {{ h.os ?? '—' }} · build {{ h.build ?? '—' }} ·
            first seen <When :at="h.first_seen" /> · last seen <When :at="h.last_seen" rel /></p>
        </div>
        <div class="head-actions"><a class="btn ghost small" :href="h.classic">Classic page ↗</a></div>
      </header>

      <section class="panel">
        <h3>Operator label</h3>
        <form class="inline-form" @submit.prevent="saveLabel">
          <input v-model="label" type="text" maxlength="255" placeholder="e.g. Lab iPhone 3 (blue case)" @input="editing = true" />
          <button class="btn primary small" type="submit" :disabled="!editing">Save</button>
        </form>
        <p class="ui-note">The only editable field. Everything else is what the phone reported. Installation <code>{{ h.installation_id }}</code>.</p>
      </section>

      <section class="section">
        <h2>Latest descriptor</h2>
        <FactBlocks :blocks="h.descriptor" prefix="latest" />
      </section>

      <section class="section">
        <h2>Runs on this installation <small class="muted">{{ h.runs_count }} counted by the server</small></h2>
        <DataTable :rows="h.runs" :columns="runCols" :row-key="(r) => r.id" :row-to="(r) => `/runs/${r.id}`" label="runs"
                   :initial-sort="{ key: 'started_at', dir: 'desc' }" empty="No run on this installation.">
          <template #cell-started_at="{ row }"><When :at="row.started_at" /></template>
          <template #cell-node="{ row }"><code v-if="row.node">{{ row.node }}</code><span v-else class="muted">—</span></template>
          <template #cell-status="{ row }"><State :value="row.status" /><State v-if="row.quarantined" value="quarantined" /></template>
          <template #cell-completed_at="{ row }"><When :at="row.completed_at" /></template>
        </DataTable>
      </section>

      <section class="section">
        <h2>Recording sessions from this installation</h2>
        <DataTable :rows="h.sessions" :columns="sessionCols" :row-key="(s) => s.id" :row-to="(s) => `/recordings/${encodeURIComponent(s.id)}`"
                   label="recordings" empty="No recording from this installation.">
          <template #cell-first_at="{ row }"><When :at="row.first_at" /></template>
          <template #cell-short="{ row }"><code>{{ row.short }}</code></template>
          <template #cell-complete="{ row }"><State :value="row.complete ? 'complete' : 'no sidecar'" :tone="row.complete ? 'ok' : 'warn'" /></template>
        </DataTable>
      </section>

      <section class="section">
        <h2>Installations by machine <small class="muted">whole inventory</small></h2>
        <DataTable :rows="h.by_machine" :columns="machineCols" :row-key="(m) => m.platform + (m.machine ?? '')" label="machines"
                   :initial-sort="{ key: 'installations', dir: 'desc' }">
          <template #cell-machine="{ row }"><code :class="{ current: row.machine === h!.machine && row.platform === h!.platform }">{{ row.machine ?? '—' }}</code></template>
        </DataTable>
      </section>
    </template>
  </div>
</template>
