<script setup lang="ts">
// DEVICES: every phone that ran the app (one row per installation; a reinstall is a new row)
// and every fleet node. Run counts follow the selected range; "last seen" is all time.
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '../api'
import { usePoll } from '../poll'
import { toast } from '../toast'
import type { Result, StatsResponse } from '../types'
import DataTable, { type Column } from '../components/DataTable.vue'
import State from '../components/State.vue'
import When from '../components/When.vue'
import Bars from '../components/Bars.vue'
import { rangeLabel } from '../range'

interface Phone { id: string; name: string; label: string | null; platform: string; machine: string | null; manufacturer: string | null; model: string | null; os: string | null; app: string | null; build: string | null; first_seen: string; last_seen: string; runs_total: number; runs_in_range: number; completed_in_range: number; people_in_range: number }
interface Node { id: string; slug: string; label: string; location: string | null; site_ref: string | null; public_blurb: string | null; radio_mac: string | null; active: boolean; commissioned_at: string | null; runs_in_range: number; completed_in_range: number; last_run: string | null; metrics: Record<string, unknown> | null }

const route = useRoute()
const router = useRouter()
const tab = computed(() => (route.query.tab === 'nodes' ? 'nodes' : 'phones'))
function setTab(t: string): void { router.replace({ query: { ...route.query, tab: t === 'phones' ? undefined : t } }) }

const phones = usePoll(() => api.ranged<{ rows: Phone[] }>('/devices/phones'), 60_000)
const nodes = usePoll(() => api.ranged<{ rows: Node[]; fleet: { reachable: boolean; read_at: number | string | null } }>('/devices/nodes'), 60_000, { live: false })
const stats = usePoll(() => api.ranged<StatsResponse>('/stats'), 120_000, { live: false })

const byPlatform = computed(() => {
  const rows = phones.data.value?.rows ?? []
  const active = rows.filter((p) => p.runs_in_range > 0)
  const count = (pl: string) => active.filter((p) => p.platform === pl).length
  return [{ label: 'iOS', value: count('ios'), tone: 'ok' as const }, { label: 'Android', value: count('android'), tone: 'live' as const }]
})
const topModels = computed(() => (stats.data.value?.phones_by_model ?? []).slice(0, 8).map((m) => ({ label: m.model, value: m.phones, tone: 'muted' as const })))

const phoneCols: Column<Phone>[] = [
  { key: 'name', label: 'Phone', wrap: true },
  { key: 'platform', label: 'Platform', filter: true },
  { key: 'model', label: 'Model', value: (p) => [p.manufacturer, p.model].filter(Boolean).join(' ') || p.machine || '', filter: true, hideBelow: 900 },
  { key: 'os', label: 'OS', filter: true, hideBelow: 1100 },
  { key: 'app', label: 'App', value: (p) => [p.app, p.build].filter(Boolean).join(' build '), filter: true, hideBelow: 1100 },
  { key: 'runs_in_range', label: 'Runs (range)', align: 'right' },
  { key: 'people_in_range', label: 'People (range)', align: 'right', hideBelow: 1300 },
  { key: 'runs_total', label: 'Runs (all)', align: 'right', hideBelow: 900 },
  { key: 'last_seen', label: 'Last seen' },
]
const nodeCols: Column<Node>[] = [
  { key: 'slug', label: 'Node' },
  { key: 'label', label: 'Label', wrap: true },
  { key: 'location', label: 'Location', wrap: true, hideBelow: 900 },
  { key: 'active', label: 'Service', value: (n) => (n.active ? 'in service' : 'retired'), filter: true },
  { key: 'runs_in_range', label: 'Runs heard (range)', align: 'right' },
  { key: 'last_run', label: 'Last run' },
  { key: 'radio_mac', label: 'Radio MAC', hideBelow: 1300 },
  { key: 'edit', label: '', sort: () => null },
]

// Node editor: a new node, or the one being edited.
const editing = ref<Partial<Node> | null>(null)
const busy = ref(false)
function edit(n: Node | null): void {
  editing.value = n ? { ...n, commissioned_at: n.commissioned_at?.slice(0, 10) ?? '' } : { slug: '', label: '', active: true, location: '', site_ref: '', public_blurb: '', radio_mac: '', commissioned_at: '' }
}
async function save(): Promise<void> {
  if (!editing.value) return
  busy.value = true
  try {
    const e = editing.value
    const r = await api.post<Result>(e.id ? `/devices/nodes/${e.id}` : '/devices/nodes', e)
    toast(r.level, r.message)
    editing.value = null
    await nodes.refresh()
  } catch (err) { toast('warning', err instanceof Error ? err.message : String(err)) } finally { busy.value = false }
}
</script>

<template>
  <div class="page">
    <header class="page-head">
      <h1>Devices</h1>
      <p class="lede">Phones are app installations (a reinstall is a new row, never merged). Nodes are the fleet's Pi 5 + AX210 boxes. Run counts follow the range ({{ rangeLabel }}).</p>
    </header>
    <nav class="tabs" aria-label="Device kinds">
      <button type="button" class="tab" :class="{ on: tab === 'phones' }" @click="setTab('phones')">Phones <span class="count">{{ phones.data.value?.rows.length ?? '…' }}</span></button>
      <button type="button" class="tab" :class="{ on: tab === 'nodes' }" @click="setTab('nodes')">Nodes <span class="count">{{ nodes.data.value?.rows.length ?? '…' }}</span></button>
    </nav>

    <template v-if="tab === 'phones'">
      <div class="two-col even">
        <Bars title="Phones with a run in the range, by platform" :items="byPlatform" />
        <Bars v-if="topModels.length" title="Phones by model (range), top 8" :items="topModels" />
      </div>
      <p class="ui-note">How to read: each bar counts distinct installations that started at least one run in the range; the number is exact.</p>
      <section class="section">
        <DataTable :rows="phones.data.value?.rows ?? []" :columns="phoneCols" :row-key="(p) => p.id" :row-to="(p) => `/handsets/${p.id}`"
                   label="phones" :loading="phones.loading.value" :page-size="50" :initial-sort="{ key: 'last_seen', dir: 'desc' }"
                   empty="No phone has reported itself yet.">
          <template #cell-name="{ row }"><span class="identity"><span>{{ row.name }}</span><small v-if="row.label">{{ [row.manufacturer, row.model].filter(Boolean).join(' ') }}</small></span></template>
          <template #cell-last_seen="{ row }"><When :at="row.last_seen" rel /></template>
        </DataTable>
      </section>
    </template>

    <template v-else>
      <p v-if="nodes.data.value && !nodes.data.value.fleet.reachable" class="banner">The metrics store is unreachable, so capture state is unknown here. The register below is unaffected.</p>
      <p><button class="btn primary small" type="button" @click="edit(null)">Add node</button></p>
      <form v-if="editing" class="panel node-form" @submit.prevent="save">
        <h3>{{ editing.id ? `Edit ${editing.slug}` : 'New node' }}</h3>
        <div class="form-grid">
          <label class="field"><span>Slug</span><input v-model="editing.slug" required pattern="[a-z0-9-]+" maxlength="32" :disabled="!!editing.id" /></label>
          <label class="field"><span>Label</span><input v-model="editing.label" required maxlength="255" /></label>
          <label class="field"><span>Location</span><input v-model="editing.location" /></label>
          <label class="field"><span>Site ref</span><input v-model="editing.site_ref" maxlength="255" /></label>
          <label class="field"><span>Radio MAC</span><input v-model="editing.radio_mac" maxlength="17" /></label>
          <label class="field"><span>Commissioned</span><input v-model="editing.commissioned_at" type="date" /></label>
          <label class="field wide"><span>Public blurb</span><textarea v-model="editing.public_blurb" rows="2" /></label>
          <label class="check"><input v-model="editing.active" type="checkbox" /> In service</label>
        </div>
        <div class="actions"><button class="btn primary" type="submit" :disabled="busy">Save</button><button class="btn ghost" type="button" @click="editing = null">Cancel</button></div>
      </form>
      <DataTable :rows="nodes.data.value?.rows ?? []" :columns="nodeCols" :row-key="(n) => n.id" label="nodes" :loading="nodes.loading.value"
                 :initial-sort="{ key: 'slug', dir: 'asc' }" empty="No node registered.">
        <template #cell-slug="{ row }"><code>{{ row.slug }}</code></template>
        <template #cell-active="{ row }"><State :value="row.active ? 'in service' : 'retired'" :tone="row.active ? 'ok' : 'muted'" /></template>
        <template #cell-last_run="{ row }"><When :at="row.last_run" rel /></template>
        <template #cell-radio_mac="{ row }"><code>{{ row.radio_mac ?? '—' }}</code></template>
        <template #cell-edit="{ row }"><button class="btn small" type="button" @click="edit(row)">Edit</button></template>
      </DataTable>
      <p class="ui-note">A node is never deleted: runs name it. Retire it instead. Capture state per node is on Lab → Fleet.</p>
    </template>
  </div>
</template>
