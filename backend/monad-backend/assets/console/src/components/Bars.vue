<script setup lang="ts">
// Horizontal bars with the exact value printed on each: a count chart that needs no hover and
// no legend. Category colours follow the state words (ok, live, warn, bad, muted).
import { computed } from 'vue'

const props = defineProps<{
  items: { label: string; value: number; tone?: 'ok' | 'live' | 'warn' | 'bad' | 'muted' }[]
  title: string
}>()
const max = computed(() => Math.max(1, ...props.items.map((i) => i.value)))
</script>

<template>
  <figure class="bars">
    <figcaption>{{ title }}</figcaption>
    <div v-for="i in items" :key="i.label" class="bar-row">
      <span class="bar-label">{{ i.label }}</span>
      <span class="bar-track"><span class="bar-fill" :class="`fill-${i.tone ?? 'ok'}`" :style="{ width: `${(i.value / max) * 100}%` }" /></span>
      <span class="bar-value">{{ i.value }}</span>
    </div>
  </figure>
</template>
