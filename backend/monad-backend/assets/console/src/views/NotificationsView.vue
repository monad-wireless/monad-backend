<script setup lang="ts">
// NOTIFICATIONS: compose (now or scheduled), the live recipient estimate, and the log in the
// range. Nothing is edited after send; an unsent scheduled one can be cancelled on its page.
import { reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { api } from '../api'
import { usePoll } from '../poll'
import { toast } from '../toast'
import DataTable, { type Column } from '../components/DataTable.vue'
import State from '../components/State.vue'
import When from '../components/When.vue'

interface Row { id: string; type: string; title: string; audience: string; quest: string | null; push: boolean; created_at: string; scheduled_for: string | null; sent_at: string | null; author: string | null; counts: Record<string, number> }
const router = useRouter()
const log = usePoll(() => api.ranged<{ rows: Row[]; quests: { id: string; name: string }[]; push: { configured: boolean; sentence: string } }>('/notifications'), 30_000)

const f = reactive({ type: 'general', title: '', body: '', audience: 'all', quest: '', deep_link: '', push: true, send_mode: 'now', scheduled_for: '', expires_at: '' })
const estimate = ref<Record<string, number> | null>(null)
watch(() => [f.type, f.audience], async () => {
  try { estimate.value = await api.get<Record<string, number>>(`/notifications/estimate?type=${f.type}&audience=${f.audience}`) } catch { estimate.value = null }
}, { immediate: true })
const busy = ref(false)
const errors = ref<string[]>([])

async function send(): Promise<void> {
  const what = f.send_mode === 'now' ? `Send "${f.title}" now? It cannot be edited or recalled after send.` : `Schedule "${f.title}"?`
  if (!window.confirm(what)) return
  busy.value = true
  errors.value = []
  try {
    const body: Record<string, unknown> = { ...f }
    if (!f.quest) delete body.quest
    if (!f.push) delete body.push
    if (!f.scheduled_for) delete body.scheduled_for
    if (!f.expires_at) delete body.expires_at
    const r = await api.post<{ level: 'success'; message: string; id: string }>('/notifications', body)
    toast(r.level, r.message)
    void router.push(`/notifications/${r.id}`)
  } catch (e) {
    const b = (e as { body?: { errors?: string[] } }).body
    errors.value = b?.errors ?? [e instanceof Error ? e.message : String(e)]
  } finally { busy.value = false }
}

const cols: Column<Row>[] = [
  { key: 'when', label: 'Sent / scheduled', sort: (r) => r.sent_at ?? r.scheduled_for ?? r.created_at },
  { key: 'title', label: 'Title', wrap: true },
  { key: 'type', label: 'Type', filter: true },
  { key: 'audience', label: 'Audience', filter: true },
  { key: 'state', label: 'State', value: (r) => (r.sent_at ? 'sent' : 'scheduled'), filter: true },
  { key: 'inbox', label: 'Inboxes', align: 'right', value: (r) => r.counts.total ?? r.counts.inbox ?? '', sort: (r) => r.counts.total ?? 0 },
  { key: 'read', label: 'Read', align: 'right', value: (r) => r.counts.read ?? '', sort: (r) => r.counts.read ?? 0, hideBelow: 900 },
]
</script>

<template>
  <div class="page">
    <header class="page-head">
      <h1>Notifications</h1>
      <p class="lede">Messages to participants' in-app inbox, with an optional push. <span v-if="log.data.value">{{ log.data.value.push.sentence }}</span></p>
    </header>

    <form class="panel" @submit.prevent="send">
      <h3>Compose</h3>
      <div class="form-grid">
        <label class="field"><span>Type</span><select v-model="f.type"><option value="general">General message</option><option value="quest_callout">Quest callout</option></select></label>
        <label class="field"><span>Audience</span><select v-model="f.audience"><option value="all">Everyone</option><option value="beta">Beta testers</option><option value="operators">Operators only (test)</option></select></label>
        <label class="field wide"><span>Title</span><input v-model="f.title" required maxlength="120" /></label>
        <label class="field wide"><span>Body</span><textarea v-model="f.body" required rows="4" maxlength="4000" /></label>
        <label class="field"><span>Quest {{ f.type === 'quest_callout' ? '(required for a callout)' : '(optional)' }}</span>
          <select v-model="f.quest"><option value="">—</option><option v-for="q in log.data.value?.quests ?? []" :key="q.id" :value="q.id">{{ q.name }}</option></select></label>
        <label class="field"><span>Deep link (optional)</span><input v-model="f.deep_link" maxlength="512" placeholder="https://monad.dubec.dev/m/CODE" /></label>
        <label class="field"><span>Send</span><select v-model="f.send_mode"><option value="now">Now</option><option value="schedule">Schedule</option></select></label>
        <label v-if="f.send_mode === 'schedule'" class="field"><span>At (admin time)</span><input v-model="f.scheduled_for" type="datetime-local" required /></label>
        <label class="field"><span>Expires (optional)</span><input v-model="f.expires_at" type="datetime-local" /></label>
        <label class="check"><input v-model="f.push" type="checkbox" /> Also send a push</label>
      </div>
      <p v-if="estimate" class="ui-note">Reaches {{ estimate.inbox ?? '?' }} inbox(es); push-capable {{ estimate.push ?? '?' }}.</p>
      <ul v-if="errors.length" class="errors"><li v-for="e in errors" :key="e">{{ e }}</li></ul>
      <div class="actions"><button class="btn primary" type="submit" :disabled="busy">{{ f.send_mode === 'now' ? 'Send now' : 'Schedule' }}</button></div>
    </form>

    <section class="section">
      <h2>Log</h2>
      <DataTable :rows="log.data.value?.rows ?? []" :columns="cols" :row-key="(r) => r.id" :row-to="(r) => `/notifications/${r.id}`" label="notifications"
                 :loading="log.loading.value" :initial-sort="{ key: 'when', dir: 'desc' }" empty="No notification in this range.">
        <template #cell-when="{ row }"><When :at="row.sent_at ?? row.scheduled_for ?? row.created_at" /></template>
        <template #cell-state="{ row }"><State :value="row.sent_at ? 'sent' : 'scheduled'" :tone="row.sent_at ? 'ok' : 'warn'" /></template>
      </DataTable>
    </section>
  </div>
</template>
