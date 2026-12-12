<script setup lang="ts">
// One person: access, results, quests, runs, activity, recordings, phones. Rows open the console
// run, recording and handset pages, where run state and study membership are set.
import { computed, ref } from 'vue'
import { useRoute } from 'vue-router'
import { api } from '../api'
import { usePoll } from '../poll'
import { toast } from '../toast'
import type { Credentials, PersonResponse, Result, Run } from '../types'
import DataTable, { type Column } from '../components/DataTable.vue'
import State from '../components/State.vue'
import When from '../components/When.vue'
import InvitationDialog from '../components/InvitationDialog.vue'
import AccountEditor from '../components/AccountEditor.vue'

const route = useRoute()
const id = computed(() => String(route.params.id))
const person = usePoll(() => api.get<PersonResponse>(`/people/${id.value}`), 30_000)
const tab = ref<'runs' | 'quests' | 'activity' | 'recordings' | 'phones'>('runs')
const busy = ref(false)
const creds = ref<Credentials | null>(null)
const editing = ref(false)

async function setAccess(status: string): Promise<void> {
  busy.value = true
  try {
    const r = await api.post<Result>(`/people/${id.value}/access`, { status })
    toast(r.level, r.message)
    await person.refresh()
  } catch (e) { toast('warning', e instanceof Error ? e.message : String(e)) } finally { busy.value = false }
}

async function resetPassword(): Promise<void> {
  if (!window.confirm('Set a new password? The old one stops working at once.')) return
  busy.value = true
  try { creds.value = await api.post<Credentials>(`/people/${id.value}/password`) }
  catch (e) { toast('warning', e instanceof Error ? e.message : String(e)) } finally { busy.value = false }
}

const runCols: Column<Run>[] = [
  { key: 'started_at', label: 'Started' },
  { key: 'quest', label: 'Quest', filter: true, wrap: true },
  { key: 'node', label: 'Node', hideBelow: 1100 },
  { key: 'handset', label: 'Handset', hideBelow: 900 },
  { key: 'status', label: 'State', filter: true },
  { key: 'points', label: 'Points', align: 'right' },
  { key: 'completed_at', label: 'Completed', hideBelow: 900 },
]
type Q = PersonResponse['quests'][number]
const questCols: Column<Q>[] = [
  { key: 'name', label: 'Quest', wrap: true },
  { key: 'runs', label: 'Runs', align: 'right' },
  { key: 'completed', label: 'Completed', align: 'right' },
  { key: 'open', label: 'Open', align: 'right' },
  { key: 'ended', label: 'Ended otherwise', align: 'right' },
  { key: 'points', label: 'Points', align: 'right' },
  { key: 'last', label: 'Last run' },
]
type A = PersonResponse['activity'][number]
const activityCols: Column<A>[] = [
  { key: 'at', label: 'When' },
  { key: 'what', label: 'What', filter: true },
  { key: 'detail', label: 'Detail', wrap: true },
]
type S = PersonResponse['sessions'][number]
const sessionCols: Column<S>[] = [
  { key: 'first_at', label: 'First upload' },
  { key: 'short', label: 'Session' },
  { key: 'complete', label: 'Sidecar', value: (r) => (r.complete ? 'complete' : 'missing') },
]
type H = PersonResponse['handsets'][number]
const handsetCols: Column<H>[] = [
  { key: 'name', label: 'Handset' },
  { key: 'platform', label: 'Platform' },
  { key: 'last_seen', label: 'Last seen' },
]
const u = computed(() => person.data.value?.user)
</script>

<template>
  <div class="page">
    <RouterLink to="/people" class="crumb">← People</RouterLink>
    <div v-if="person.error.value && !person.data.value" class="banner bad">{{ person.error.value }}</div>
    <template v-if="person.data.value && u">
      <header class="page-head person-head">
        <div>
          <h1>{{ u.name || u.email }}</h1>
          <p class="lede">
            <span v-if="u.name">{{ u.email }} · </span>
            <State :value="u.status" />
            <State v-if="u.guest" value="guest" tone="muted" />
            <State v-if="u.operator" value="operator" tone="muted" />
            <span v-if="u.cohort"> · cohort {{ u.cohort }}</span>
            <span v-if="u.pass"> · pass “{{ u.pass }}”</span>
            · since <When :at="u.created_at" />
          </p>
        </div>
        <div class="head-actions">
          <template v-if="!u.self">
            <button v-for="s in person.data.value.access_statuses.filter((s) => s !== u!.status)" :key="s" type="button"
                    class="btn small" :class="{ primary: s === 'active' }" :disabled="busy" @click="setAccess(s)">
              {{ s === 'active' ? 'Approve' : s === 'pending' ? 'Hold' : 'Switch off' }}
            </button>
            <button v-if="!u.guest" type="button" class="btn small" :disabled="busy" @click="resetPassword">New password + invitation</button>
          </template>
          <button type="button" class="btn small" @click="editing = !editing">Edit account</button>
        </div>
      </header>

      <AccountEditor v-if="editing" :id="u.id" :email="u.email" :name="u.name" :status="u.status" :operator="u.operator" :self="u.self"
                     @changed="person.refresh()" @close="editing = false" />

      <div class="strip">
        <div class="tile"><span class="k">Runs</span><span class="v">{{ person.data.value.runs.length }}</span></div>
        <div class="tile"><span class="k">Completed</span><span class="v">{{ person.data.value.runs.filter((r) => r.status === 'completed').length }}</span></div>
        <div class="tile"><span class="k">Points</span><span class="v">{{ person.data.value.runs.reduce((a, r) => a + (r.status === 'completed' ? (r.points ?? 0) : 0), 0) }}</span></div>
        <div class="tile"><span class="k">Recordings</span><span class="v">{{ person.data.value.sessions.length }}</span></div>
        <div class="tile"><span class="k">Phones</span><span class="v">{{ person.data.value.handsets.length }}</span></div>
      </div>

      <section v-if="person.data.value.signup" class="section note-block">
        <strong>Signup</strong>: {{ person.data.value.signup.platform }}, availability {{ person.data.value.signup.availability }},
        status <State :value="person.data.value.signup.status" />, signed up <When :at="person.data.value.signup.created_at" />.
        <span v-if="person.data.value.signup.notes"> Notes: {{ person.data.value.signup.notes }}</span>
      </section>

      <nav class="tabs" aria-label="Sections">
        <button type="button" class="tab" :class="{ on: tab === 'runs' }" @click="tab = 'runs'">Runs <span class="count">{{ person.data.value.runs.length }}</span></button>
        <button type="button" class="tab" :class="{ on: tab === 'quests' }" @click="tab = 'quests'">Quests <span class="count">{{ person.data.value.quests.length }}</span></button>
        <button type="button" class="tab" :class="{ on: tab === 'activity' }" @click="tab = 'activity'">Activity <span class="count">{{ person.data.value.activity.length }}</span></button>
        <button type="button" class="tab" :class="{ on: tab === 'recordings' }" @click="tab = 'recordings'">Recordings <span class="count">{{ person.data.value.sessions.length }}</span></button>
        <button type="button" class="tab" :class="{ on: tab === 'phones' }" @click="tab = 'phones'">Phones <span class="count">{{ person.data.value.handsets.length }}</span></button>
      </nav>

      <DataTable v-if="tab === 'runs'" :rows="person.data.value.runs" :columns="runCols" :row-key="(r) => r.id" :row-to="(r) => `/runs/${r.id}`"
                 label="runs" :initial-sort="{ key: 'started_at', dir: 'desc' }" empty="No run yet.">
        <template #cell-started_at="{ row }"><When :at="row.started_at" /></template>
        <template #cell-status="{ row }"><State :value="row.status" /><State v-if="row.quarantined" value="quarantined" /></template>
        <template #cell-completed_at="{ row }"><When :at="row.completed_at" /></template>
      </DataTable>
      <DataTable v-else-if="tab === 'quests'" :rows="person.data.value.quests" :columns="questCols" :row-key="(r) => r.quest_id ?? r.name" label="quests">
        <template #cell-last="{ row }"><When :at="row.last" /></template>
      </DataTable>
      <DataTable v-else-if="tab === 'activity'" :rows="person.data.value.activity" :columns="activityCols" :row-key="(r) => r.at + r.what + r.detail"
                 :row-to="(r) => r.to" label="events" :page-size="50" :initial-sort="{ key: 'at', dir: 'desc' }">
        <template #cell-at="{ row }"><When :at="row.at" seconds /></template>
      </DataTable>
      <DataTable v-else-if="tab === 'recordings'" :rows="person.data.value.sessions" :columns="sessionCols" :row-key="(r) => r.id" :row-to="(r) => `/recordings/${encodeURIComponent(r.id)}`" label="recordings">
        <template #cell-first_at="{ row }"><When :at="row.first_at" /></template>
        <template #cell-short="{ row }"><code>{{ row.short }}</code></template>
        <template #cell-complete="{ row }"><State :value="row.complete ? 'complete' : 'no sidecar'" :tone="row.complete ? 'ok' : 'warn'" /></template>
      </DataTable>
      <DataTable v-else :rows="person.data.value.handsets" :columns="handsetCols" :row-key="(r) => r.id" :row-to="(r) => `/handsets/${r.id}`" label="phones">
        <template #cell-last_seen="{ row }"><When :at="row.last_seen" /></template>
      </DataTable>
      <p class="ui-note">Sign-ins are not recorded. Run state and quarantine are set on the run page.</p>
    </template>
    <div v-else-if="!person.error.value" class="skeleton-block" />
    <InvitationDialog v-if="creds" :creds="creds" @close="creds = null" />
  </div>
</template>
