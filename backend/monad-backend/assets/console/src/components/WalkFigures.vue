<script setup lang="ts">
// The walk figures and reduction numbers from monad-knowledge web (IP-149 Part D). The operator's
// BROWSER fetches them over the tailnet with signed, one-hour URLs; this server never does. Off
// the tailnet they fail, and the page says so instead of showing a broken image.
import { onMounted, ref, watch } from 'vue'

const props = defineProps<{ fig: { urls: Record<string, string>; info_url: string | null; reason: string | null; floor: string | null } }>()
const failed = ref<Record<string, boolean>>({})

// Every server read signs the URLs again with a new expiry (WalkFigureUrlSigner: now + 1 h), so
// a poll would change every `src` and the browser would download every figure again. Keep the
// first URL per view; take the fresh one only for a view that failed to load (an expired
// signature) or a view that is new.
// One retry per view: off the tailnet every figure fails, and a retry each poll would only repeat it.
const urls = ref<Record<string, string>>({ ...props.fig.urls })
const retried = new Set<string>()
watch(() => props.fig.urls, (next) => {
  const kept: Record<string, string> = {}
  for (const [view, url] of Object.entries(next)) {
    const retry = failed.value[view] === true && !retried.has(view)
    kept[view] = urls.value[view] !== undefined && !retry ? urls.value[view] : url
    if (retry) { retried.add(view); failed.value[view] = false }
  }
  urls.value = kept
})
const info = ref<Record<string, unknown> | null>(null)
const infoError = ref<string | null>(null)

const CAPTIONS: Record<string, string> = {
  overview: 'Track, quality share, speed and pitch on one sheet.',
  trajectory: 'Plan view in the session frame: track coloured by tracking quality, jumps dashed, waypoints and dwells named.',
  quality: 'Per-sample tracking quality over time.',
  speed: 'Inferred walking speed with the physical prior; steps above it are rejected, not smoothed.',
  site: 'LiDAR mesh registered to the floor. The residual in the subtitle is the error of the claim.',
}

onMounted(async () => {
  if (!props.fig.info_url) return
  try {
    const r = await fetch(props.fig.info_url, { credentials: 'omit' })
    if (!r.ok) throw new Error(`HTTP ${r.status}`)
    info.value = await r.json()
  } catch (e) {
    infoError.value = e instanceof Error ? e.message : String(e)
  }
})
const show = (v: unknown) => (v !== null && typeof v === 'object' ? JSON.stringify(v) : String(v))
</script>

<template>
  <p v-if="fig.reason" class="muted">{{ fig.reason }}</p>
  <template v-else>
    <div class="figures">
      <figure v-for="(url, view) in urls" :key="view">
        <p v-if="failed[view]" class="missing">Figure not returned by monad-knowledge web (signature, expiry, a missing artefact, or not on the tailnet). The next refresh retries once with a fresh signature; after that, reload the page.</p>
        <img v-else :src="url" :alt="`${view} figure`" loading="lazy" @error="failed[view] = true" />
        <figcaption><strong>{{ view }}</strong> · {{ CAPTIONS[view] ?? '' }}</figcaption>
      </figure>
    </div>
    <div v-if="fig.info_url" class="facts info">
      <h3>Reduction numbers <small class="muted">info.json</small></h3>
      <p v-if="infoError" class="muted">Not available ({{ infoError }}). The figures render independently.</p>
      <p v-else-if="!info" class="muted">Loading…</p>
      <table v-else><tbody><tr v-for="(v, k) in info" :key="k"><th>{{ k }}</th><td><code>{{ show(v) }}</code></td></tr></tbody></table>
    </div>
  </template>
</template>
