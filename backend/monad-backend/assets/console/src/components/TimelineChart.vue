<script setup lang="ts">
// Stacked columns over time (hour or day buckets) with a full legend, a "How to read" note, and
// a table of the exact values one click away. Native SVG, the house palette, no chart library.
import { computed, ref } from 'vue'
import { time } from '../format'
import { config } from '../api'

export interface Series { key: string; label: string; tone: 'ok' | 'live' | 'warn' | 'bad' | 'muted' }

const props = defineProps<{
  title: string
  bucket: 'hour' | 'day'
  rows: Record<string, number | string>[]
  series: Series[]
  unit: string
  howTo?: string
}>()

const showTable = ref(false)
const W = 720, H = 180, PAD_L = 34, PAD_B = 22, PAD_T = 8
const totals = computed(() => props.rows.map((r) => props.series.reduce((a, s) => a + Number(r[s.key] ?? 0), 0)))
const max = computed(() => Math.max(1, ...totals.value))
const ticks = computed(() => {
  const m = max.value
  const step = Math.max(1, Math.ceil(m / 4))
  return [0, step, step * 2, step * 3, step * 4].filter((t) => t <= m + step)
})
const bw = computed(() => (W - PAD_L) / Math.max(1, props.rows.length))
const y = (v: number) => H - PAD_B - (v / Math.max(max.value, ticks.value[ticks.value.length - 1])) * (H - PAD_B - PAD_T)

const day = new Intl.DateTimeFormat('en-GB', { timeZone: config.timezone, day: '2-digit', month: '2-digit' })
function label(at: string): string {
  return props.bucket === 'hour' ? time(at) : day.format(new Date(at))
}
const labelEvery = computed(() => Math.max(1, Math.ceil(props.rows.length / 12)))

function stacks(r: Record<string, number | string>): { key: string; y: number; h: number; tone: string; v: number }[] {
  let base = 0
  return props.series.map((s) => {
    const v = Number(r[s.key] ?? 0)
    const y0 = y(base), y1 = y(base + v)
    base += v
    return { key: s.key, y: y1, h: Math.max(0, y0 - y1), tone: s.tone, v }
  })
}
const hover = ref<number | null>(null)
</script>

<template>
  <figure class="chart">
    <figcaption>
      <strong>{{ title }}</strong>
      <span class="legend">
        <span v-for="s in series" :key="s.key" class="key"><i :class="`fill-${s.tone}`" />{{ s.label }}</span>
      </span>
      <button type="button" class="btn ghost small" @click="showTable = !showTable">{{ showTable ? 'Chart' : 'Table' }}</button>
    </figcaption>
    <p v-if="rows.length === 0" class="muted">Nothing in this range.</p>
    <template v-else-if="!showTable">
      <svg :viewBox="`0 0 ${W} ${H}`" role="img" :aria-label="`${title}. Exact values in the table view.`" class="chart-svg">
        <g class="grid">
          <g v-for="t in ticks" :key="t">
            <line :x1="PAD_L" :x2="W" :y1="y(t)" :y2="y(t)" />
            <text :x="PAD_L - 4" :y="y(t) + 3" text-anchor="end">{{ t }}</text>
          </g>
        </g>
        <g v-for="(r, i) in rows" :key="String(r.at)" @mouseenter="hover = i" @mouseleave="hover = null">
          <rect :x="PAD_L + i * bw" :y="PAD_T" :width="bw" :height="H - PAD_B - PAD_T" class="hit" :class="{ on: hover === i }" />
          <rect v-for="s in stacks(r)" :key="s.key" :x="PAD_L + i * bw + bw * 0.12" :y="s.y" :width="bw * 0.76" :height="s.h" :class="`fill-${s.tone}`" />
          <text v-if="i % labelEvery === 0" :x="PAD_L + i * bw + bw / 2" :y="H - 6" text-anchor="middle" class="axis">{{ label(String(r.at)) }}</text>
        </g>
      </svg>
      <p class="chart-tip" :class="{ on: hover !== null }">
        <template v-if="hover !== null && rows[hover]">
          {{ bucket === 'hour' ? label(String(rows[hover].at)) : day.format(new Date(String(rows[hover].at))) }}:
          <span v-for="s in series" :key="s.key">{{ s.label }} {{ rows[hover][s.key] ?? 0 }} · </span>total {{ totals[hover] }} {{ unit }}
        </template>
        <template v-else>Point at a column for its exact values.</template>
      </p>
    </template>
    <div v-else class="dt-scroll">
      <table class="plain">
        <thead><tr><th>{{ bucket === 'hour' ? 'Hour' : 'Day' }}</th><th v-for="s in series" :key="s.key" class="num">{{ s.label }}</th><th class="num">Total</th></tr></thead>
        <tbody>
          <tr v-for="(r, i) in rows" :key="String(r.at)">
            <td>{{ bucket === 'hour' ? label(String(r.at)) : day.format(new Date(String(r.at))) }}</td>
            <td v-for="s in series" :key="s.key" class="num">{{ r[s.key] ?? 0 }}</td>
            <td class="num">{{ totals[i] }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <p class="how-to"><strong>How to read:</strong> {{ howTo ?? `Each column is one ${bucket} in the selected range; its height is the number of ${unit} that started in it, split by the colours in the legend.` }}
      {{ bucket === 'day' ? 'Days are UTC days (01:00–01:00 in Bratislava winter time).' : '' }}</p>
  </figure>
</template>
