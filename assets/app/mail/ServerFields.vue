<script setup lang="ts">
import { ref, watch } from 'vue'
import { api } from '../api'

// Servereinstellungen eines Postfachs: bekannte Anbieter werden erkannt, sonst von Hand
import type { Provider, Server } from './server'

const props = defineProps<{ address: string; edit?: boolean }>()
const server = defineModel<Server>({ required: true })
const provider = defineModel<Provider | null>('provider', { default: null })
const open = ref(false)
const touched = ref(false)
const valid = (a: string) => /^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(a.trim())

let t = 0
watch(() => props.address, (a) => {
  if (props.edit) return
  window.clearTimeout(t)
  t = window.setTimeout(() => detect(a), 400)
})
async function detect(a: string) {
  if (!valid(a)) { provider.value = null; return }
  const addr = a.trim(), domain = addr.split('@')[1]
  const r = await api<Provider | null>('GET', `/api/mail/detect?address=${encodeURIComponent(addr)}`).catch(() => null)
  const p = r?.name ? r : null
  if (addr !== props.address.trim()) return
  provider.value = p
  if (touched.value) { if (!server.value.login) server.value.login = addr; return }
  const s = server.value
  if (p && !p.refused) Object.assign(s, { imapHost: p.imap[0], imapPort: p.imap[1], imapSecurity: p.imap[2], smtpHost: p.smtp[0], smtpPort: p.smtp[1], smtpSecurity: p.smtp[2], login: addr })
  else Object.assign(s, { imapHost: 'imap.' + domain, imapPort: 993, imapSecurity: 'ssl', smtpHost: 'smtp.' + domain, smtpPort: 465, smtpSecurity: 'ssl', login: addr })
  // Unbekannter Anbieter: Einstellungen gleich zeigen, die Vorschläge sind nur geraten
  if (!p) open.value = true
}
// Übliche Ports passend zur Verschlüsselung
function sec(kind: 'imap' | 'smtp') {
  touched.value = true
  const s = server.value
  if (kind === 'imap') s.imapPort = s.imapSecurity === 'ssl' ? 993 : 143
  else s.smtpPort = s.smtpSecurity === 'ssl' ? 465 : 587
}
</script>

<template>
  <div v-if="provider && !provider.refused && !edit" class="prow" style="border:0;padding:0 0 10px"><span class="pill ok">{{ provider.name }} erkannt</span></div>
  <p v-if="provider?.refused" class="err" style="margin:0 0 10px">Microsoft-Konten (Outlook, Hotmail) lassen sich nicht einbinden.</p>
  <slot />
  <details class="srv" :open="open" @toggle="open = ($event.target as HTMLDetailsElement).open">
    <summary class="small">{{ edit ? 'Servereinstellungen' : 'Einstellungen von Hand eingeben' }}</summary>
    <div class="row3" style="margin-top:8px">
      <label class="field"><span>Posteingangsserver (IMAP)</span><input v-model="server.imapHost" class="inp" autocomplete="off" spellcheck="false" @input="touched = true" /></label>
      <label class="field"><span>Port</span><input v-model.number="server.imapPort" class="inp" type="number" @input="touched = true" /></label>
      <label class="field"><span>Verschlüsselung</span><select v-model="server.imapSecurity" class="inp" @change="sec('imap')"><option value="ssl">SSL/TLS</option><option value="starttls">STARTTLS</option></select></label>
    </div>
    <div class="row3">
      <label class="field"><span>Postausgangsserver (SMTP)</span><input v-model="server.smtpHost" class="inp" autocomplete="off" spellcheck="false" @input="touched = true" /></label>
      <label class="field"><span>Port</span><input v-model.number="server.smtpPort" class="inp" type="number" @input="touched = true" /></label>
      <label class="field"><span>Verschlüsselung</span><select v-model="server.smtpSecurity" class="inp" @change="sec('smtp')"><option value="ssl">SSL/TLS</option><option value="starttls">STARTTLS</option></select></label>
    </div>
    <label class="field" style="margin-bottom:0"><span>Benutzername</span><input v-model="server.login" class="inp" autocomplete="off" spellcheck="false" @input="touched = true" /></label>
  </details>
</template>
