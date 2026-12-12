// Live auto-refresh. One loader per page, re-run every `interval` ms while the tab is visible
// and the operator has not paused it. A hidden tab stops polling and refreshes once on return,
// so a console left open overnight costs nothing. Errors keep the last good data on screen.
import { onBeforeUnmount, onMounted, reactive, ref, watch, type Ref } from 'vue'
import { prefs } from './prefs'
import { rangeIsLive, rangeQuery } from './range'

export interface Poll<T> {
  data: Ref<T | null>
  error: Ref<string | null>
  loading: Ref<boolean>
  updatedAt: Ref<number | null>
  refresh: () => Promise<void>
}

/** Shared state for the top bar: which page is live, and when it last refreshed. */
export const liveState = reactive<{ active: boolean; updatedAt: number | null; refreshing: boolean; refresh: (() => void) | null }>({
  active: false,
  updatedAt: null,
  refreshing: false,
  refresh: null,
})

export function usePoll<T>(load: () => Promise<T>, interval: number, opts: { live?: boolean } = {}): Poll<T> {
  const data = ref<T | null>(null) as Ref<T | null>
  const error = ref<string | null>(null)
  const loading = ref(false)
  const updatedAt = ref<number | null>(null)
  let timer: number | undefined
  let inflight = false
  const live = opts.live ?? true

  async function refresh(): Promise<void> {
    if (inflight) return
    inflight = true
    loading.value = true
    if (live) liveState.refreshing = true
    try {
      data.value = await load()
      error.value = null
      updatedAt.value = Date.now()
      if (live) liveState.updatedAt = updatedAt.value
    } catch (e) {
      error.value = e instanceof Error ? e.message : String(e)
    } finally {
      inflight = false
      loading.value = false
      if (live) liveState.refreshing = false
    }
  }

  function schedule(): void {
    window.clearTimeout(timer)
    timer = window.setTimeout(async () => {
      // A fixed range in the past has nothing new to fetch.
      if (document.visibilityState === 'visible' && prefs.live && rangeIsLive.value) await refresh()
      schedule()
    }, interval)
  }

  // Every page reads the one range; a change refreshes at once.
  watch(rangeQuery, () => { void refresh() })

  function onVisible(): void {
    if (document.visibilityState === 'visible' && prefs.live && updatedAt.value !== null && Date.now() - updatedAt.value > interval) {
      void refresh()
    }
  }

  onMounted(() => {
    void refresh()
    schedule()
    document.addEventListener('visibilitychange', onVisible)
    if (live) {
      liveState.active = true
      liveState.refresh = () => void refresh()
    }
  })
  onBeforeUnmount(() => {
    window.clearTimeout(timer)
    document.removeEventListener('visibilitychange', onVisible)
    if (live) {
      liveState.active = false
      liveState.refresh = null
      liveState.updatedAt = null
    }
  })

  return { data, error, loading, updatedAt, refresh }
}
