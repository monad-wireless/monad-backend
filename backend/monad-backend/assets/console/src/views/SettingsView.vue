<script setup lang="ts">
// SETTINGS: the facts about the console itself: its clock, who can sign in to it, push delivery.
import { api } from '../api'
import { usePoll } from '../poll'
import When from '../components/When.vue'
import State from '../components/State.vue'

const s = usePoll(() => api.get<{ timezone: string; operators: { id: string; name: string | null; email: string; status: string; created_at: string | null }[]; push: { configured: boolean; sentence: string } }>('/settings'), 300_000, { live: false })
</script>

<template>
  <div class="page">
    <h1>Settings</h1>
    <div v-if="s.data.value">
      <section class="panel"><h3>Clock</h3>
        <p>Every time in this console is shown in <strong>{{ s.data.value.timezone }}</strong> (MONAD_ADMIN_TIMEZONE), 24-hour, with the zone abbreviation. The database stores UTC.</p></section>
      <section class="section panel"><h3>Push</h3><p><State :value="s.data.value.push.configured ? 'configured' : 'off'" :tone="s.data.value.push.configured ? 'ok' : 'warn'" /> {{ s.data.value.push.sentence }}</p></section>
      <section class="section"><h2>Operators</h2>
        <table class="plain"><thead><tr><th>Operator</th><th>Status</th><th>Since</th></tr></thead>
          <tbody><tr v-for="o in s.data.value.operators" :key="o.id"><td><RouterLink :to="`/people/${o.id}`">{{ o.name || o.email }}</RouterLink> <small class="muted">{{ o.email }}</small></td><td><State :value="o.status" /></td><td><When :at="o.created_at" /></td></tr></tbody></table>
        <p class="ui-note">A new operator is made on the server: <code>docker exec -it monad_api php bin/console app:user:create you@stuba.sk --admin</code>. The public sign-up path can only create participants.</p>
      </section>
    </div>
  </div>
</template>
