<script setup lang="ts">
// RUNS: two registers on one page, the enrollments and the recording sessions. The tab is in the
// URL (?tab=recordings), and only the visible tab polls.
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { auth } from '../api'
import RunsList from '../components/RunsList.vue'
import RecordingsList from '../components/RecordingsList.vue'

const route = useRoute()
const router = useRouter()
const tab = computed(() => (route.query.tab === 'recordings' ? 'recordings' : 'runs'))
function setTab(t: 'runs' | 'recordings'): void { router.replace({ query: t === 'runs' ? {} : { tab: t } }) }
</script>

<template>
  <div class="page">
    <header class="page-head">
      <h1>Runs</h1>
      <p class="lede">A run is one person walking one quest; a recording is what the phone uploaded for it. Rows open their pages, where state and study membership are set.
        <a v-if="auth.session" class="more" :href="auth.session.links.runs">Other registers ↗</a></p>
    </header>
    <nav class="tabs" aria-label="Registers">
      <button type="button" class="tab" :class="{ on: tab === 'runs' }" @click="setTab('runs')">Runs</button>
      <button type="button" class="tab" :class="{ on: tab === 'recordings' }" @click="setTab('recordings')">Recordings</button>
    </nav>
    <RunsList v-if="tab === 'runs'" />
    <RecordingsList v-else />
  </div>
</template>
