<script setup lang="ts">
// ACCESS PASSES: what an event QR stands for. Create, edit, revoke; print the QR or the A4 poster.
// Writes go through the same code as MCP lab_access_pass_*: no delete (guests carry the pass as
// provenance) and no code change (every printed QR would die). Times are admin wall time.
import { ref } from 'vue'
import { api } from '../api'
import { usePoll } from '../poll'
import { toast } from '../toast'
import type { Result } from '../types'
import DataTable, { type Column } from '../components/DataTable.vue'
import State from '../components/State.vue'
import When from '../components/When.vue'

interface PassRow { code: string; label: string; cohort: string; state: string; valid_from: string; valid_to: string; usable_until?: string; max_accounts: number | null; guests: number; quests: string[]; note: string | null; qr_url: string; revoked_at?: string | null }
const data = usePoll(() => api.get<{ passes: PassRow[]; public_quests: string[]; timezone: string }>('/passes'), 30_000)

const cols: Column<PassRow>[] = [
  { key: 'label', label: 'Pass', wrap: true },
  { key: 'state', label: 'State', filter: true },
  { key: 'valid_from', label: 'From' },
  { key: 'valid_to', label: 'To' },
  { key: 'guests', label: 'Guests', align: 'right', value: (p) => (p.max_accounts ? `${p.guests} / ${p.max_accounts}` : String(p.guests)), sort: (p) => p.guests },
  { key: 'quests', label: 'Quests', value: (p) => (p.quests?.length ? p.quests.join(', ') : 'all public'), wrap: true, hideBelow: 1100 },
  { key: 'actions', label: '', sort: () => null },
]

const form = ref<null | { mode: 'new' | 'edit'; code?: string; label: string; cohort: string; valid_from: string; valid_to: string; max_accounts: string; note: string; prefix: string; quests: string[] }>(null)
const busy = ref(false)
const local = (iso: string) => iso.replace('T', ' ').slice(0, 16)
function startNew(): void {
  form.value = { mode: 'new', label: '', cohort: '', valid_from: '', valid_to: '', max_accounts: '', note: '', prefix: 'event', quests: [] }
}
function startEdit(p: PassRow): void {
  form.value = { mode: 'edit', code: p.code, label: p.label, cohort: p.cohort, valid_from: local(p.valid_from), valid_to: local(p.valid_to), max_accounts: p.max_accounts ? String(p.max_accounts) : '', note: p.note ?? '', prefix: '', quests: [...(p.quests ?? [])] }
}
async function save(): Promise<void> {
  if (!form.value) return
  busy.value = true
  const f = form.value
  const body = { label: f.label, cohort: f.cohort, valid_from: f.valid_from, valid_to: f.valid_to, max_accounts: f.max_accounts === '' ? (f.mode === 'edit' ? 0 : '') : Number(f.max_accounts), note: f.note, quests: f.quests, prefix: f.prefix }
  try {
    const r = await api.post<Result>(f.mode === 'new' ? '/passes' : `/passes/${f.code}`, body)
    toast(r.level, r.message)
    form.value = null
    await data.refresh()
  } catch (e) { toast('warning', e instanceof Error ? e.message : String(e)) } finally { busy.value = false }
}
async function revoke(p: PassRow, on: boolean): Promise<void> {
  if (on && !window.confirm(`Revoke "${p.label}"? Every guest of it is refused at once.`)) return
  try {
    const r = await api.post<Result>(`/passes/${p.code}`, { revoke: on })
    toast(r.level, on ? 'Pass revoked.' : 'Revocation lifted.')
    await data.refresh()
  } catch (e) { toast('warning', e instanceof Error ? e.message : String(e)) }
}
</script>

<template>
  <div class="page">
    <header class="page-head person-head">
      <div>
        <h1>Access passes</h1>
        <p class="lede">A pass is what an event QR stands for. A visitor scans it in the app, confirms 16+ and the consent, and gets an anonymous guest account that works while the pass is open (plus 6 h for uploads). Guests are on People → Guests; live numbers are on Event day.</p>
      </div>
      <div class="head-actions"><button class="btn primary small" type="button" @click="startNew">New pass</button></div>
    </header>

    <form v-if="form" class="panel" @submit.prevent="save">
      <h3>{{ form.mode === 'new' ? 'New pass' : `Edit ${form.label}` }}</h3>
      <div class="form-grid">
        <label class="field"><span>Label (shown to visitors)</span><input v-model="form.label" required maxlength="120" placeholder="FIIT Open Day 2026" /></label>
        <label class="field"><span>Cohort (copied onto guests)</span><input v-model="form.cohort" required maxlength="16" pattern="[a-z0-9-]+" placeholder="dod-2026" /></label>
        <label class="field"><span>Valid from ({{ data.data.value?.timezone }})</span><input v-model="form.valid_from" required type="datetime-local" /></label>
        <label class="field"><span>Valid to, exclusive</span><input v-model="form.valid_to" required type="datetime-local" /></label>
        <label class="field"><span>Max guests (empty = no cap)</span><input v-model="form.max_accounts" type="number" min="1" /></label>
        <label v-if="form.mode === 'new'" class="field"><span>Code prefix</span><input v-model="form.prefix" maxlength="20" pattern="[a-z0-9-]*" /></label>
        <label class="field wide"><span>Quests for guests (none ticked = every public quest)</span>
          <span class="checks"><label v-for="q in data.data.value?.public_quests ?? []" :key="q" class="check"><input v-model="form.quests" type="checkbox" :value="q" /> {{ q }}</label></span>
        </label>
        <label class="field wide"><span>Note (never shown to visitors)</span><textarea v-model="form.note" rows="2" /></label>
      </div>
      <div class="actions"><button class="btn primary" type="submit" :disabled="busy">Save</button><button class="btn ghost" type="button" @click="form = null">Cancel</button></div>
    </form>

    <DataTable :rows="data.data.value?.passes ?? []" :columns="cols" :row-key="(p) => p.code" label="passes" :loading="data.loading.value"
               :initial-sort="{ key: 'valid_from', dir: 'desc' }" empty="No pass yet. Create one before an event, then print its QR.">
      <template #cell-label="{ row }"><span class="identity"><span>{{ row.label }}</span><small><code>{{ row.code }}</code> · cohort {{ row.cohort }}</small></span></template>
      <template #cell-state="{ row }"><State :value="row.state" :tone="row.state === 'open' ? 'live' : undefined" /></template>
      <template #cell-valid_from="{ row }"><When :at="row.valid_from" /></template>
      <template #cell-valid_to="{ row }"><When :at="row.valid_to" /></template>
      <template #cell-actions="{ row }">
        <span class="row-actions">
          <a class="btn small" :href="`/admin/print/passes/${row.code}/qr`" target="_blank">QR</a>
          <a class="btn small" :href="`/admin/print/passes/${row.code}/poster`" target="_blank">Poster</a>
          <button class="btn small" type="button" @click="startEdit(row)">Edit</button>
          <button v-if="row.state !== 'revoked'" class="btn small" type="button" @click="revoke(row, true)">Revoke</button>
          <button v-else class="btn small" type="button" @click="revoke(row, false)">Lift</button>
        </span>
      </template>
    </DataTable>
  </div>
</template>
