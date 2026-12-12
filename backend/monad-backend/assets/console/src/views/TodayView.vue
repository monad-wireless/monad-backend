<script setup lang="ts">
// TODAY: what needs a human, then what is running, then what just happened. Totals last.
// Postgres reads every 20 s; the fleet strip (Mimir, cached server-side) every 60 s.
import { computed } from 'vue'
import { api } from '../api'
import { usePoll } from '../poll'
import { bytes, duration } from '../format'
import type { FleetResponse, Run, StatsResponse, TodayResponse } from '../types'
import TimelineChart from '../components/TimelineChart.vue'
import { RUN_SERIES } from '../charts'
import { rangeLabel } from '../range'
import DataTable, { type Column } from '../components/DataTable.vue'
import State from '../components/State.vue'
import When from '../components/When.vue'
import Bars from '../components/Bars.vue'

const today = usePoll(() => api.ranged<TodayResponse>('/today'), 20_000)
const stats = usePoll(() => api.ranged<StatsResponse>('/stats'), 60_000, { live: false })
const fleet = usePoll(() => api.get<FleetResponse>('/fleet'), 60_000, { live: false })

type Live = TodayResponse['live_quests'][number]
const questCols: Column<Live>[] = [
  { key: 'name', label: 'Quest', wrap: true },
  { key: 'audience', label: 'Audience', filter: true },
  { key: 'closes', label: 'Window closes', sort: (r) => r.closes ?? '9999' },
  { key: 'runs_today', label: 'Runs today', align: 'right' },
  { key: 'runs_total', label: 'Runs total', align: 'right' },
]
const runCols: Column<Run>[] = [
  { key: 'started_at', label: 'Started' },
  { key: 'who', label: 'Participant', value: (r) => r.user?.name || r.user?.email || 'account removed', wrap: true },
  { key: 'quest', label: 'Quest', wrap: true },
  { key: 'status', label: 'State', filter: true },
  { key: 'took', label: 'Took', align: 'right', value: (r) => took(r), sort: (r) => seconds(r) ?? -1, hideBelow: 900 },
]
function seconds(r: Run): number | null {
  return r.started_at && r.completed_at ? (new Date(r.completed_at).getTime() - new Date(r.started_at).getTime()) / 1000 : null
}
function took(r: Run): string {
  const s = seconds(r)
  return s == null ? '' : duration(s)
}

const week = computed(() => today.data.value?.week)
const outcome = computed(() => week.value ? [
  { label: 'Completed', value: week.value.completed, tone: 'ok' as const },
  { label: 'In progress', value: week.value.in_progress, tone: 'live' as const },
  { label: 'Abandoned', value: week.value.abandoned, tone: 'muted' as const },
  { label: 'Failed', value: week.value.failed, tone: 'bad' as const },
] : [])
</script>

<template>
  <div class="page">
    <header class="page-head">
      <h1>Today</h1>
      <p v-if="today.error.value" class="inline-error">Could not refresh: {{ today.error.value }}. Showing the last good read.</p>
    </header>

    <section class="section">
      <h2>Needs attention</h2>
      <div v-if="!today.data.value" class="attention"><div class="skeleton-line" /></div>
      <div v-else class="attention">
        <RouterLink v-for="a in today.data.value.attention" :key="a.key" :to="a.href" class="attention-item" :class="`a-${a.state}`">
          <span class="n">{{ a.count }}</span><span class="what">{{ a.text }}</span><span class="go">→</span>
        </RouterLink>
        <div v-if="today.data.value.attention.length === 0" class="clear">Nothing needs attention.</div>
      </div>
    </section>

    <section class="section strip-section">
      <div class="strip">
        <div class="tile" :class="{ warn: fleet.data.value && !fleet.data.value.reachable }">
          <span class="k">Fleet</span>
          <span class="v" v-if="!fleet.data.value">…</span>
          <span class="v text" v-else-if="!fleet.data.value.reachable">metrics store unreachable</span>
          <span class="v" v-else :class="{ bad: (fleet.data.value.reporting ?? 0) < (fleet.data.value.expected ?? 0) }">
            {{ fleet.data.value.reporting ?? '?' }}/{{ fleet.data.value.expected ?? '?' }} reporting
          </span>
        </div>
        <template v-if="week">
          <div class="tile"><span class="k">Runs · {{ rangeLabel }}</span><span class="v">{{ week.started }}</span></div>
          <div class="tile"><span class="k">Completed · {{ rangeLabel }}</span><span class="v">{{ week.completed }}</span></div>
          <div class="tile"><span class="k">Uploaded · {{ rangeLabel }}</span><span class="v">{{ week.sessions }} · {{ bytes(week.bytes) }}</span></div>
          <div class="tile" :class="{ warn: week.incomplete > 0 }"><span class="k">Without sidecar · {{ rangeLabel }}</span><span class="v">{{ week.incomplete }}</span></div>
        </template>
      </div>
    </section>

    <section class="section">
      <h2>Live quests <RouterLink class="more" to="/quests">All quests →</RouterLink></h2>
      <DataTable :rows="today.data.value?.live_quests ?? []" :columns="questCols" :row-key="(r) => r.id"
                 :row-to="(r) => r.to" label="quests" :loading="today.loading.value"
                 empty="No quest is open right now. A quest becomes live when its window opens.">
        <template #cell-audience="{ row }"><State :value="row.audience" :tone="row.audience === 'operator' ? 'muted' : 'ok'" /></template>
        <template #cell-closes="{ row }"><span v-if="!row.closes" class="state state-muted">never closes</span><When v-else :at="row.closes" /></template>
      </DataTable>
    </section>

    <div class="two-col">
      <section class="section">
        <h2>Last ten runs <RouterLink class="more" to="/runs">All runs →</RouterLink></h2>
        <DataTable :rows="today.data.value?.recent ?? []" :columns="runCols" :row-key="(r) => r.id"
                   :row-to="(r) => `/runs/${r.id}`" label="runs" :loading="today.loading.value" :page-size="10"
                   empty="No run yet. A row appears when someone starts a quest.">
          <template #cell-started_at="{ row }"><When :at="row.started_at" /></template>
          <template #cell-who="{ row }">
            <RouterLink v-if="row.user" :to="`/people/${row.user.id}`" class="identity">
              <span>{{ row.user.name || row.user.email }}</span>
              <small v-if="row.user.name && !row.user.guest">{{ row.user.email }}</small>
              <small v-if="row.user.guest">guest</small>
            </RouterLink>
            <State v-else value="account removed" tone="muted" />
          </template>
          <template #cell-status="{ row }"><State :value="row.status" /><State v-if="row.quarantined" value="quarantined" /></template>
        </DataTable>
      </section>
      <section class="section">
        <h2>Run outcomes · {{ rangeLabel }}</h2>
        <Bars v-if="week" title="Runs by outcome" :items="outcome" />
      </section>
    </div>

    <section class="section" v-if="stats.data.value">
      <TimelineChart title="Runs started" :bucket="stats.data.value.timeline.bucket" :rows="stats.data.value.timeline.series"
                     :series="RUN_SERIES" unit="runs" />
    </section>

    <section class="section" v-if="today.data.value">
      <h2>Totals</h2>
      <div class="strip">
        <div class="tile"><span class="k">Accounts</span><span class="v">{{ today.data.value.counts.users }}</span></div>
        <div class="tile"><span class="k">Operators</span><span class="v">{{ today.data.value.counts.admins }}</span></div>
        <div class="tile"><span class="k">Quests</span><span class="v">{{ today.data.value.counts.quests }}</span></div>
        <div class="tile"><span class="k">Nodes</span><span class="v">{{ today.data.value.counts.devices }}</span></div>
        <div class="tile"><span class="k">Handsets</span><span class="v">{{ today.data.value.counts.handsets }}</span></div>
        <div class="tile"><span class="k">Scans</span><span class="v">{{ today.data.value.counts.scans }}</span></div>
      </div>
    </section>
  </div>
</template>
