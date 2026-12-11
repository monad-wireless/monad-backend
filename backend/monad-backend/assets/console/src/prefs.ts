// Per-viewer conveniences only (live on/off, density). Stored in localStorage, wrapped: a
// blocked store must never break the console.
import { reactive, watch } from 'vue'

const KEY = 'monad-console-prefs'

function read(): { live: boolean; dense: boolean } {
  try {
    const raw = window.localStorage.getItem(KEY)
    if (raw) return { live: true, dense: false, ...JSON.parse(raw) }
  } catch { /* storage unavailable */ }
  return { live: true, dense: false }
}

export const prefs = reactive(read())

watch(prefs, (v) => {
  try { window.localStorage.setItem(KEY, JSON.stringify(v)) } catch { /* storage unavailable */ }
})
