<script setup lang="ts">
// ONE QUEST: the editor (typed step forms from the server's step schemas, or raw JSON), the
// revision history, and the analytics. Save goes through lab_quest_write's code path: the server
// validates every step and answers per-step violations; nothing is validated only here.
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '../api'
import { toast } from '../toast'
import { duration } from '../format'
import State from '../components/State.vue'
import When from '../components/When.vue'
import Bars from '../components/Bars.vue'

interface Field { name: string; kind: string; required: boolean; min: number | null; max: number | null; choices: string[] | null; help: string | null }
interface Schema { type: string; palette: { label?: string; help?: string } & Record<string, unknown>; fields: Field[] }
interface Step { name: string; type: string; config: Record<string, unknown> }

const route = useRoute()
const router = useRouter()
const isNew = computed(() => route.params.name === 'new')
const schemas = ref<Schema[]>([])
const read = ref<any>(null)
const head = ref({ name: '', description: '', audience: 'public', points: 0, estimated_duration: '' as string | number, available_from: '', available_to: '' })
const steps = ref<Step[]>([])
const raw = ref(false)
const rawText = ref('')
const violations = ref<string[]>([])
const busy = ref(false)

const schemaOf = (t: string) => schemas.value.find((s) => s.type === t)
const local = (iso: string | null) => (iso ? iso.replace('T', ' ').slice(0, 16) : '')
const JSONISH = ['list', 'targets', 'location']

async function load(): Promise<void> {
  schemas.value = (await api.get<{ schemas: Schema[] }>('/quests/schemas')).schemas
  if (isNew.value) {
    steps.value = [{ name: 'Start', type: 'start', config: {} }, { name: 'Finish', type: 'finish', config: {} }]
    return
  }
  read.value = await api.get<any>(`/quests/read?name=${encodeURIComponent(String(route.params.name))}`)
  const r = read.value
  head.value = { name: r.name, description: r.description ?? '', audience: r.audience, points: r.points, estimated_duration: r.estimated_duration ?? '', available_from: local(r.available_from), available_to: local(r.available_to) }
  steps.value = r.steps.map((s: Step) => ({ name: s.name, type: s.type, config: { ...(s.config ?? {}) } }))
}
onMounted(() => { load().catch((e) => toast('danger', e instanceof Error ? e.message : String(e))) })

// Field names are paths into the config (`features.broadcast` is config.features.broadcast).
function getPath(o: Record<string, unknown>, path: string): unknown {
  return path.split('.').reduce<unknown>((cur, k) => (cur && typeof cur === 'object' ? (cur as Record<string, unknown>)[k] : undefined), o)
}
function setPath(o: Record<string, unknown>, path: string, value: unknown): void {
  const keys = path.split('.')
  let cur = o
  for (const k of keys.slice(0, -1)) {
    if (!cur[k] || typeof cur[k] !== 'object') cur[k] = {}
    cur = cur[k] as Record<string, unknown>
  }
  const last = keys[keys.length - 1]
  if (value === undefined) delete cur[last]
  else cur[last] = value
}
// Typed values for schema fields; JSON text for list/targets/location and for undeclared keys.
function fieldText(s: Step, f: Field): string {
  const v = getPath(s.config, f.name)
  return v === undefined ? '' : JSONISH.includes(f.kind) ? JSON.stringify(v) : String(v)
}
function fieldBool(s: Step, f: Field): boolean { return getPath(s.config, f.name) === true }
function setField(s: Step, f: Field, text: string | boolean): void {
  if (typeof text === 'boolean') { setPath(s.config, f.name, text); return }
  if (text === '') { setPath(s.config, f.name, undefined); return }
  if (f.kind === 'int') setPath(s.config, f.name, parseInt(text, 10))
  else if (f.kind === 'number') setPath(s.config, f.name, parseFloat(text))
  else if (JSONISH.includes(f.kind)) { try { setPath(s.config, f.name, JSON.parse(text)) } catch { setPath(s.config, f.name, text) } }
  else setPath(s.config, f.name, text)
}
// Keys no schema field covers (the top-level segment of every field path counts as covered).
function extras(s: Step): string {
  const known = new Set((schemaOf(s.type)?.fields ?? []).map((f) => f.name.split('.')[0]))
  const rest = Object.fromEntries(Object.entries(s.config).filter(([k]) => !known.has(k)))
  return Object.keys(rest).length ? JSON.stringify(rest, null, 2) : ''
}
function setExtras(s: Step, text: string): void {
  const known = new Set((schemaOf(s.type)?.fields ?? []).map((f) => f.name.split('.')[0]))
  let rest: Record<string, unknown> = {}
  try { rest = text.trim() ? JSON.parse(text) : {} } catch { toast('warning', `Step "${s.name}": the extra keys are not JSON; not applied.`); return }
  s.config = { ...Object.fromEntries(Object.entries(s.config).filter(([k]) => known.has(k))), ...rest }
}
function move(i: number, d: -1 | 1): void { const j = i + d; if (j < 0 || j >= steps.value.length) return; const s = steps.value; [s[i], s[j]] = [s[j], s[i]] }
function add(type: string): void { steps.value.splice(steps.value.length - 1, 0, { name: schemaOf(type)?.palette.label as string ?? type, type, config: {} }) }
function toggleRaw(): void {
  if (!raw.value) { rawText.value = JSON.stringify(steps.value, null, 2); raw.value = true; return }
  try { steps.value = JSON.parse(rawText.value); raw.value = false } catch { toast('warning', 'The steps are not valid JSON.') }
}

async function save(): Promise<void> {
  if (raw.value) { try { steps.value = JSON.parse(rawText.value) } catch { toast('warning', 'The steps are not valid JSON.'); return } }
  busy.value = true
  violations.value = []
  const body: Record<string, unknown> = { ...head.value, steps: steps.value, points: Number(head.value.points) }
  if (body.estimated_duration === '') delete body.estimated_duration
  if (!body.available_to) delete body.available_to
  if (!isNew.value && !body.available_from) delete body.available_from
  if (isNew.value) body.create = true
  try {
    const r = await api.post<{ level: 'success'; message: string; revision?: number }>('/quests', body)
    toast(r.level, `${r.message}${r.revision ? ` Revision ${r.revision}.` : ''}`)
    if (isNew.value) void router.replace(`/quests/${encodeURIComponent(head.value.name)}`)
    else await load()
  } catch (e) {
    const b = (e as { body?: { violations?: string[] } }).body
    violations.value = b?.violations ?? [e instanceof Error ? e.message : String(e)]
  } finally { busy.value = false }
}
async function hide(): Promise<void> {
  if (!window.confirm('Close this quest now? Nobody can start it until you set a new window.')) return
  try { const r = await api.post<{ level: 'success'; message: string }>('/quests/update', { name: head.value.name, available_to: 'now' }); toast(r.level, r.message); await load() }
  catch (e) { toast('warning', e instanceof Error ? e.message : String(e)) }
}
function exportJson(): void {
  const blob = new Blob([JSON.stringify(read.value, null, 2)], { type: 'application/json' })
  const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = `${head.value.name}.json`; a.click(); URL.revokeObjectURL(a.href)
}
const funnel = computed(() => read.value?.analytics?.funnel ? [
  { label: 'Completed', value: read.value.analytics.funnel.completed, tone: 'ok' as const },
  { label: 'In progress', value: read.value.analytics.funnel.in_progress, tone: 'live' as const },
  { label: 'Abandoned', value: read.value.analytics.funnel.abandoned, tone: 'muted' as const },
  { label: 'Failed', value: read.value.analytics.funnel.failed, tone: 'bad' as const },
] : [])
const hist = computed(() => (read.value?.histogram ?? []).map((h: { label: string; value: number }) => ({ label: h.label, value: h.value, tone: 'ok' as const })))
</script>

<template>
  <div class="page">
    <RouterLink to="/quests" class="crumb">← Quests</RouterLink>
    <header class="page-head person-head">
      <div>
        <h1>{{ isNew ? 'New quest' : head.name }}</h1>
        <p v-if="read" class="lede">Revision {{ read.revision }} · <State :value="head.audience" /> · created by {{ read.created_by ?? '—' }}</p>
      </div>
      <div v-if="!isNew" class="head-actions">
        <button class="btn small" type="button" @click="exportJson">Export JSON</button>
        <button class="btn small" type="button" @click="hide">Close now</button>
      </div>
    </header>

    <form class="panel" @submit.prevent="save">
      <h3>Quest</h3>
      <div class="form-grid">
        <label class="field"><span>Name (unique)</span><input v-model="head.name" required :disabled="!isNew" /></label>
        <label class="field"><span>Audience</span><select v-model="head.audience"><option value="public">public</option><option value="operator">operator</option></select></label>
        <label class="field"><span>Points</span><input v-model="head.points" type="number" step="0.5" min="0" /></label>
        <label class="field"><span>Estimated minutes</span><input v-model="head.estimated_duration" type="number" min="0" /></label>
        <label class="field"><span>Available from (admin time){{ isNew ? ', required' : '' }}</span><input v-model="head.available_from" type="datetime-local" :required="isNew" /></label>
        <label class="field"><span>Available to (empty = never closes)</span><input v-model="head.available_to" type="datetime-local" /></label>
        <label class="field wide"><span>Description</span><textarea v-model="head.description" rows="3" /></label>
      </div>

      <h3 class="steps-head">Steps <button class="btn ghost small" type="button" @click="toggleRaw">{{ raw ? 'Forms' : 'Raw JSON' }}</button></h3>
      <textarea v-if="raw" v-model="rawText" rows="24" class="code-area" spellcheck="false" />
      <ol v-else class="step-list">
        <li v-for="(s, i) in steps" :key="i" class="step">
          <div class="step-head">
            <span class="step-n">{{ i + 1 }}</span>
            <input v-model="s.name" class="step-name" aria-label="Step name" />
            <select v-model="s.type" aria-label="Step type"><option v-for="sc in schemas" :key="sc.type" :value="sc.type">{{ sc.type }}</option></select>
            <span class="row-actions">
              <button class="btn ghost small" type="button" :disabled="i === 0" @click="move(i, -1)" aria-label="Move up">↑</button>
              <button class="btn ghost small" type="button" :disabled="i === steps.length - 1" @click="move(i, 1)" aria-label="Move down">↓</button>
              <button class="btn ghost small" type="button" @click="steps.splice(i, 1)" aria-label="Remove step">×</button>
            </span>
          </div>
          <p v-if="schemaOf(s.type)?.palette.help" class="ui-note">{{ schemaOf(s.type)?.palette.help }}</p>
          <div class="form-grid">
            <label v-for="f in schemaOf(s.type)?.fields ?? []" :key="f.name" class="field" :class="{ wide: JSONISH.includes(f.kind) }" :title="f.help ?? ''">
              <span>{{ f.name }}{{ f.required ? ' *' : '' }} <small class="muted">{{ f.kind }}</small></span>
              <input v-if="f.kind === 'bool'" type="checkbox" :checked="fieldBool(s, f)" @change="setField(s, f, ($event.target as HTMLInputElement).checked)" />
              <select v-else-if="f.kind === 'enum'" :value="fieldText(s, f)" @change="setField(s, f, ($event.target as HTMLSelectElement).value)">
                <option value="">—</option><option v-for="c in f.choices ?? []" :key="c" :value="c">{{ c }}</option>
              </select>
              <textarea v-else-if="JSONISH.includes(f.kind)" :value="fieldText(s, f)" rows="2" class="code-area" @change="setField(s, f, ($event.target as HTMLTextAreaElement).value)" />
              <input v-else :type="f.kind === 'int' || f.kind === 'number' ? 'number' : 'text'" :value="fieldText(s, f)" :min="f.min ?? undefined" :max="f.max ?? undefined"
                     @change="setField(s, f, ($event.target as HTMLInputElement).value)" />
              <small v-if="f.help" class="muted">{{ f.help }}</small>
            </label>
            <label class="field wide"><span>Other keys (JSON, e.g. <code>features</code> on start)</span>
              <textarea :value="extras(s)" rows="2" class="code-area" spellcheck="false" @change="setExtras(s, ($event.target as HTMLTextAreaElement).value)" /></label>
          </div>
        </li>
      </ol>
      <p v-if="!raw" class="add-step">Add step:
        <button v-for="sc in schemas.filter((x) => !['start', 'finish'].includes(x.type))" :key="sc.type" class="btn ghost small" type="button" @click="add(sc.type)">{{ sc.type }}</button></p>
      <ul v-if="violations.length" class="errors"><li v-for="v in violations" :key="v">{{ v }}</li></ul>
      <div class="actions"><button class="btn primary" type="submit" :disabled="busy">{{ isNew ? 'Create quest' : 'Save as next revision' }}</button>
        <span class="ui-note">The server checks every step; a run already started keeps the steps it was served.</span></div>
    </form>

    <template v-if="read?.analytics">
      <section class="section"><h2>Analytics <small class="muted">all time</small></h2>
        <div class="two-col even">
          <Bars title="Runs by outcome" :items="funnel" />
          <Bars v-if="hist.length" title="Time to completion" :items="hist" />
        </div>
        <p class="ui-note">How to read: bars count runs; the second chart bins completed runs by the time from start to the completion the server received.
          <span v-if="read.analytics.quantiles">p10 {{ duration(read.analytics.quantiles.p10) }}, median {{ duration(read.analytics.quantiles.p50) }}, p90 {{ duration(read.analytics.quantiles.p90) }}.</span></p>
        <div class="two-col even">
          <div v-if="read.analytics.step_skips.length" class="panel"><h3>Steps that skip or fail</h3>
            <table class="plain"><thead><tr><th>Step</th><th class="num">Skipped</th><th class="num">Failed</th><th class="num">Completed</th></tr></thead>
              <tbody><tr v-for="s in read.analytics.step_skips" :key="s.step"><td>{{ s.step }} <small class="muted">{{ s.type }}</small></td><td class="num">{{ s.skipped }}</td><td class="num">{{ s.failed }}</td><td class="num">{{ s.completed }}</td></tr></tbody></table></div>
          <div v-if="read.analytics.per_device.length" class="panel"><h3>Per node</h3>
            <table class="plain"><thead><tr><th>Node</th><th class="num">Started</th><th class="num">Completed</th></tr></thead>
              <tbody><tr v-for="d in read.analytics.per_device" :key="d.slug"><td><code>{{ d.slug }}</code></td><td class="num">{{ d.started }}</td><td class="num">{{ d.completed }}</td></tr></tbody></table></div>
        </div>
      </section>
      <section v-if="read.revisions?.revisions?.length" class="section"><h2>Revisions</h2>
        <table class="plain"><thead><tr><th>Revision</th><th>Published</th><th>By</th><th>Source</th><th class="num">Runs served it</th></tr></thead>
          <tbody><tr v-for="rv in read.revisions.revisions" :key="rv.revision"><td>{{ rv.revision }}</td><td><When :at="rv.published_at" /></td><td>{{ rv.author ?? '—' }}</td><td>{{ rv.source }}</td><td class="num">{{ rv.runs }}</td></tr></tbody></table>
        <p v-if="read.revisions.runs_before_revisions" class="ui-note">{{ read.revisions.runs_before_revisions }} run(s) predate revision tracking.</p>
      </section>
    </template>
  </div>
</template>
