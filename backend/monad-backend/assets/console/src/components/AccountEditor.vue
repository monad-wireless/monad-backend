<script setup lang="ts">
// Edit an account (e-mail, name, status, roles) or anonymise it. ROLE_USER is implicit. The
// server refuses role or status changes on the signed-in account, and never hard-deletes.
import { ref } from 'vue'
import { api } from '../api'
import { toast } from '../toast'
import type { Result } from '../types'

const props = defineProps<{ id: string; email: string | null; name: string | null; status: string; operator: boolean; self: boolean }>()
const emit = defineEmits<{ changed: []; close: [] }>()
const f = ref({ email: props.email ?? '', name: props.name ?? '', status: props.status, admin: props.operator })
const busy = ref(false)

async function save(): Promise<void> {
  busy.value = true
  const body: Record<string, unknown> = { email: f.value.email, name: f.value.name }
  if (!props.self) { body.status = f.value.status; body.roles = f.value.admin ? ['ROLE_SUPERADMIN'] : [] }
  try { const r = await api.post<Result>(`/people/${props.id}/edit`, body); toast(r.level, r.message); emit('changed'); emit('close') }
  catch (e) { toast('warning', e instanceof Error ? e.message : String(e)) } finally { busy.value = false }
}
async function anonymise(): Promise<void> {
  if (!window.confirm('Anonymise this account? E-mail, name and password are scrubbed in place; runs and scans stay, keyed by pseudonym. This cannot be undone.')) return
  try { const r = await api.post<Result>(`/people/${props.id}/anonymise`); toast(r.level, r.message); emit('changed'); emit('close') }
  catch (e) { toast('warning', e instanceof Error ? e.message : String(e)) }
}
</script>

<template>
  <form class="panel" @submit.prevent="save">
    <h3>Edit account</h3>
    <div class="form-grid">
      <label class="field"><span>E-mail</span><input v-model="f.email" type="email" required maxlength="180" /></label>
      <label class="field"><span>Name</span><input v-model="f.name" maxlength="255" /></label>
      <label class="field"><span>Status</span><select v-model="f.status" :disabled="self"><option v-for="s in ['active', 'pending', 'inactive', 'banned']" :key="s" :value="s">{{ s }}</option></select></label>
      <label class="check"><input v-model="f.admin" type="checkbox" :disabled="self" /> Operator (full access to this console)</label>
    </div>
    <p v-if="self" class="ui-note">This is your own account: status and role are locked here.</p>
    <div class="actions">
      <button class="btn primary" type="submit" :disabled="busy">Save</button>
      <button class="btn ghost" type="button" @click="emit('close')">Cancel</button>
      <span class="spacer" />
      <button v-if="!self" class="btn danger small" type="button" @click="anonymise">Anonymise…</button>
    </div>
  </form>
</template>
