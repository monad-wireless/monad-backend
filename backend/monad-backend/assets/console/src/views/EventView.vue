<script setup lang="ts">
// EVENT DAY: one access pass as an event. Guests who joined, what they ran and how it ended,
// who is mid-step right now, and what went wrong. Refreshes every 10 s while visible.
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, auth } from '../api'
import { usePoll } from '../poll'
import { duration, time } from '../format'
import type { EventResponse } from '../types'
import DataTable, { type Column } from '../components/DataTable.vue'
import State from '../components/State.vue'
import When from '../components/When.vue'

const route = useRoute()
const router = useRouter()
const passId = computed(() => String(route.query.pass ?? ''))
const ev = usePoll(() => api.get<EventResponse>(`/event${passId.value ? `?pass=${passId.value}` : ''}`), 10_000)
const sel = computed(() => ev.data.value?.selected ?? null)
const d = computed(() => ev.data.value?.detail ?? null)

function choose(id: string): void {
  void router.replace({ query: { pass: id } }).then(() => ev.refresh())
}

const capLeft = computed(() => sel.value?.max_accounts != null ? Math.max(0, sel.value.max_accounts - sel.value.guests) : null)
const liveNow = computed(() => d.value?.live.filter((l) => !l.stale).length ?? 0)
const peak = computed(() => Math.max(1, ...(d.value?.timeline ?? []).map((t) => t.started)))

type ByQuest = NonNullable<EventResponse['detail']>['by_quest'][number]
const questCols: Column<ByQuest>[] = [
  { key: 'quest', label: 'Quest', wrap: true },
  { key: 'started', label: 'Started', align: 'right' },
  { key: 'completed', label: 'Completed', align: 'right' },
  { key: 'rate', label: 'Completion', align: 'right', value: (r) => (r.started ? `${Math.round((r.completed / r.started) * 100)} %` : '—'), sort: (r) => (r.started ? r.completed / r.started : -1) },
  { key: 'in_progress', label: 'In progress', align: 'right' },
  { key: 'failed', label: 'Failed', align: 'right' },
  { key: 'abandoned', label: 'Abandoned', align: 'right' },
  { key: 'median', label: 'Median time', align: 'right', value: (r) => duration(r.median_seconds), sort: (r) => r.median_seconds ?? -1 },
]
type Live = NonNullable<EventResponse['detail']>['live'][number]
const liveCols: Column<Live>[] = [
  { key: 'guest', label: 'Guest', wrap: true },
  { key: 'quest', label: 'Quest' },
  { key: 'engine', label: 'Mechanic', hideBelow: 900 },
  { key: 'opened_at', label: 'Opened' },
  { key: 'idle', label: 'Last sync', align: 'right', value: (r) => duration(r.idle_seconds), sort: (r) => r.idle_seconds },
  { key: 'events', label: 'Events', align: 'right', hideBelow: 900 },
  { key: 'state', label: 'State', value: (r) => (r.stale ? 'stale' : 'live') },
]
type Recent = NonNullable<EventResponse['detail']>['recent'][number]
const recentCols: Column<Recent>[] = [
  { key: 'started_at', label: 'Started' },
  { key: 'guest', label: 'Guest', wrap: true },
  { key: 'quest', label: 'Quest', filter: true },
  { key: 'handset', label: 'Handset', hideBelow: 1100 },
  { key: 'status', label: 'State', filter: true },
  { key: 'completed_at', label: 'Completed', hideBelow: 900 },
]
</script>

<template>
  <div class="page">
    <header class="page-head">
      <h1>Event day</h1>
      <p class="lede">An event is an access pass. Its guests, their runs and the live steps in progress, refreshed every 10 s.</p>
    </header>

    <div v-if="ev.data.value && ev.data.value.passes.length === 0" class="banner">
      No access pass exists yet. Create one on the <a :href="auth.session?.links.passes">Access passes</a> page, then print its QR.
    </div>

    <div v-if="ev.data.value && ev.data.value.passes.length > 0" class="pass-picker" role="group" aria-label="Pass">
      <button v-for="p in ev.data.value.passes" :key="p.id" type="button" class="pass" :class="{ on: sel?.id === p.id }" @click="choose(p.id)">
        <span class="label">{{ p.label }}</span>
        <State :value="p.state" :tone="p.state === 'open' ? 'live' : undefined" />
        <span class="muted">{{ p.guests }} guests · {{ p.runs }} runs</span>
      </button>
    </div>

    <template v-if="sel && d">
      <div class="strip">
        <div class="tile"><span class="k">Window</span><span class="v small"><When :at="sel.valid_from" /> → <When :at="sel.valid_to" /></span></div>
        <div class="tile"><span class="k">Guests joined</span><span class="v">{{ sel.guests }}<small v-if="sel.max_accounts"> / {{ sel.max_accounts }}</small></span></div>
        <div class="tile" :class="{ warn: capLeft !== null && capLeft <= 5 }" v-if="capLeft !== null"><span class="k">Places left</span><span class="v">{{ capLeft }}</span></div>
        <div class="tile"><span class="k">Runs</span><span class="v">{{ sel.runs }}</span></div>
        <div class="tile"><span class="k">Completed</span><span class="v">{{ sel.completed }}</span></div>
        <div class="tile live-tile"><span class="k">In a live step now</span><span class="v">{{ liveNow }}</span></div>
      </div>
      <p class="ui-note">Pass code <code>{{ sel.code }}</code>, cohort {{ sel.cohort }}.
        Quests for guests: {{ sel.quests.length ? sel.quests.join(', ') : 'every public quest' }}.</p>

      <section class="section" v-if="d.problems.length">
        <h2>Problems</h2>
        <div class="attention">
          <div v-for="p in d.problems" :key="p.text" class="attention-item static" :class="`a-${p.state}`"><span class="what">{{ p.text }}</span></div>
        </div>
      </section>

      <section class="section">
        <h2>Live steps <small class="muted">a run that has not synced for {{ (ev.data.value?.live_window_seconds ?? 600) / 60 }} min is stale</small></h2>
        <DataTable :rows="d.live" :columns="liveCols" :row-key="(r) => r.run_id" :row-to="(r) => `/runs/${r.enrollment_id}`"
                   label="live runs" :initial-sort="{ key: 'idle', dir: 'asc' }" empty="Nobody is in a live step right now.">
          <template #cell-opened_at="{ row }"><When :at="row.opened_at" rel /></template>
          <template #cell-state="{ row }"><State :value="row.stale ? 'stale' : 'live'" /></template>
        </DataTable>
      </section>

      <div>
        <section class="section">
          <h2>By quest</h2>
          <DataTable :rows="d.by_quest" :columns="questCols" :row-key="(r) => r.quest_id" label="quests" empty="No guest has started a quest yet." />
        </section>
        <section class="section">
          <h2>Runs per hour</h2>
          <figure class="bars hours" v-if="d.timeline.length">
            <figcaption>Started (bar) and completed (inner bar), by hour</figcaption>
            <div v-for="t in d.timeline" :key="t.hour" class="bar-row">
              <span class="bar-label">{{ time(t.hour) }}</span>
              <span class="bar-track">
                <span class="bar-fill fill-muted" :style="{ width: `${(t.started / peak) * 100}%` }" />
                <span class="bar-fill fill-ok inner" :style="{ width: `${(t.completed / peak) * 100}%` }" />
              </span>
              <span class="bar-value">{{ t.completed }}/{{ t.started }}</span>
            </div>
          </figure>
          <p v-else class="muted">No run yet.</p>
        </section>
      </div>

      <section class="section">
        <h2>Guest runs</h2>
        <DataTable :rows="d.recent" :columns="recentCols" :row-key="(r) => r.id" :row-to="(r) => `/runs/${r.id}`"
                   label="runs" :initial-sort="{ key: 'started_at', dir: 'desc' }" empty="No guest run yet.">
          <template #cell-started_at="{ row }"><When :at="row.started_at" /></template>
          <template #cell-guest="{ row }"><RouterLink :to="`/people/${row.user_id}`">{{ row.guest }}</RouterLink></template>
          <template #cell-status="{ row }"><State :value="row.status" /><State v-if="row.quarantined" value="quarantined" /></template>
          <template #cell-completed_at="{ row }"><When :at="row.completed_at" /></template>
        </DataTable>
      </section>
    </template>
  </div>
</template>
