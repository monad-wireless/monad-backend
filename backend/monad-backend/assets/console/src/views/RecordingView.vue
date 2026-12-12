<script setup lang="ts">
// ONE RECORDING SESSION: the sidecar block by block, the artefacts with 15-minute download links,
// the evidence seal and sweep receipts (IP-162), the walk figures, and the ground truth naming it.
// Written by the upload path only; the one write here is study membership.
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import { api } from '../api'
import { usePoll } from '../poll'
import { bytes, duration } from '../format'
import type { RecordingDetail } from '../types'
import DataTable, { type Column } from '../components/DataTable.vue'
import State from '../components/State.vue'
import When from '../components/When.vue'
import FactBlocks from '../components/FactBlocks.vue'
import WalkFigures from '../components/WalkFigures.vue'
import StudyMembership from '../components/StudyMembership.vue'
import RunNotes from '../components/RunNotes.vue'

const route = useRoute()
const id = computed(() => String(route.params.id))
// Slow clock: each read presigns every artefact link again.
const rec = usePoll(() => api.get<RecordingDetail>(`/recordings/${encodeURIComponent(id.value)}`), 60_000)
const s = computed(() => rec.data.value)

type Artefact = RecordingDetail['artefacts'][number]
const artefactCols: Column<Artefact>[] = [
  { key: 'file', label: 'File' },
  { key: 'bytes', label: 'Size', align: 'right', value: (a) => bytes(a.bytes), sort: (a) => a.bytes },
  { key: 'content_type', label: 'Type', hideBelow: 1100 },
  { key: 'transport', label: 'Transport', filter: true, hideBelow: 900 },
  { key: 'download', label: '', sort: () => null },
]
type Seal = RecordingDetail['seals'][number]
const sealCols: Column<Seal>[] = [
  { key: 'sha', label: 'Manifest' },
  { key: 'state', label: 'State' },
  { key: 'sweeps', label: 'Sweeps', align: 'right' },
  { key: 'received_at', label: 'Received' },
  { key: 'verified_at', label: 'Verified' },
  { key: 'reasons', label: 'Reasons', wrap: true, value: (x) => x.reasons.join(', ') },
]
type Ref = RecordingDetail['references'][number]
const refCols: Column<Ref>[] = [
  { key: 'sweep', label: 'Sweep' },
  { key: 'status', label: 'Status' },
  { key: 'phase', label: 'Phase' },
  { key: 'count', label: 'Count', align: 'right' },
  { key: 'coverage', label: 'Coverage' },
  { key: 'protocol', label: 'Protocol' },
  { key: 'reasons', label: 'Reasons', wrap: true, value: (x) => x.reasons.join(', ') },
]
type ScanRow = RecordingDetail['scans'][number]
const scanCols: Column<ScanRow>[] = [
  { key: 'received_at', label: 'Received' },
  { key: 'lab_session', label: 'Ground-truth session' },
  { key: 'zone', label: 'Zone', filter: true },
  { key: 'direction', label: 'Direction', filter: true },
  { key: 'token', label: 'Participant token', hideBelow: 1100 },
  { key: 'mono_ns', label: 'mono_ns', align: 'right' },
]
const SEAL_TONE: Record<string, 'ok' | 'warn' | 'bad'> = { accepted: 'ok', verified: 'ok', pending: 'warn', invalid: 'bad', conflict: 'bad' }
</script>

<template>
  <div class="page">
    <RouterLink to="/runs?tab=recordings" class="crumb">← Recordings</RouterLink>
    <div v-if="rec.error.value && !s" class="banner bad">{{ rec.error.value }}</div>
    <div v-else-if="!s" class="skeleton-block" />
    <template v-else>
      <header class="page-head person-head">
        <div>
          <h1>Recording <code>{{ s.short }}</code></h1>
          <p class="lede">
            <State :value="s.complete ? 'complete' : 'no sidecar'" :tone="s.complete ? 'ok' : 'warn'" />
            <State v-if="s.interrupted" :value="`interrupted: ${s.interrupted}`" tone="bad" />
            <State v-if="s.out_of_study" value="out of the study" tone="bad" />
            uploaded <When :at="s.first_at" /> · <code>{{ s.id }}</code>
          </p>
        </div>
      </header>

      <div class="strip">
        <div class="tile"><span class="k">Participant</span>
          <span class="v text"><RouterLink v-if="s.user" :to="`/people/${s.user.id}`">{{ s.user.name || s.user.email }}</RouterLink><code v-else>{{ s.participant_id }}</code></span></div>
        <div class="tile"><span class="k">Run</span>
          <span class="v text"><RouterLink v-if="s.enrollment" :to="`/runs/${s.enrollment.id}`"><code>{{ s.enrollment.id.slice(0, 8) }}</code></RouterLink> <State v-if="s.enrollment" :value="s.enrollment.status" /><span v-if="!s.enrollment" class="muted">not resolved</span></span></div>
        <div class="tile"><span class="k">Quest</span><span class="v text">{{ s.quest ?? '—' }}</span></div>
        <div class="tile"><span class="k">Handset</span>
          <span class="v text"><RouterLink v-if="s.handset" :to="`/handsets/${s.handset.id}`">{{ s.handset.name }}</RouterLink><span v-else>{{ [s.platform, s.machine].filter(Boolean).join(' ') || '—' }}</span></span></div>
        <div class="tile"><span class="k">Duration</span><span class="v text">{{ duration(s.duration_seconds) }}</span></div>
        <div class="tile"><span class="k">Size</span><span class="v text">{{ s.artefacts_count }} files · {{ bytes(s.bytes) }}</span></div>
      </div>
      <p class="ui-note">Build <code>{{ s.build ?? '—' }}</code> · site <code>{{ s.site ?? '—' }}</code> · roles {{ s.roles.join(', ') || '—' }} ·
        started <When :at="s.started_at" seconds /> · ended <When :at="s.ended_at" seconds /> · sidecar <When :at="s.completed_at" /></p>

      <div class="section">
        <StudyMembership noun="recording" :base="`/recordings/${encodeURIComponent(s.id)}`" :quarantine="s.quarantine"
                         :inherited="s.enrollment?.quarantine ?? null" @changed="rec.refresh()" />
      </div>
      <div class="section"><RunNotes :base="`/recordings/${encodeURIComponent(s.id)}`" :notes="s.notes" @changed="rec.refresh()" /></div>

      <section class="section">
        <h2>Artefacts <small class="muted">download links are presigned for 15 minutes</small></h2>
        <DataTable :rows="s.artefacts" :columns="artefactCols" :row-key="(a) => a.file" label="files" empty="No artefacts recorded.">
          <template #cell-file="{ row }"><code>{{ row.file }}</code></template>
          <template #cell-download="{ row }"><a v-if="row.download" :href="row.download" class="btn small">Download</a><span v-else class="muted">link unavailable</span></template>
        </DataTable>
      </section>

      <section class="section">
        <h2>Evidence seal and sweep references <small class="muted">IP-162</small></h2>
        <DataTable :rows="s.seals" :columns="sealCols" :row-key="(x) => x.sha + x.received_at" label="seal attempts"
                   empty="No seal attempt. A legacy or non-Counting recording carries none; a sweep recording without one is pending until its manifest arrives.">
          <template #cell-sha="{ row }"><code>{{ row.sha }}…</code></template>
          <template #cell-state="{ row }"><State :value="row.state" :tone="SEAL_TONE[row.state] ?? 'muted'" /></template>
          <template #cell-received_at="{ row }"><When :at="row.received_at" /></template>
          <template #cell-verified_at="{ row }"><When :at="row.verified_at" /></template>
        </DataTable>
        <div class="gap" />
        <DataTable :rows="s.references" :columns="refCols" :row-key="(x) => x.sweep" label="sweep receipts"
                   empty="No sweep receipt. The completion named no room-sweep step, or has not arrived.">
          <template #cell-sweep="{ row }"><code>{{ row.sweep }}…</code></template>
          <template #cell-status="{ row }"><State :value="row.status" :tone="SEAL_TONE[row.status] ?? 'muted'" /></template>
          <template #cell-protocol="{ row }"><code>{{ row.protocol }}…</code></template>
        </DataTable>
        <p class="ui-note">The count is what the participant's completion summary claimed. A verified receipt means the sealed manifest names this sweep under the frozen protocol, not that the count is accurate.</p>
      </section>

      <section class="section">
        <h2>The walk</h2>
        <WalkFigures :fig="s.figures" />
      </section>

      <section class="section">
        <h2>Sidecar</h2>
        <FactBlocks :blocks="s.sidecar" empty="No metadata.json for this session. The streams above are all that arrived." />
      </section>

      <section class="section">
        <h2>Ground truth naming this recording</h2>
        <DataTable :rows="s.scans" :columns="scanCols" :row-key="(x) => x.received_at + x.zone + x.mono_ns" label="scans" empty="No scan carries this recording session id.">
          <template #cell-received_at="{ row }"><When :at="row.received_at" seconds /></template>
          <template #cell-lab_session="{ row }"><code>{{ row.lab_session }}</code></template>
          <template #cell-zone="{ row }"><code>{{ row.zone }}</code></template>
          <template #cell-token="{ row }"><code>{{ row.token }}</code></template>
        </DataTable>
      </section>
    </template>
  </div>
</template>
