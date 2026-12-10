<script setup lang="ts">
import { onMounted, ref } from 'vue'
import Icon from '../components/Icon.vue'
import AppDialog from '../components/AppDialog.vue'
import { api, avStyle, squareJpeg, state, toast, when } from '../api'
import IconButton from '../components/IconButton.vue'
import { createPasskey, passkeysSupported } from '../webauthn'

interface Sess { id: string; device: string; mobile: boolean; current: boolean; remember: boolean; lastSeen: string; since: string }
interface Ev { event: string; detail: string; device: string; at: string }
const data = ref<null | { login: string; totp: boolean; backupCodes: number; sessions: Sess[]; events: Ev[] }>(null)
const load = async () => { [data.value, keys.value] = await Promise.all([api('GET', '/api/account'), api('GET', '/api/account/passkeys')]) }

// Passkeys
interface Key { id: number; name: string; created: string; used: string | null }
const keys = ref<Key[]>([])
const pk = ref<null | { name: string; busy: boolean; error: string }>(null)
const pkDel = ref<Key | null>(null)
const supported = passkeysSupported()
function guessName() { const u = navigator.userAgent; return /iPhone/.test(u) ? 'iPhone' : /iPad/.test(u) ? 'iPad' : /Android/.test(u) ? 'Android' : /Mac/.test(u) ? 'Mac' : /Windows/.test(u) ? 'Windows' : /Linux/.test(u) ? 'Linux' : 'Passkey' }
async function addKey() {
  const p = pk.value!; p.busy = true; p.error = ''
  try {
    const o = await api('POST', '/api/account/passkeys/options')
    const response = await createPasskey(o)
    await api('POST', '/api/account/passkeys', { name: p.name, response })
    pk.value = null; toast('Passkey eingerichtet'); load()
  } catch (e: any) { p.error = e?.name === 'NotAllowedError' ? 'Abgebrochen.' : e?.name === 'InvalidStateError' ? 'Auf diesem Gerät gibt es schon einen Passkey für dich.' : e.message || 'Das hat nicht geklappt.'; p.busy = false }
}
async function removeKey() {
  try { await api('DELETE', `/api/account/passkeys/${pkDel.value!.id}`); toast('Passkey entfernt'); load() } catch (e: any) { toast(e.message) } finally { pkDel.value = null }
}
onMounted(load)

// Protokoll in Alltagssprache; detail ist meist ein Name, eine Adresse oder der Name eines Passkeys
const EVENTS: Record<string, string | ((d: string) => string)> = {
  login: 'Angemeldet', login_code_failed: 'Anmeldung mit falschem Code versucht', password_changed: 'Passwort geändert',
  backup_codes_renewed: 'Neue Notfallcodes erstellt', logout_everywhere: 'Auf allen anderen Geräten abgemeldet',
  invitation_accepted: 'Zugang eingerichtet', access_reset_done: 'Zugang neu eingerichtet', workspace_team: 'Auf Team umgestellt',
  passkey_added: (d) => (d ? `Passkey „${d}“ hinzugefügt` : 'Passkey hinzugefügt'), passkey_removed: (d) => (d ? `Passkey „${d}“ entfernt` : 'Passkey entfernt'),
  workspace_settings: (d) => ({ accent: 'Farbe des Workspace geändert', holidayState: 'Bundesland für die Feiertage geändert', retentionYears: 'Aufbewahrung der Daten geändert', name: 'Name des Workspace geändert' })[d] ?? 'Einstellungen des Workspace geändert',
  signature_updated: (d) => (d === state.me.name ? 'Deine Signatur geändert' : `Signatur von ${d} geändert`),
  invitation_created: (d) => `${d} eingeladen`, invitation_removed: (d) => `Einladung für ${d} zurückgezogen`,
  member_updated: (d) => (d === state.me.name ? 'Deine Angaben geändert' : `Angaben von ${d} geändert`), access_reset: (d) => `Zugang von ${d} zurückgesetzt`, member_removed: (d) => `${d} aus dem Workspace entfernt`,
  shared_created: (d) => `Gemeinsames Postfach ${d} eingerichtet`, shared_removed: (d) => `Gemeinsames Postfach ${d} entfernt`,
  account_protected: (d) => (d === state.me.name ? 'Postfach für dich eingerichtet' : `Postfach für ${d} eingerichtet`), account_removed: (d) => `Postfach ${d} entfernt`,
}
const say = (e: Ev) => { const t = EVENTS[e.event]; return typeof t === 'function' ? t(e.detail) : t ?? 'Änderung im Workspace' }

// Passwort ändern
const pw = ref<null | { current: string; next: string; again: string; error: string; busy: boolean }>(null)
async function savePw() {
  const p = pw.value!
  if (p.next.length < 12) { p.error = 'Das neue Passwort braucht mindestens 12 Zeichen.'; return }
  if (p.next !== p.again) { p.error = 'Die Passwörter stimmen nicht überein.'; return }
  p.busy = true
  try { await api('POST', '/api/account/password', { current: p.current, new: p.next }); pw.value = null; toast('Passwort geändert'); load() }
  catch (e) { p.error = (e as Error).message; p.busy = false }
}

// Notfallcodes
const codes = ref<null | { list: string[] | null; saved: boolean; busy: boolean }>(null)
async function newCodes() {
  codes.value!.busy = true
  const r = await api<{ codes: string[] }>('POST', '/api/account/backup-codes')
  codes.value = { list: r.codes, saved: false, busy: false }
  load()
}
function download(list: string[]) {
  const a = document.createElement('a')
  a.href = URL.createObjectURL(new Blob([list.join('\n') + '\n'], { type: 'text/plain' }))
  a.download = 'notfallcodes.txt'; a.click()
}

const printPage = () => window.print()

// Eigenes Bild
const picker = ref<HTMLInputElement>()
const picBusy = ref(false)
async function pickImage(ev: Event) {
  const file = (ev.target as HTMLInputElement).files?.[0]
  ;(ev.target as HTMLInputElement).value = ''
  if (!file) return
  picBusy.value = true
  try {
    const image = await squareJpeg(file).catch(() => { throw new Error('Dieses Bild lässt sich nicht verwenden.') })
    const r = await api<{ avatar: string }>('POST', '/api/account/avatar', { image })
    state.me.avatar = r.avatar
    toast('Bild gespeichert')
  } catch (e: any) { toast(e.message) } finally { picBusy.value = false }
}
async function removeImage() {
  await api('DELETE', '/api/account/avatar')
  state.me.avatar = null
  toast('Bild entfernt')
}
async function logoutOne(s: Sess) { await api('DELETE', '/api/account/sessions/' + s.id); toast(`${s.device} abgemeldet`); load() }
async function logoutAll() { await api('DELETE', '/api/account/sessions'); toast('Auf allen anderen Geräten abgemeldet'); load() }
</script>

<template>
  <h2>Mein Zugang</h2>
  <template v-if="data">
    <div class="group">
      <div class="prow go" @click="!picBusy && picker?.click()"><span class="avatar" :style="avStyle(state.me)">{{ state.me.name[0] }}</span><div class="w">{{ state.me.name }}<small>{{ state.me.role === 'admin' ? 'Admin' : 'Mitglied' }}<span class="m-only"> · {{ state.me.avatar ? 'Bild ändern' : 'Bild hinzufügen' }}</span></small></div>
        <IconButton v-if="state.me.avatar" icon="trash" title="Bild entfernen" @click.stop="removeImage" />
        <button class="btn" type="button" :disabled="picBusy">{{ state.me.avatar ? 'Bild ändern …' : 'Bild hinzufügen …' }}</button><Icon name="next" class="chev" />
        <input ref="picker" type="file" accept="image/*" hidden @click.stop @change="pickImage">
      </div>
      <div class="prow go" @click="pw = { current: '', next: '', again: '', error: '', busy: false }"><Icon name="lock" /><div class="w">Passwort</div><button class="btn" type="button">Ändern …</button><Icon name="next" class="chev" /></div>
    </div>
    <div class="gt">Zwei-Faktor</div>
    <div class="group">
      <div v-if="data.totp" class="prow"><Icon name="shield" /><div class="w">Authenticator-App<small>eingerichtet</small></div></div>
      <div v-for="k in keys" :key="k.id" class="prow"><Icon name="key" /><div class="w">{{ k.name }}<small>Passkey · {{ k.used ? 'zuletzt ' + when(k.used) : 'eingerichtet ' + when(k.created) }}</small></div><button class="btn" type="button" @click="pkDel = k">Entfernen …</button></div>
      <div v-if="supported" class="prow go" @click="pk = { name: guessName(), busy: false, error: '' }"><Icon name="key" /><div class="w">Passkey hinzufügen<small>Anmelden mit Fingerabdruck, Gesicht oder Geräte-PIN</small></div><button class="btn" type="button">Hinzufügen …</button><Icon name="next" class="chev" /></div>
      <div class="prow go" @click="codes = { list: null, saved: false, busy: false }"><Icon name="note" /><div class="w">Notfallcodes<small>{{ data.backupCodes }} von 10 übrig</small></div><button class="btn" type="button">Neue erzeugen …</button><Icon name="next" class="chev" /></div>
    </div>
    <div class="gt">Angemeldet</div>
    <div class="group">
      <div v-for="s in data.sessions" :key="s.id" class="prow">
        <Icon :name="s.mobile ? 'phone' : 'desktop'" />
        <div class="w">{{ s.device }}{{ s.current ? ' · dieses Gerät' : '' }}<small>{{ s.current ? 'gerade eben' : (s.remember ? 'angemeldet bleiben · ' : '') + 'zuletzt ' + when(s.lastSeen) }}</small></div>
        <button v-if="!s.current" class="btn" type="button" @click="logoutOne(s)">Abmelden</button>
      </div>
      <div class="prow"><div class="w"></div><button class="btn" type="button" :disabled="data.sessions.length < 2" @click="logoutAll">Überall abmelden</button></div>
    </div>
    <div class="gt">Letzte Ereignisse</div>
    <div class="group">
      <div v-for="(e, i) in data.events" :key="i" class="prow"><div class="w">{{ say(e) }}<small>{{ when(e.at) }} · {{ e.device }}</small></div><span v-if="e.event === 'login_code_failed'" class="pill warn">Hinweis</span></div>
      <div v-if="!data.events.length" class="prow"><div class="w"><small style="margin:0">Noch keine Ereignisse</small></div></div>
    </div>
  </template>

  <AppDialog v-if="pw" title="Passwort ändern" action="Speichern" :busy="pw.busy" @close="pw = null" @act="savePw">
    <div v-if="pw.error" class="err">{{ pw.error }}</div>
    <label class="field"><span>Bisheriges Passwort</span><input v-model="pw.current" class="inp" type="password" autocomplete="current-password"></label>
    <label class="field"><span>Neues Passwort</span><input v-model="pw.next" class="inp" type="password" autocomplete="new-password"><small class="help">Mindestens 12 Zeichen.</small></label>
    <label class="field" style="margin-bottom:0"><span>Neues Passwort wiederholen</span><input v-model="pw.again" class="inp" type="password" autocomplete="new-password"></label>
  </AppDialog>

  <AppDialog v-if="pk" title="Passkey hinzufügen" action="Weiter" :busy="pk.busy" :disabled="!pk.name.trim()" @close="pk = null" @act="addKey">
    <div v-if="pk.error" class="err">{{ pk.error }}</div>
    <label class="field"><span>Name</span><input v-model="pk.name" class="inp" maxlength="60" /></label>
  </AppDialog>
  <AppDialog v-if="pkDel" :title="`„${pkDel.name}“ entfernen?`" confirm danger action="Entfernen" @close="pkDel = null" @act="removeKey">
    <p style="margin:0">Mit diesem Passkey kannst du dich danach nicht mehr anmelden.</p>
  </AppDialog>
  <AppDialog v-if="codes && !codes.list" title="Neue Notfallcodes erzeugen?" confirm action="Neue erzeugen" :busy="codes.busy" @close="codes = null" @act="newCodes">
    <p style="margin:0">Die bisherigen Codes gelten danach nicht mehr.</p>
  </AppDialog>
  <AppDialog v-if="codes && codes.list" title="Notfallcodes" action="Fertig" :disabled="!codes.saved" @close="codes.saved && (codes = null)" @act="codes = null">
    <p class="alead" style="margin-top:0">Jeder Code gilt nur einmal.</p>
    <div class="codes"><span v-for="c in codes.list" :key="c">{{ c }}</span></div>
    <div class="row2" style="margin-bottom:14px"><button class="btn" type="button" @click="download(codes.list)">Herunterladen</button><button class="btn" type="button" @click="printPage">Drucken</button></div>
    <label class="cbox"><input v-model="codes.saved" type="checkbox"> <span>Ich habe die Codes sicher abgelegt</span></label>
  </AppDialog>
</template>
