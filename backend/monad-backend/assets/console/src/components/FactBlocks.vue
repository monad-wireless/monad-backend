<script setup lang="ts">
// Named blocks of key/value facts (a sidecar, a handset descriptor) as compact two-column tables
// in a responsive grid. Values arrive as strings; JSON-looking values print in mono.
defineProps<{ blocks: { name: string; rows: Record<string, string> }[]; prefix?: string; empty?: string }>()
const mono = (v: string) => v.startsWith('{') || v.startsWith('[') || /^[0-9a-f-]{20,}$/i.test(v)
</script>

<template>
  <p v-if="blocks.length === 0" class="muted">{{ empty ?? 'Nothing reported.' }}</p>
  <div v-else class="fact-grid">
    <section v-for="b in blocks" :key="b.name" class="facts">
      <h3>{{ prefix ? `${prefix} · ` : '' }}{{ b.name }}</h3>
      <table>
        <tbody>
          <tr v-for="(v, k) in b.rows" :key="k">
            <th>{{ k }}</th>
            <td><code v-if="mono(v)">{{ v }}</code><template v-else>{{ v }}</template></td>
          </tr>
        </tbody>
      </table>
    </section>
  </div>
</template>
