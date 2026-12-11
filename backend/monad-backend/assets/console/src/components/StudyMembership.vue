<script setup lang="ts">
// Quarantine card for a run or a recording (Version20261023120000). A quarantine changes nothing
// recorded; readers such as lab_runs leave the item out. A recording is also out of the study
// when its enrollment is quarantined (`inherited`).
import { ref } from 'vue'
import { api } from '../api'
import { toast } from '../toast'
import type { Quarantine, Result } from '../types'
import When from './When.vue'

const props = defineProps<{ noun: 'run' | 'recording'; base: string; quarantine: Quarantine; inherited?: Quarantine }>()
const emit = defineEmits<{ changed: [] }>()
const reason = ref('')
const busy = ref(false)

async function post(path: string, body: unknown = {}): Promise<void> {
  busy.value = true
  try {
    const r = await api.post<Result>(props.base + path, body)
    toast(r.level, r.message)
    reason.value = ''
    emit('changed')
  } catch (e) {
    toast('warning', e instanceof Error ? e.message : String(e))
  } finally { busy.value = false }
}
</script>

<template>
  <section class="panel membership" :class="{ out: quarantine || inherited }">
    <h3>Study membership</h3>
    <template v-if="quarantine">
      <p><span class="state state-bad">quarantined</span> <When :at="quarantine.at" /></p>
      <p><span class="muted">Reason:</span> {{ quarantine.reason }}</p>
      <button class="btn small" type="button" :disabled="busy" @click="post('/release')">Release back into the study</button>
    </template>
    <template v-else>
      <p v-if="inherited"><span class="state state-bad">out of the study</span> through its run, quarantined <When :at="inherited.at" />: {{ inherited.reason }}</p>
      <p v-else><span class="state state-ok">in the study</span></p>
      <form class="inline-form" @submit.prevent="post('/quarantine', { reason })">
        <input v-model="reason" type="text" required maxlength="500" :placeholder="`Why this ${noun} leaves the study (e.g. App Store review account)`" />
        <button class="btn danger small" type="submit" :disabled="busy || reason.trim() === ''">Quarantine</button>
      </form>
      <p class="ui-note">Nothing this {{ noun }} recorded is changed or deleted. Readers such as <code>lab_runs</code> leave it out.</p>
    </template>
  </section>
</template>
