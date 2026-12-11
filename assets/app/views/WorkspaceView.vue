<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import AppDialog from '../components/AppDialog.vue'
import Icon from '../components/Icon.vue'
import Swatches from '../components/Swatches.vue'
import { api, avStyle, state, toast, when } from '../api'

interface M { id: number; name: string; first: string; login: string; color: string; role: 'admin' | 'user'; lastActive: string | null; avatar: string | null }
interface Inv { id: number; name: string; color: string; expiresAt: string; expired: boolean }
interface Shrink { notes: number; contacts: number }
interface W { single: boolean; lastOther: boolean; shrinkInvitation: Shrink | null; shrinkMembers: Record<string, Shrink>; name: string; accent: string; accents: string[]; themeCss: string; holidayState: string; retentionYears: number; states: string[]; colors: string[]; maxPeople: number; members: M[]; invitations: Inv[] }
const w = ref<W | null>(null)
const load = async () => { w.value = await api<W>('GET', '/api/admin/workspace'); state.single = w.value.single }
onMounted(load)

const used = computed(() => (w.value ? w.value.members.length + w.value.invitations.filter((i) => !i.expired).length : 0))
const full = computed(() => !!w.value && used.value >= w.value.maxPeople)
const admins = computed(() => w.value?.members.filter((m) => m.role === 'admin').length ?? 0)
const date = (iso: string) => new Date(iso).toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' })

// Einladen
const inv = ref<null | { name: string; color: string; role: 'user' | 'admin'; error: string; busy: boolean; link?: string }>(null)
function openInvite() {
  const taken = new Set([...w.value!.members.map((m) => m.color), ...w.value!.invitations.map((i) => i.color)])
  inv.value = { name: '', color: w.value!.colors.find((c) => !taken.has(c)) || w.value!.colors[1], role: 'user', error: '', busy: false }
}
async function sendInvite() {
  const i = inv.value!
  if (!i.name.trim()) { i.error = 'Bitte gib einen Namen ein.'; return }
  i.busy = true
  try { const r = await api<{ link: string }>('POST', '/api/admin/invitations', { name: i.name, color: i.color, role: i.role }); i.link = r.link; i.busy = false; load() }
  catch (e) { i.error = (e as Error).message; i.busy = false }
}
// Bleibt danach nur eine Person, wird vorher entschieden, was mit Geteiltem passiert
const shared = ref<'keep' | 'delete'>('keep')
const shrinkText = (q: Shrink) => [q.notes ? `${q.notes} geteilte ${q.notes === 1 ? 'Notiz' : 'Notizen'}` : '', q.contacts ? `${q.contacts} gemeinsame ${q.contacts === 1 ? 'Kontakt' : 'Kontakte'}` : ''].filter(Boolean).join(' und ')
const unInv = ref<Inv | null>(null)
function askUninvite(x: Inv) { if (w.value!.lastOther) { shared.value = 'keep'; unInv.value = x } else uninvite(x) }
async function uninvite(x: Inv) { await api('DELETE', `/api/admin/invitations/${x.id}?shared=${shared.value}`); unInv.value = null; toast(`Einladung für ${x.name} zurückgezogen`); load() }
const copy = (t: string) => { navigator.clipboard?.writeText(t); toast('Link kopiert') }

// Bearbeiten, zurücksetzen, entfernen
const edit = ref<null | { m: M; name: string; color: string; role: 'user' | 'admin'; error: string; busy: boolean; confirm?: 'reset' | 'remove'; link?: string }>(null)
const onlyAdmin = computed(() => !!edit.value && edit.value.m.role === 'admin' && admins.value <= 1)
function openEdit(m: M) { edit.value = { m, name: m.name, color: m.color, role: m.role, error: '', busy: false } }

// Gemeinsame Termine beim Entfernen weitergeben
const heirCount = ref(0)
const heir = ref(0)
async function askRemove() { const e = edit.value!; heirCount.value = (await api<{ count: number }>('GET', `/api/admin/members/${e.m.id}/shared-events`)).count; heir.value = state.me.id; shared.value = 'keep'; e.confirm = 'remove' }
async function saveEdit() {
  const e = edit.value!
  e.busy = true
  try { await api('PATCH', '/api/admin/members/' + e.m.id, { name: e.name, color: e.color, role: e.role }); edit.value = null; toast('Gespeichert'); load() }
  catch (x) { e.error = (x as Error).message; e.busy = false }
}
async function doReset() { const e = edit.value!; const r = await api<{ link: string }>('POST', `/api/admin/members/${e.m.id}/reset`); e.confirm = undefined; e.link = r.link }
async function doRemove() {
  const e = edit.value!
  try { await api('DELETE', `/api/admin/members/${e.m.id}?takeover=${heir.value}&shared=${shared.value}`); toast(`${e.m.first} entfernt`); edit.value = null; load() }
  catch (x) { e.error = (x as Error).message; e.confirm = undefined }
}


// Farbe des Workspace: Vorschläge oder eigene Farbe; der Server sorgt für lesbare Abstufungen
async function setAccent(c: string) {
  w.value = await api<W>('PUT', '/api/admin/settings', { accent: c })
  let st = document.getElementById('ws-theme')
  if (!st) { st = document.createElement('style'); st.id = 'ws-theme'; document.head.appendChild(st) }
  st.textContent = w.value.themeCss
  toast('Farbe gespeichert')
}
const ownAccent = computed(() => !!w.value && !w.value.accents.includes(w.value.accent))
// Feiertage und Aufbewahrung
const hol = ref(false)
async function setState(s: string) { w.value = await api<W>('PUT', '/api/admin/settings', { holidayState: s }); hol.value = false; toast(s ? `Feiertage für ${s}` : 'Nur bundesweite Feiertage') }
async function setRetention(y: string) { w.value = await api<W>('PUT', '/api/admin/settings', { retentionYears: Number(y) }); toast('Gespeichert') }
</script>

<template>
  <h2>Workspace</h2>
  <template v-if="w">
    <div class="seats">
      <i v-for="n in w.maxPeople" :key="n" :class="n <= w.members.length ? 'on' : n <= used ? 'inv' : ''"></i>
      <span><b>{{ used }} von {{ w.maxPeople }}</b> Plätzen belegt<template v-if="w.invitations.length"> · {{ w.invitations.length }} eingeladen</template></span>
    </div>
    <div class="group">
      <div v-for="m in w.members" :key="m.id" class="prow go" @click="openEdit(m)">
        <span class="avatar" :style="avStyle(m)">{{ m.name[0] }}</span>
        <div class="w">{{ m.name }}{{ m.id === state.me.id ? ' (du)' : '' }}<small><span class="d-only">{{ m.login }} · zuletzt aktiv </span><span class="m-only">{{ m.role === 'admin' ? 'Admin' : 'Mitglied' }} · </span>{{ when(m.lastActive) }}</small></div>
        <span class="pill d-only" :class="{ ok: m.role === 'admin' }">{{ m.role === 'admin' ? 'Admin' : 'Mitglied' }}</span>
        <button class="btn" type="button">Bearbeiten</button><Icon name="next" class="chev" />
      </div>
      <div v-for="i in w.invitations" :key="'i' + i.id" class="prow">
        <span class="avatar" :style="{ background: i.color }">{{ i.name[0] }}</span>
        <div class="w">{{ i.name }}<small>{{ i.expired ? 'Link abgelaufen' : 'Link gilt bis ' + date(i.expiresAt) }}</small></div>
        <span class="pill">Eingeladen</span>
        <button class="btn" type="button" @click="askUninvite(i)">Zurückziehen</button>
      </div>
      <div class="prow">
        <div class="w"><small v-if="full" style="margin:0">Der Workspace ist voll ({{ w.maxPeople }} von {{ w.maxPeople }}). Entferne jemanden oder eine Einladung, um Platz zu schaffen.</small></div>
        <button class="btn sug" type="button" :disabled="full" @click="openInvite"><Icon name="plus" /> Nutzer einladen …</button>
      </div>
    </div>
  </template>
  <template v-if="w">
    <div class="gt">Farbe</div>
    <div class="group"><div class="prow wrapm"><div class="w">Farbe des Workspace<small>Für Buttons und Markierungen</small></div>
      <div class="accents">
        <button v-for="c in w.accents" :key="c" type="button" class="sw-c" :class="{ on: w.accent === c }" :style="{ background: c }" :title="c" :aria-label="c" @click="setAccent(c)"><Icon v-if="w.accent === c" name="check" /></button>
        <label class="sw-c sw-own" :class="{ on: ownAccent }" title="Eigene Farbe" :style="ownAccent ? { background: w.accent } : {}"><Icon v-if="ownAccent" name="check" /><input type="color" :value="w.accent" aria-label="Eigene Farbe" @change="setAccent(($event.target as HTMLInputElement).value)"></label>
      </div></div></div>
    <div class="gt">Feiertage</div>
    <div class="group" data-holiday><div class="prow go" @click="hol = true"><div class="w">Bundesland<small>{{ w.holidayState || 'Nur bundesweite Feiertage' }}</small></div><button class="btn" type="button">Ändern …</button><Icon name="next" class="chev" /></div></div>
    <div class="gt">Aufbewahrung</div>
    <div class="group"><div class="prow"><div class="w">Vergangener Urlaub und Homeoffice</div>
      <select class="inp" :value="w.retentionYears" @change="setRetention(($event.target as HTMLSelectElement).value)"><option v-for="y in [2, 3, 4, 5]" :key="y" :value="y">{{ y }} Jahre</option></select></div></div>
  </template>

  <!-- Einladen -->
  <AppDialog v-if="inv && !inv.link" title="Nutzer einladen" action="Einladung erstellen" :busy="inv.busy" @close="inv = null" @act="sendInvite">
    <div v-if="inv.error" class="err">{{ inv.error }}</div>
    <label class="field"><span>Name</span><input v-model="inv.name" class="inp" maxlength="80" autofocus></label>
    <div class="field"><span>Farbe im Kalender</span><Swatches v-model="inv.color" :colors="w!.colors" /></div>
    <div class="field"><span>Rolle</span><div class="vseg"><button type="button" :class="{ on: inv.role === 'user' }" @click="inv.role = 'user'">Mitglied</button><button type="button" :class="{ on: inv.role === 'admin' }" @click="inv.role = 'admin'">Admin</button></div></div>
    <p class="small muted" style="margin:0">Benutzername, Passwort und Zwei-Faktor richtet die Person selbst ein.</p>
  </AppDialog>
  <AppDialog v-if="inv && inv.link" :title="'Einladung für ' + inv.name" action="Fertig" @close="inv = null" @act="inv = null">
    <p class="small" style="margin-top:0">Schick diesen Link an {{ inv.name }}. Er gilt 7 Tage und lässt sich nur einmal nutzen.</p>
    <div class="inp mono small" style="display:flex;gap:8px;align-items:center"><span style="flex:1;overflow:hidden;text-overflow:ellipsis">{{ inv.link }}</span><button class="ib" type="button" title="Kopieren" @click="copy(inv.link)"><Icon name="copy" /></button></div>
  </AppDialog>

  <!-- Bearbeiten -->
  <AppDialog v-if="edit && !edit.confirm && !edit.link" wide :title="edit.m.name + ' bearbeiten'" action="Speichern" :busy="edit.busy" @close="edit = null" @act="saveEdit">
    <div v-if="edit.error" class="err">{{ edit.error }}</div>
    <div class="row2"><label class="field"><span>Name</span><input v-model="edit.name" class="inp" maxlength="80"></label>
      <div class="field"><span>Farbe im Kalender</span><Swatches v-model="edit.color" :colors="w!.colors" /></div></div>
    <div v-if="!w!.single" class="field"><span>Rolle</span><div class="vseg"><button type="button" :class="{ on: edit.role === 'user' }" :disabled="onlyAdmin" @click="edit.role = 'user'">Mitglied</button><button type="button" :class="{ on: edit.role === 'admin' }" @click="edit.role = 'admin'">Admin</button></div>
      <small v-if="onlyAdmin" class="help">{{ edit.m.first }} ist der einzige Admin. Mach zuerst jemand anderen zum Admin.</small></div>
    <div v-if="!w!.single" class="gt">Zugang</div>
    <div v-if="!w!.single" class="group">
      <div class="prow"><div class="w">Zugang zurücksetzen<small>{{ edit.m.first }} bekommt einen neuen Link, um Passwort und Zwei-Faktor neu einzurichten. Die Daten bleiben erhalten.</small></div><button class="btn" type="button" @click="edit.confirm = 'reset'">Zurücksetzen …</button></div>
      <div v-if="edit.m.id !== state.me.id" class="prow"><div class="w">Nutzer entfernen<small>{{ onlyAdmin ? 'Der einzige Admin kann nicht entfernt werden.' : edit.m.first + ' kann sich danach nicht mehr anmelden.' }}</small></div><button class="btn dest" type="button" :disabled="onlyAdmin" @click="askRemove">Entfernen …</button></div>
    </div>
  </AppDialog>
  <AppDialog v-if="edit && edit.confirm === 'reset'" :title="'Zugang von ' + edit.m.first + ' zurücksetzen?'" confirm action="Zurücksetzen" @close="edit.confirm = undefined" @act="doReset">
    <p style="margin:0">{{ edit.m.first }} wird überall abgemeldet und richtet Passwort und Zwei-Faktor über einen neuen Link neu ein.</p>
  </AppDialog>
  <AppDialog v-if="edit && edit.link" :title="'Link für ' + edit.m.first" action="Fertig" @close="edit = null; load()" @act="edit = null; load()">
    <p class="small" style="margin-top:0">Schick diesen Link an {{ edit.m.first }}. Er gilt 7 Tage und lässt sich nur einmal nutzen.</p>
    <div class="inp mono small" style="display:flex;gap:8px;align-items:center"><span style="flex:1;overflow:hidden;text-overflow:ellipsis">{{ edit.link }}</span><button class="ib" type="button" title="Kopieren" @click="copy(edit.link)"><Icon name="copy" /></button></div>
  </AppDialog>
  <AppDialog v-if="edit && edit.confirm === 'remove'" :title="edit.m.first + ' entfernen?'" confirm danger action="Entfernen" @close="edit.confirm = undefined" @act="doRemove">
    <p style="margin-top:0">{{ edit.m.first }} kann sich danach nicht mehr anmelden.</p>
    <label v-if="heirCount" class="field"><span>Gemeinsame Termine von {{ edit.m.first }} übernimmt</span><select v-model="heir" class="inp"><option v-for="m in w!.members.filter((x) => x.id !== edit!.m.id)" :key="m.id" :value="m.id">{{ m.name }}{{ m.id === state.me.id ? ' (du)' : '' }}</option></select></label>
    <template v-if="w!.lastOther">
      <div v-if="w!.shrinkMembers[edit.m.id]" class="field"><span>{{ shrinkText(w!.shrinkMembers[edit.m.id]) }}</span><div class="vseg"><button type="button" :class="{ on: shared === 'keep' }" @click="shared = 'keep'">Übernehmen</button><button type="button" :class="{ on: shared === 'delete' }" @click="shared = 'delete'">Löschen</button></div></div>
      <p class="small" style="margin-top:0">Danach bist du allein im Workspace. Gemeinsame Postfächer werden abgeschaltet.</p>
    </template>
    <ul class="small" style="padding-left:18px;margin:0"><li>Die Daten von {{ edit.m.first }} werden aus dem Workspace gelöscht. Die nächtliche Sicherung enthält sie noch 30 Tage.</li><li>Die Mails beim Mail-Anbieter bleiben unberührt.</li></ul>
  </AppDialog>

  <AppDialog v-if="unInv" :title="'Einladung für ' + unInv.name + ' zurückziehen?'" confirm danger action="Zurückziehen" @close="unInv = null" @act="uninvite(unInv)">
    <div v-if="w!.shrinkInvitation" class="field"><span>{{ shrinkText(w!.shrinkInvitation) }}</span><div class="vseg"><button type="button" :class="{ on: shared === 'keep' }" @click="shared = 'keep'">Übernehmen</button><button type="button" :class="{ on: shared === 'delete' }" @click="shared = 'delete'">Löschen</button></div></div>
    <p class="small" style="margin:0">Danach bist du allein im Workspace. Gemeinsame Postfächer werden abgeschaltet.</p>
  </AppDialog>

  <!-- Feiertage -->
  <AppDialog v-if="hol" title="Feiertage" @close="hol = false">
    <div class="wsel landsel">
      <button type="button" class="all" :class="{ on: !w!.holidayState }" @click="setState('')">Nur bundesweite Feiertage<Icon v-if="!w!.holidayState" name="check" /></button>
      <button v-for="s in w!.states" :key="s" type="button" :class="{ on: w!.holidayState === s }" @click="setState(s)">{{ s }}<Icon v-if="w!.holidayState === s" name="check" /></button>
    </div>
  </AppDialog>
</template>
