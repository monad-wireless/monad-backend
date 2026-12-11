<script setup lang="ts">
// The one place a generated password appears. It lives in this component's props only: never
// in the URL, history state, storage or a toast. Closing the dialog drops it.
import { computed, ref } from 'vue'
import type { Credentials } from '../types'
import { toast } from '../toast'

const props = defineProps<{ creds: Credentials }>()
const emit = defineEmits<{ close: [] }>()
const body = ref(props.creds.body)
const mailto = computed(() => `mailto:${encodeURIComponent(props.creds.person.email ?? '')}?subject=${encodeURIComponent(props.creds.subject)}&body=${encodeURIComponent(body.value)}`)
const eml = computed(() => `data:message/rfc822;base64,${props.creds.eml}`)

async function copy(text: string, what: string): Promise<void> {
  try { await navigator.clipboard.writeText(text); toast('success', `${what} copied.`, 2500) }
  catch { toast('warning', 'The browser refused the clipboard. Select the text and copy it by hand.') }
}
</script>

<template>
  <div class="modal-backdrop" @mousedown.self="emit('close')">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="inv-title">
      <h2 id="inv-title">Invitation for {{ creds.person.email }}</h2>
      <p class="note ok">{{ creds.message }}</p>
      <div class="secret">
        <span class="k">Password</span>
        <code>{{ creds.password }}</code>
        <button class="btn small" type="button" @click="copy(creds.password, 'Password')">Copy</button>
      </div>
      <p class="muted">Shown once. After you close this dialog, only "New password + invitation" can show a password again.</p>
      <label class="field"><span>Subject</span><input :value="creds.subject" readonly /></label>
      <label class="field"><span>Message</span><textarea v-model="body" rows="12" /></label>
      <div class="actions">
        <a class="btn primary" :href="mailto">Open in Mail</a>
        <button class="btn" type="button" @click="copy(body, 'Message')">Copy message</button>
        <a class="btn" :href="eml" :download="`invitation-${creds.person.email}.eml`">Download .eml</a>
        <span class="spacer" />
        <button class="btn ghost" type="button" @click="emit('close')">Done</button>
      </div>
    </div>
  </div>
</template>
