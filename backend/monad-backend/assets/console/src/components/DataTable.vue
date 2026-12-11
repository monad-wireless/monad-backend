<script setup lang="ts" generic="Row extends Record<string, any>">
// The one table of the console. Client-side: every register the console lists holds hundreds
// to a few thousand rows, which sort and filter in the browser faster than a round trip.
//
// Columns declare how to read a value (`value`), how to sort it (`sort`, defaults to value)
// and whether it gets a filter menu (`filter: true` lists the distinct values). A cell slot
// `cell-<key>` renders anything richer. Row click goes to `rowTo` (in-app) or `rowHref`.
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { prefs } from '../prefs'

export interface Column<R> {
  key: string
  label: string
  value?: (r: R) => unknown
  sort?: (r: R) => string | number | null
  align?: 'left' | 'right'
  filter?: boolean
  wrap?: boolean
  width?: string
  hideBelow?: number
}

const props = withDefaults(defineProps<{
  rows: Row[]
  columns: Column<Row>[]
  rowKey: (r: Row) => string
  rowTo?: (r: Row) => string | null
  rowHref?: (r: Row) => string | null
  searchText?: (r: Row) => string
  empty?: string
  pageSize?: number
  initialSort?: { key: string; dir: 'asc' | 'desc' }
  label?: string
  query?: string
  loading?: boolean
}>(), { empty: 'Nothing to show.', pageSize: 25, label: 'rows', query: '', loading: false })

const router = useRouter()
const q = ref(props.query)
watch(() => props.query, (v) => { q.value = v })
const sortKey = ref(props.initialSort?.key ?? '')
const sortDir = ref<'asc' | 'desc'>(props.initialSort?.dir ?? 'asc')
const filters = ref<Record<string, string>>({})
const page = ref(0)
const size = ref(props.pageSize)

const col = (k: string) => props.columns.find((c) => c.key === k)
const read = (c: Column<Row>, r: Row): unknown => (c.value ? c.value(r) : r[c.key])
const text = (v: unknown): string => (v == null ? '' : String(v))

const options = computed(() => {
  const out: Record<string, string[]> = {}
  for (const c of props.columns) {
    if (!c.filter) continue
    out[c.key] = [...new Set(props.rows.map((r) => text(read(c, r))).filter((v) => v !== ''))].sort()
  }
  return out
})

const filtered = computed(() => {
  // Every word must appear somewhere in the row, in any column and any order.
  const words = q.value.trim().toLowerCase().split(/\s+/).filter((w) => w !== '')
  return props.rows.filter((r) => {
    for (const [k, v] of Object.entries(filters.value)) {
      const c = col(k)
      if (v !== '' && c && text(read(c, r)) !== v) return false
    }
    if (words.length === 0) return true
    const hay = (props.searchText ? props.searchText(r) : props.columns.map((c) => text(read(c, r))).join(' ')).toLowerCase()
    return words.every((w) => hay.includes(w))
  })
})

const sorted = computed(() => {
  const c = col(sortKey.value)
  if (!c) return filtered.value
  const key = (r: Row) => (c.sort ? c.sort(r) : (read(c, r) as string | number | null))
  const dir = sortDir.value === 'asc' ? 1 : -1
  return [...filtered.value].sort((a, b) => {
    const x = key(a), y = key(b)
    if (x == null && y == null) return 0
    if (x == null) return 1
    if (y == null) return -1
    return (x < y ? -1 : x > y ? 1 : 0) * dir
  })
})

const pages = computed(() => Math.max(1, Math.ceil(sorted.value.length / size.value)))
const shown = computed(() => sorted.value.slice(page.value * size.value, (page.value + 1) * size.value))
watch([q, filters, size], () => { page.value = 0 }, { deep: true })
watch(pages, (n) => { if (page.value >= n) page.value = n - 1 })

function toggleSort(k: string): void {
  if (sortKey.value === k) sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc'
  else { sortKey.value = k; sortDir.value = 'asc' }
}

function open(r: Row, e: MouseEvent | KeyboardEvent): void {
  if ((e.target as HTMLElement).closest('a,button,input,select,textarea')) return
  const to = props.rowTo?.(r)
  const href = props.rowHref?.(r)
  const newTab = 'metaKey' in e && (e.metaKey || e.ctrlKey)
  if (to) newTab ? window.open(router.resolve(to).href, '_blank') : router.push(to)
  else if (href) newTab ? window.open(href, '_blank') : (window.location.href = href)
}

const active = computed(() => Object.values(filters.value).some((v) => v !== '') || q.value !== '')
function clear(): void { filters.value = {}; q.value = '' }
const clickable = computed(() => !!(props.rowTo || props.rowHref))
</script>

<template>
  <div class="dt" :class="{ dense: prefs.dense }">
    <!-- Search and filters only where they help: a table of eight rows or fewer is read, not searched. -->
    <div v-if="rows.length > 8 || active" class="dt-bar">
      <label class="dt-search">
        <span class="sr">Search {{ label }}</span>
        <input v-model="q" type="search" :placeholder="`Search ${label}`" />
      </label>
      <label v-for="(opts, k) in options" :key="k" class="dt-filter">
        <span>{{ col(String(k))?.label }}</span>
        <select :value="filters[k] ?? ''" @change="filters[k] = ($event.target as HTMLSelectElement).value">
          <option value="">All</option>
          <option v-for="o in opts" :key="o" :value="o">{{ o.replace(/_/g, ' ') }}</option>
        </select>
      </label>
      <button v-if="active" class="btn ghost small" type="button" @click="clear">Clear</button>
      <span class="dt-count" aria-live="polite">
        {{ filtered.length === rows.length ? `${rows.length} ${label}` : `${filtered.length} of ${rows.length} ${label}` }}
      </span>
    </div>
    <div class="dt-scroll">
      <table>
        <thead>
          <tr>
            <th v-for="c in columns" :key="c.key" scope="col"
                :class="[c.align === 'right' ? 'num' : '', c.hideBelow ? `hide-${c.hideBelow}` : '']"
                :style="c.width ? { width: c.width } : undefined"
                :aria-sort="sortKey === c.key ? (sortDir === 'asc' ? 'ascending' : 'descending') : 'none'">
              <button type="button" class="th" @click="toggleSort(c.key)">
                {{ c.label }}<span class="arrow" :class="{ on: sortKey === c.key }">{{ sortKey === c.key && sortDir === 'desc' ? '↓' : '↑' }}</span>
              </button>
            </th>
          </tr>
        </thead>
        <tbody v-if="loading && rows.length === 0">
          <tr v-for="i in 5" :key="i" class="skeleton"><td v-for="c in columns" :key="c.key"><span /></td></tr>
        </tbody>
        <tbody v-else>
          <tr v-for="r in shown" :key="rowKey(r)" :class="{ link: clickable }"
              :tabindex="clickable ? 0 : undefined"
              @click="open(r, $event)" @keydown.enter="open(r, $event)">
            <td v-for="c in columns" :key="c.key"
                :class="[c.align === 'right' ? 'num' : '', c.wrap ? 'wrap' : '', c.hideBelow ? `hide-${c.hideBelow}` : '']">
              <slot :name="`cell-${c.key}`" :row="r" :value="read(c, r)">{{ text(read(c, r)) || '—' }}</slot>
            </td>
          </tr>
          <tr v-if="shown.length === 0"><td :colspan="columns.length" class="empty">{{ active ? 'No row matches these filters.' : empty }}</td></tr>
        </tbody>
      </table>
    </div>
    <div v-if="sorted.length > size || size !== pageSize" class="dt-foot">
      <label class="dt-size"><select v-model.number="size"><option :value="10">10</option><option :value="25">25</option><option :value="50">50</option><option :value="100">100</option></select> per page</label>
      <span>{{ page * size + 1 }}–{{ Math.min((page + 1) * size, sorted.length) }} of {{ sorted.length }}</span>
      <span class="pager">
        <button class="btn ghost small" type="button" :disabled="page === 0" @click="page = 0" aria-label="First page">«</button>
        <button class="btn ghost small" type="button" :disabled="page === 0" @click="page--" aria-label="Previous page">‹</button>
        <span class="pg">{{ page + 1 }} / {{ pages }}</span>
        <button class="btn ghost small" type="button" :disabled="page >= pages - 1" @click="page++" aria-label="Next page">›</button>
        <button class="btn ghost small" type="button" :disabled="page >= pages - 1" @click="page = pages - 1" aria-label="Last page">»</button>
      </span>
    </div>
  </div>
</template>
