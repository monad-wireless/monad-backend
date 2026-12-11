<script setup lang="ts">
// A state is a word, not a colour. Three hues (signal, stale, fault) and form for the rest,
// as on the classic pages: colour alone cannot carry five states.
import { computed } from 'vue'

const props = defineProps<{ value: string | null | undefined; tone?: 'ok' | 'warn' | 'bad' | 'muted' | 'live' }>()

const TONES: Record<string, 'ok' | 'warn' | 'bad' | 'muted' | 'live'> = {
  completed: 'ok', active: 'ok', open: 'ok', registered: 'ok', public: 'ok',
  in_progress: 'live', live: 'live',
  pending: 'warn', new: 'warn', invited: 'warn', not_started: 'muted', stale: 'warn',
  failed: 'bad', banned: 'bad', revoked: 'bad', quarantined: 'bad',
  abandoned: 'muted', inactive: 'muted', ended: 'muted', closed: 'muted', operator: 'muted', declined: 'muted', withdrawn: 'muted', deleted: 'muted',
}
const tone = computed(() => props.tone ?? TONES[props.value ?? ''] ?? 'muted')
</script>

<template>
  <span class="state" :class="`state-${tone}`">{{ (value ?? '—').replace(/_/g, ' ') }}</span>
</template>
