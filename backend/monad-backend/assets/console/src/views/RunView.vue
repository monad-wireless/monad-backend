<script setup lang="ts">
// ONE RUN, read end to end: who, on what phone, at which node, step by step, what it uploaded.
// The two writes are the operator's: run state (only the state moves) and study membership.
import { computed, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { api } from '../api'
import { usePoll } from '../poll'
import { toast } from '../toast'
import { duration, words } from '../format'
import type { Result, RunDetail } from '../types'
import DataTable, { type Column } from '../components/DataTable.vue'
import State from '../components/State.vue'
import When from '../components/When.vue'
import FactBlocks from '../components/FactBlocks.vue'
import WalkFigures from '../components/WalkFigures.vue'
import StudyMembership from '../components/StudyMembership.vue'
import RunNotes from '../components/RunNotes.vue'

const route = useRoute()
const id = computed(() => String(route.params.id))
const run = usePoll(() => api.get<RunDetail>(`/runs/${id.value}`), 30_000)
const r = computed(() => run.data.value)

const nextStatus = ref('')
watch(r, (v) => { if (v && nextStatus.value === '') nextStatus.value = v.status })
const busy = ref(false)
async function setStatus(): Promise<void> {
  if (!r.value || nextStatus.value === r.value.status) return
  busy.value = true
  try {
    const res = await api.post<Result>(`/runs/${id.value}/status`, { status: nextStatus.value })
    toast(res.level, res.message)
    await run.refresh()
  } catch (e) {
    toast('warning', e instanceof Error ? e.message : String(e))
    if (r.value) nextStatus.value = r.value.status
  } finally { busy.value = false }
}

type Step = RunDetail['timeline'][number]
const stepCols: Column<Step>[] = [
  { key: 'index', label: '#', align: 'right', sort: (s) => s.index ?? 9999, width: '48px' },
  { key: 'name', label: 'Step', wrap: true },
  { key: 'type', label: 'Type', filter: true },
  { key: 'status', label: 'State', value: (s) => s.status ?? 'not served', filter: true },
  { key: 'started_at', label: 'Started', hideBelow: 1100 },
  { key: 'seconds', label: 'Took', align: 'right', value: (s) => duration(s.seconds), sort: (s) => s.seconds ?? -1 },
  { key: 'mono_ns', label: 'mono_ns', align: 'right', hideBelow: 1300 },
  { key: 'data', label: 'Step data', wrap: true, value: (s) => (s.data ? JSON.stringify(s.data) : ''), sort: () => null },
  { key: 'skips', label: 'Skips', wrap: true, value: (s) => s.skips.map((k) => `${k.code ?? 'no code'} ${k.message ?? ''}`).join('; '), sort: (s) => s.skips.length },
]
type ScanRow = RunDetail['scans'][number]
const scanCols: Column<ScanRow>[] = [
  { key: 'received_at', label: 'Received' },
  { key: 'recording', label: 'Recording' },
  { key: 'lab_session', label: 'Ground-truth session', filter: true },
  { key: 'zone', label: 'Zone', filter: true },
  { key: 'direction', label: 'Direction', filter: true },
  { key: 'mono_ns', label: 'mono_ns', align: 'right' },
]
</script>

<template>
  <div class="page">
    <RouterLink to="/runs" class="crumb">← Runs</RouterLink>
    <div v-if="run.error.value && !r" class="banner bad">{{ run.error.value }}</div>
    <div v-else-if="!r" class="skeleton-block" />
    <template v-else>
      <header class="page-head person-head">
        <div>
          <h1>Run <code>{{ r.id.slice(0, 8) }}</code></h1>
          <p class="lede">
            <State :value="r.status" /><State v-if="r.quarantine" value="quarantined" />
            {{ r.quest?.name ?? 'Unknown quest' }}<span v-if="r.quest?.revision"> · revision {{ r.quest.revision }}</span>
            · started <When :at="r.started_at" />
          </p>
        </div>
      </header>

      <div class="strip">
        <div class="tile"><span class="k">Participant</span>
          <span class="v text"><RouterLink v-if="r.user" :to="`/people/${r.user.id}`">{{ r.user.name || r.user.email }}</RouterLink><span v-else class="muted">account removed</span></span></div>
        <div class="tile"><span class="k">Node</span><span class="v text"><code>{{ r.node ?? '—' }}</code></span></div>
        <div class="tile"><span class="k">Handset</span>
          <span class="v text"><RouterLink v-if="r.handset" :to="`/handsets/${r.handset.id}`">{{ r.handset.name }}</RouterLink><span v-else class="muted">not reported</span></span></div>
        <div class="tile"><span class="k">Completion received</span><span class="v text"><When :at="r.completion_received_at" /></span></div>
        <div class="tile"><span class="k">Points</span><span class="v">{{ r.points ?? '—' }}</span></div>
      </div>

      <div class="two-col even">
        <section class="panel">
          <h3>Run state</h3>
          <form class="inline-form" @submit.prevent="setStatus">
            <select v-model="nextStatus" aria-label="Run state">
              <option v-for="s in r.statuses" :key="s" :value="s" :disabled="s === 'completed' && !r.can_complete">{{ words(s) }}</option>
            </select>
            <button class="btn primary small" type="submit" :disabled="busy || nextStatus === r.status">Set</button>
          </form>
          <p class="ui-note">Only the state moves; steps and timestamps stay as the app sent them. "Completed" needs a completion the server received, and gives a run without an award the quest's points.</p>
        </section>
        <StudyMembership noun="run" :base="`/runs/${r.id}`" :quarantine="r.quarantine" @changed="run.refresh()" />
      </div>
      <div class="section"><RunNotes :base="`/runs/${r.id}`" :notes="r.notes" @changed="run.refresh()" /></div>

      <section class="section">
        <h2>Steps, in the order this walker was asked</h2>
        <DataTable :rows="r.timeline" :columns="stepCols" :row-key="(s) => `${s.index}-${s.name}`" label="steps" :page-size="50"
                   :initial-sort="{ key: 'index', dir: 'asc' }" empty="No steps.">
          <template #cell-type="{ row }"><code>{{ row.type ?? '—' }}</code></template>
          <template #cell-status="{ row }"><State v-if="row.status" :value="row.status" /><State v-else value="not served" tone="muted" /></template>
          <template #cell-started_at="{ row }"><When :at="row.started_at" seconds /></template>
          <template #cell-data="{ row }"><code v-if="row.data" class="json">{{ JSON.stringify(row.data) }}</code><span v-else class="muted">—</span></template>
          <template #cell-skips="{ row }">
            <span v-if="row.skips.length === 0" class="muted">—</span>
            <div v-for="(k, i) in row.skips" :key="i"><code>{{ k.code ?? 'no code' }}</code> {{ k.message }}</div>
          </template>
        </DataTable>
        <p class="ui-note">
          Realised route: <code v-if="r.realised_route">{{ r.realised_route.join(' → ') }}</code><span v-else>declared order</span>.
          Data path <code>{{ r.data_path ?? '—' }}</code>. Client clock completion <When :at="r.completed_client_at" />.
        </p>
      </section>

      <section class="section">
        <h2>Handset at start</h2>
        <FactBlocks :blocks="r.handset_snapshot" empty="No descriptor on this run (app build predates IP-149)." />
      </section>

      <section class="section">
        <h2>Recording sessions naming this run</h2>
        <p v-if="r.sessions.length === 0" class="muted">None uploaded.</p>
        <div v-for="s in r.sessions" :key="s.id" class="panel recording-card">
          <h3>
            <RouterLink :to="`/recordings/${encodeURIComponent(s.id)}`"><code>{{ s.short }}</code></RouterLink>
            <State :value="s.complete ? 'complete' : 'no sidecar'" :tone="s.complete ? 'ok' : 'warn'" />
            <State v-if="s.quarantine" value="quarantined" />
            <span class="muted">{{ s.artefacts_count }} files · uploaded <When :at="s.first_at" /></span>
          </h3>
          <WalkFigures :fig="s.figures" />
        </div>
      </section>

      <section class="section">
        <h2>Ground truth naming those sessions</h2>
        <DataTable :rows="r.scans" :columns="scanCols" :row-key="(s) => s.received_at + s.zone + s.mono_ns" label="scans" empty="None.">
          <template #cell-received_at="{ row }"><When :at="row.received_at" seconds /></template>
          <template #cell-recording="{ row }"><code>{{ row.recording?.slice(0, 8) ?? '—' }}</code></template>
          <template #cell-lab_session="{ row }"><code>{{ row.lab_session }}</code></template>
          <template #cell-zone="{ row }"><code>{{ row.zone }}</code></template>
        </DataTable>
      </section>
    </template>
  </div>
</template>
