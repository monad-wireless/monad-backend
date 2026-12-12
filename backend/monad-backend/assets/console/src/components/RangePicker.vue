<script setup lang="ts">
// The one time range: presets, or a custom from–to in the admin zone (dates; `to` is exclusive).
import { ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { PRESETS, range, rangeLabel, rangeParams } from '../range'

const route = useRoute()
const router = useRouter()
const open = ref(false)
const from = ref(range.from)
const to = ref(range.to)

function apply(key: string): void {
  range.key = key
  range.from = key === 'custom' ? from.value : ''
  range.to = key === 'custom' ? to.value : ''
  open.value = false
}

// Mirror the store into the URL, keeping the page's own query (tab, stage, pass…).
watch(rangeParams, (p) => {
  const q = { ...route.query }
  delete q.range; delete q.from; delete q.to
  void router.replace({ query: { ...q, ...p } })
})
</script>

<template>
  <div class="range">
    <div class="seg compact" role="group" aria-label="Time range">
      <button v-for="p in PRESETS" :key="p.key" type="button" :class="{ on: range.key === p.key }" @click="apply(p.key)">{{ p.label }}</button>
      <button type="button" :class="{ on: range.key === 'custom' }" :aria-expanded="open" @click="open = !open">{{ range.key === 'custom' ? rangeLabel : 'Custom…' }}</button>
    </div>
    <form v-if="open" class="range-pop" @submit.prevent="apply('custom')">
      <label>From <input v-model="from" type="date" /></label>
      <label>To (excl.) <input v-model="to" type="date" /></label>
      <button class="btn primary small" type="submit" :disabled="!from && !to">Apply</button>
      <p class="ui-note">Dates in the admin time zone. An empty "to" means now and keeps refreshing.</p>
    </form>
  </div>
</template>
