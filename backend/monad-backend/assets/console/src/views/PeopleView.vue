<script setup lang="ts">
// PEOPLE: one list over accounts and signups. The tab is in the URL (?stage=), so Today's
// "signups waiting" link and the palette land on the same filtered view.
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, ApiError } from '../api'
import { usePoll } from '../poll'
import { toast } from '../toast'
import type { Credentials, PeopleResponse, PeopleRow, Result } from '../types'
import DataTable, { type Column } from '../components/DataTable.vue'
import State from '../components/State.vue'
import When from '../components/When.vue'
import InvitationDialog from '../components/InvitationDialog.vue'

const route = useRoute()
const router = useRouter()
const people = usePoll(() => api.get<PeopleResponse>('/people'), 30_000)

const stage = computed(() => {
  const s = String(route.query.stage ?? '')
  const counts = people.data.value?.counts
  if (s === 'all' || (people.data.value && s in people.data.value.stages)) return s
  return counts && counts.awaiting > 0 ? 'awaiting' : 'all'
})
const rows = computed(() => {
  const all = people.data.value?.rows ?? []
  return stage.value === 'all' ? all : all.filter((r) => r.stage === stage.value)
})
function setStage(s: string): void { router.replace({ query: { ...route.query, stage: s } }) }

const busy = ref<string | null>(null)
const creds = ref<Credentials | null>(null)

async function createAccount(r: PeopleRow): Promise<void> {
  if (!r.signup) return
  busy.value = r.key
  try {
    creds.value = await api.post<Credentials>(`/people/signups/${r.signup.id}/account`)
    await people.refresh()
  } catch (e) {
    toast(e instanceof ApiError && e.status === 409 ? 'warning' : 'danger', e instanceof Error ? e.message : String(e))
  } finally { busy.value = null }
}

async function setAccess(r: PeopleRow, status: 'active' | 'pending' | 'inactive'): Promise<void> {
  if (!r.user) return
  busy.value = r.key
  try {
    const res = await api.post<Result>(`/people/${r.user.id}/access`, { status })
    toast(res.level, res.message)
    await people.refresh()
  } catch (e) {
    toast('warning', e instanceof Error ? e.message : String(e))
  } finally { busy.value = null }
}

// Signup actions: decline (the applicant is told nothing), notes, withdraw (scrubs e-mail, name
// and notes in place; the dates stay).
async function signup(r: PeopleRow, action: 'decline' | 'withdraw' | 'notes'): Promise<void> {
  if (!r.signup) return
  let body: Record<string, string> = {}
  if (action === 'notes') {
    const notes = window.prompt(`Notes for ${r.signup.email}`, r.signup.notes ?? '')
    if (notes === null) return
    body = { notes }
  } else if (!window.confirm(action === 'decline' ? `Decline ${r.signup.email}? They are told nothing.` : `Withdraw ${r.signup.email}? E-mail, name and notes are scrubbed; this cannot be undone.`)) return
  try {
    const res = await api.post<Result>(`/signups/${r.signup.id}/${action}`, body)
    toast(res.level, res.message)
    await people.refresh()
  } catch (e) { toast('warning', e instanceof Error ? e.message : String(e)) }
}

const who = (r: PeopleRow) => r.user?.name || r.signup?.name || r.user?.email || r.signup?.email || '—'
const email = (r: PeopleRow) => r.user?.email ?? r.signup?.email ?? ''
const cols: Column<PeopleRow>[] = [
  { key: 'who', label: 'Person', value: who, wrap: true },
  { key: 'stage', label: 'Stage', value: (r) => people.data.value?.stages[r.stage] ?? r.stage },
  { key: 'platform', label: 'Platform', value: (r) => r.signup?.platform ?? '', filter: true, hideBelow: 900 },
  { key: 'runs', label: 'Runs', align: 'right', value: (r) => r.runs ? `${r.runs.completed ?? 0} / ${r.runs.started ?? 0}` : '', sort: (r) => r.runs?.started ?? -1 },
  { key: 'points', label: 'Points', align: 'right', value: (r) => r.runs?.points ?? '', sort: (r) => r.runs?.points ?? -1, hideBelow: 1100 },
  { key: 'last_at', label: 'Last run activity', sort: (r) => r.last_at ?? '', hideBelow: 900 },
  { key: 'since', label: 'Since', sort: (r) => r.since ?? '' },
  { key: 'actions', label: '', sort: () => null },
]
</script>

<template>
  <div class="page">
    <header class="page-head">
      <h1>People</h1>
      <p class="lede">Accounts and beta signups in one list. <strong>Create account</strong> makes an active account and shows the invitation once.
        <a class="more" href="/admin/print/signups.csv">Download signups (CSV)</a></p>
    </header>

    <nav class="tabs" aria-label="Stages" v-if="people.data.value">
      <button v-for="(label, key) in people.data.value.stages" :key="key" type="button" class="tab"
              :class="{ on: stage === key }" :aria-pressed="stage === key" @click="setStage(String(key))">
        {{ label }} <span class="count">{{ people.data.value.counts[key] }}</span>
      </button>
      <button type="button" class="tab" :class="{ on: stage === 'all' }" @click="setStage('all')">All <span class="count">{{ people.data.value.rows.length }}</span></button>
    </nav>

    <DataTable :rows="rows" :columns="cols" :row-key="(r) => r.key" label="people" :loading="people.loading.value"
               :row-to="(r) => r.user ? `/people/${r.user.id}` : null"
               :search-text="(r) => `${who(r)} ${email(r)} ${r.signup?.notes ?? ''}`"
               :query="String(route.query.q ?? '')"
               :initial-sort="{ key: 'since', dir: 'desc' }"
               :empty="stage === 'awaiting' ? 'Nobody is waiting for an account.' : 'Nobody in this stage.'">
      <template #cell-who="{ row }">
        <span class="identity">
          <span>{{ who(row) }}</span>
          <small v-if="email(row) && who(row) !== email(row)">{{ email(row) }}</small>
          <small v-if="row.user?.guest">guest</small>
        </span>
      </template>
      <template #cell-stage="{ row }">
        <State :value="row.stage === 'awaiting' ? 'needs account' : row.stage === 'pending' ? 'pending' : (row.signup && !row.user ? row.signup.status : row.stage)"
               :tone="row.stage === 'awaiting' || row.stage === 'pending' ? 'warn' : row.stage === 'closed' ? 'muted' : 'ok'" />
      </template>
      <template #cell-last_at="{ row }"><When :at="row.last_at" rel /></template>
      <template #cell-since="{ row }"><When :at="row.since" /></template>
      <template #cell-actions="{ row }">
        <span class="row-actions">
          <button v-if="row.stage === 'awaiting'" class="btn primary small" type="button" :disabled="busy === row.key" @click="createAccount(row)">
            {{ busy === row.key ? 'Creating…' : 'Create account' }}
          </button>
          <template v-if="row.signup && !row.user && row.signup.status !== 'withdrawn'">
            <button v-if="row.signup.status === 'new' || row.signup.status === 'invited'" class="btn small" type="button" @click="signup(row, 'decline')">Decline</button>
            <button class="btn small" type="button" @click="signup(row, 'notes')">Notes</button>
            <button class="btn ghost small" type="button" @click="signup(row, 'withdraw')">Withdraw</button>
          </template>
          <template v-if="row.stage === 'pending'">
            <button class="btn primary small" type="button" :disabled="busy === row.key" @click="setAccess(row, 'active')">Approve</button>
            <button class="btn small" type="button" :disabled="busy === row.key" @click="setAccess(row, 'inactive')">Switch off</button>
          </template>
        </span>
      </template>
    </DataTable>

    <InvitationDialog v-if="creds" :creds="creds" @close="creds = null" />
  </div>
</template>
