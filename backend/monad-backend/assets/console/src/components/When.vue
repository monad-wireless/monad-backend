<script setup lang="ts">
// An instant: the absolute clock in the admin zone, with "x min ago" beside it when `rel` is set.
import { clock, ago } from '../format'
import { now } from '../tick'

defineProps<{ at: string | null | undefined; rel?: boolean; seconds?: boolean }>()
</script>

<template>
  <span v-if="!at" class="muted">—</span>
  <time v-else :datetime="at" :title="clock(at, true)" class="when">
    <template v-if="rel">{{ ago(at, now) }}</template>
    <template v-else>{{ clock(at, seconds) }}</template>
  </time>
</template>
