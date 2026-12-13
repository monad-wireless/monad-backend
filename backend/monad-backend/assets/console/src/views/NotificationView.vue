<script setup lang="ts">
// ONE NOTIFICATION: what was composed, and every delivery with its push outcome and read mark.
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '../api'
import { usePoll } from '../poll'
import { toast } from '../toast'
import type { Result } from '../types'
import DataTable, { type Column } from '../components/DataTable.vue'
import State from '../components/State.vue'
import When from '../components/When.vue'

interface Delivery { user_id: string; user: string; push_status: string; delivered_at: string | null; read_at: string | null; error: string | null }
interface Detail { id: string; type: string; title: string; body: string; audience: string; quest: string | null; deep_link: string | null; push: boolean; created_at: string; scheduled_for: string | null; sent_at: string | null; expires_at: string | null; author: string | null; counts: Record<string, number>; deliveries: Delivery[] }
const route = useRoute()
const router = useRouter()
const id = computed(() => String(route.params.id))
const n = usePoll(() => api.get<Detail>(`/notifications/${id.value}`), 30_000)

async function cancel(): Promise<void> {
  if (!window.confirm('Cancel this scheduled notification? It was never sent; the row is removed.')) return
  try {
    const r = await api.post<Result>(`/notifications/${id.value}/cancel`)
    toast(r.level, r.message)
    void router.push('/notifications')
  } catch (e) { toast('warning', e instanceof Error ? e.message : String(e)) }
}
const cols: Column<Delivery>[] = [
  { key: 'user', label: 'Recipient', wrap: true },
  { key: 'push_status', label: 'Push', filter: true },
  { key: 'delivered_at', label: 'Delivered' },
  { key: 'read_at', label: 'Read', sort: (d) => d.read_at ?? '' },
  { key: 'error', label: 'Error', wrap: true, hideBelow: 900 },
]
</script>

<template>
  <div class="page">
    <RouterLink to="/notifications" class="crumb">← Notifications</RouterLink>
    <div v-if="!n.data.value" class="skeleton-block" />
    <template v-else>
      <header class="page-head person-head">
        <div>
          <h1>{{ n.data.value.title }}</h1>
          <p class="lede"><State :value="n.data.value.sent_at ? 'sent' : 'scheduled'" :tone="n.data.value.sent_at ? 'ok' : 'warn'" />
            {{ n.data.value.type.replace('_', ' ') }} · {{ n.data.value.audience }} · by {{ n.data.value.author ?? 'the server' }} ·
            <When :at="n.data.value.sent_at ?? n.data.value.scheduled_for" /></p>
        </div>
        <div class="head-actions"><button v-if="!n.data.value.sent_at" class="btn small" type="button" @click="cancel">Cancel</button></div>
      </header>
      <section class="panel"><p class="note-text">{{ n.data.value.body }}</p>
        <p class="ui-note">Quest {{ n.data.value.quest ?? '—' }} · deep link {{ n.data.value.deep_link ?? '—' }} · push {{ n.data.value.push ? 'on' : 'off' }} · expires <When :at="n.data.value.expires_at" /></p></section>
      <div class="strip section">
        <div v-for="(v, k) in n.data.value.counts" :key="k" class="tile"><span class="k">{{ String(k).replace('_', ' ') }}</span><span class="v">{{ v }}</span></div>
      </div>
      <DataTable :rows="n.data.value.deliveries" :columns="cols" :row-key="(d) => d.user_id" :row-to="(d) => `/people/${d.user_id}`" label="deliveries" empty="No delivery yet.">
        <template #cell-push_status="{ row }"><State :value="row.push_status" /></template>
        <template #cell-delivered_at="{ row }"><When :at="row.delivered_at" /></template>
        <template #cell-read_at="{ row }"><When :at="row.read_at" /></template>
      </DataTable>
    </template>
  </div>
</template>
