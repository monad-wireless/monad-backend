// The console's one time range (server: App\Admin\TimeRange). The store is the source of truth;
// the URL mirrors it (?range= or ?from=&to=) so a link carries the range, and a link without it
// keeps the current one. Relative ranges keep polling; a fixed range (with `to`) has nothing new.
import { computed, reactive } from 'vue'

export const PRESETS = [
  { key: 'today', label: 'Today' },
  { key: '24h', label: '24 h' },
  { key: '7d', label: '7 d' },
  { key: '30d', label: '30 d' },
  { key: '90d', label: '90 d' },
  { key: 'all', label: 'All' },
] as const

export const range = reactive<{ key: string; from: string; to: string }>(read())

function read(): { key: string; from: string; to: string } {
  const q = new URLSearchParams(window.location.search)
  const from = q.get('from') ?? ''
  const to = q.get('to') ?? ''
  if (from || to) return { key: 'custom', from, to }
  const key = q.get('range') ?? ''
  return { key: PRESETS.some((p) => p.key === key) ? key : '7d', from: '', to: '' }
}

/** Query string for the API and the URL. */
export const rangeQuery = computed(() => {
  if (range.key === 'custom') {
    const p = new URLSearchParams()
    if (range.from) p.set('from', range.from)
    if (range.to) p.set('to', range.to)
    return p.toString()
  }
  return `range=${range.key}`
})

/** Query object to merge into router locations. */
export const rangeParams = computed<Record<string, string>>(() =>
  range.key === 'custom' ? Object.fromEntries(Object.entries({ from: range.from, to: range.to }).filter(([, v]) => v !== '')) : { range: range.key },
)

/** A fixed range ends in the past: polling it would fetch the same answer forever. */
export const rangeIsLive = computed(() => range.key !== 'custom' || range.to === '')

export function withRange(path: string): string {
  return path + (path.includes('?') ? '&' : '?') + rangeQuery.value
}

export const rangeLabel = computed(() => {
  if (range.key !== 'custom') return PRESETS.find((p) => p.key === range.key)?.label ?? range.key
  return `${range.from || 'start'} → ${range.to || 'now'}`
})
