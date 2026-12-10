<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import Icon from '../components/Icon.vue'
import AppDialog from '../components/AppDialog.vue'
import { api, avStyle, boxStyle, squareJpeg, state, toast } from '../api'
import ServerFields from '../mail/ServerFields.vue'
import { emptyServer, type Provider, type Server } from '../mail/server'

// Alle Postfächer richtet der Admin ein: persönliche je Person (mit Signatur) und gemeinsame.
// Eingeladene, die noch nicht angenommen haben, lassen sich schon vorbereiten; beim Annehmen geht alles auf sie über.
// Single: eingebettet unter „E-Mail-Konten“, nur die eigenen Postfächer und die eigene Signatur
const props = defineProps<{ embedded?: boolean }>()
interface Box { id: number; name: string; address: string; error: string | null; server: Server }
interface Personal extends Box { owner: number | null; invitation: number | null }
interface Shared extends Box { displayName: string; avatar: string | null; members: number[]; invited: number[] }
interface P { key: string; kind: 'm' | 'i'; id: number; name: string; first: string; color: string; avatar: string | null; signature: string }
const boxes = ref<Shared[]>([])
const personal = ref<Personal[]>([])
const people = ref<P[]>([])
const load = async () => {
  const [b, p, w] = await Promise.all([props.embedded ? Promise.resolve([]) : api<Shared[]>('GET', '/api/admin/shared'), api<Personal[]>('GET', '/api/admin/accounts'), api<{ members: any[]; invitations: any[] }>('GET', '/api/admin/workspace')])
  boxes.value = b; personal.value = p
  people.value = [
    ...w.members.filter((m) => !props.embedded || m.id === state.me.id).map((m) => ({ key: 'm' + m.id, kind: 'm' as const, id: m.id, name: m.name, first: m.first, color: m.color, avatar: m.avatar, signature: m.signature ?? '' })),
    ...(props.embedded ? [] : w.invitations).filter((i) => !i.expired).map((i) => ({ key: 'i' + i.id, kind: 'i' as const, id: i.id, name: i.name, first: i.first, color: i.color, avatar: null, signature: i.signature ?? '' })),
  ]
}
onMounted(load)
const cols = (n: number) => (n <= 5 ? n : Math.ceil(n / 2))
const person = (key: string) => people.value.find((p) => p.key === key)
const own = (p: P) => personal.value.filter((a) => (p.kind === 'm' ? a.owner === p.id : a.invitation === p.id))
const base = (p: P) => (p.kind === 'm' ? `/api/admin/members/${p.id}` : `/api/admin/invitations/${p.id}`)
const provider = ref<Provider | null>(null)
// Reiter: persönliche Postfächer je Person, gemeinsame, Signaturen
const tab = ref<'personal' | 'shared' | 'sig'>((sessionStorage.getItem('ws.boxes.tab') as any) || 'personal')
function setTab(t: 'personal' | 'shared' | 'sig') { tab.value = t; sessionStorage.setItem('ws.boxes.tab', t) }
const TABS = computed(() => [['personal', 'Persönlich', personal.value.length], ['shared', 'Gemeinsam', boxes.value.length], ['sig', 'Signaturen', null]] as const)

// Persönliches Postfach
const pe = ref<null | { p: P; id?: number; name: string; address: string; password: string; server: Server; busy: boolean; error: string; del?: boolean }>(null)
function openPersonal(p: P, a?: Personal) {
  provider.value = null
  pe.value = a ? { p, id: a.id, name: a.name, address: a.address, password: '', server: { ...a.server }, busy: false, error: '' }
    : { p, name: own(p).length ? '' : 'Büro', address: '', password: '', server: emptyServer(), busy: false, error: '' }
}
async function savePersonal() {
  const e = pe.value!; e.busy = true; e.error = ''
  try {
    const body = { name: e.name, address: e.address, ...(e.server.imapHost ? e.server : {}), ...(e.password ? { password: e.password } : {}) }
    if (e.id) await api('PATCH', `${base(e.p)}/accounts/${e.id}`, body); else await api('POST', `${base(e.p)}/accounts`, body)
    toast(e.id ? 'Gespeichert' : props.embedded ? 'Postfach eingerichtet' : `Postfach für ${e.p.first} eingerichtet`); pe.value = null; load()
  } catch (x: any) { e.error = x.message } finally { if (pe.value) pe.value.busy = false }
}
async function removePersonal() { const e = pe.value!; await api('DELETE', `${base(e.p)}/accounts/${e.id}`); toast('Entfernt'); pe.value = null; load() }

// Signatur einer Person (gilt für alle ihre Postfächer)
const sig = ref<null | { p: P; text: string; busy: boolean }>(null)
async function saveSig() {
  const s = sig.value!; s.busy = true
  try { await api('PATCH', base(s.p), { signature: s.text }); toast('Gespeichert'); sig.value = null; load() } finally { if (sig.value) sig.value.busy = false }
}

// Gemeinsames Postfach; Zugriff über Schlüssel „m1“ (Person) oder „i3“ (Eingeladene)
const ed = ref<null | { id?: number; avatar: string | null; image: string | null | false; name: string; address: string; password: string; displayName: string; keys: string[]; server: Server; busy: boolean; error: string; del?: boolean }>(null)
const boxKeys = (b: Shared) => [...b.members.map((id) => 'm' + id), ...b.invited.map((id) => 'i' + id)]
function open(b?: Shared) {
  provider.value = null
  ed.value = b ? { id: b.id, avatar: b.avatar, image: null, name: b.name, address: b.address, password: '', displayName: b.displayName, keys: boxKeys(b), server: { ...b.server }, busy: false, error: '' }
    : { avatar: null, image: null, name: '', address: '', password: '', displayName: '', keys: people.value.map((p) => p.key), server: emptyServer(), busy: false, error: '' }
}
function toggle(key: string) { const e = ed.value!; const i = e.keys.indexOf(key); if (i >= 0) e.keys.splice(i, 1); else e.keys.push(key) }
async function save() {
  const e = ed.value!; e.busy = true; e.error = ''
  const ids = (k: 'm' | 'i') => e.keys.filter((x) => x[0] === k).map((x) => Number(x.slice(1)))
  try {
    const body = { name: e.name, address: e.address, displayName: e.displayName, members: ids('m'), invited: ids('i'), ...(e.server.imapHost ? e.server : {}), ...(e.password ? { password: e.password } : {}) }
    const r = e.id ? await api<Shared>('PATCH', `/api/admin/shared/${e.id}`, body) : await api<Shared>('POST', '/api/admin/shared', body)
    if (e.image) await api('POST', `/api/admin/shared/${r.id}/avatar`, { image: e.image })
    else if (e.image === false && e.avatar) await api('DELETE', `/api/admin/shared/${r.id}/avatar`)
    toast(e.id ? 'Gespeichert' : `„${e.name || e.address}“ eingerichtet`); ed.value = null; load()
  } catch (x: any) { e.error = x.message } finally { if (ed.value) ed.value.busy = false }
}
// Bild des Postfachs: wird erst mit „Speichern“ übernommen; false = entfernen
const picker = ref<HTMLInputElement>()
async function pickImage(ev: Event) {
  const file = (ev.target as HTMLInputElement).files?.[0]
  ;(ev.target as HTMLInputElement).value = ''
  if (!file || !ed.value) return
  try { ed.value.image = await squareJpeg(file) } catch { toast('Dieses Bild lässt sich nicht verwenden.') }
}
const edFace = computed(() => { const e = ed.value; return e ? boxStyle(e.image === false ? null : { id: e.id, avatar: e.avatar, data: e.image || null }) : {} })
const edHasImage = computed(() => !!ed.value && (ed.value.image ? true : ed.value.image === false ? false : !!ed.value.avatar))
async function remove() { const e = ed.value!; await api('DELETE', `/api/admin/shared/${e.id}`); toast('Entfernt'); ed.value = null; load() }
</script>

<template>
  <div v-if="!embedded" class="phead"><h2>Postfächer</h2>
    <div class="vseg"><button v-for="[k, label, n] in TABS" :key="k" type="button" :class="{ on: tab === k }" @click="setTab(k)">{{ label }}<span v-if="n" class="vcount">{{ n }}</span></button></div>
  </div>

  <template v-if="embedded || tab === 'personal'">
    <template v-for="p in people" :key="p.key">
      <div v-if="!embedded" class="gt gtp"><span class="avatar sm" :style="avStyle(p)">{{ p.name[0] }}</span>{{ p.name }}<span v-if="p.kind === 'i'" class="pill">Eingeladen</span></div>
      <div class="group">
        <div v-for="a in own(p)" :key="a.id" class="prow go" @click="openPersonal(p, a)">
          <Icon name="inbox" />
          <div class="w">{{ a.name }}<small>{{ a.address }}</small></div>
          <span v-if="a.error" class="pill bad">Anmeldung fehlgeschlagen</span>
          <button type="button" class="btn">Bearbeiten</button><Icon name="next" class="chev" />
        </div>
        <div class="prow"><div class="w"><small v-if="!own(p).length" style="margin:0">{{ p.kind === 'i' ? 'Noch kein Postfach. Es steht bereit, sobald ' + p.first + ' die Einladung annimmt.' : 'Noch kein Postfach' }}</small></div><button type="button" class="btn sug" @click="openPersonal(p)"><Icon name="plus" /> Postfach einrichten …</button></div>
      </div>
    </template>
  </template>

  <div v-else-if="tab === 'shared'" class="group">
    <div v-for="b in boxes" :key="b.id" class="prow go" @click="open(b)">
      <span class="avatar" :style="boxStyle(b)">{{ b.name[0] }}</span>
      <div class="w">{{ b.name }}<small>{{ b.address }} · Absender „{{ b.displayName }}“</small></div>
      <span v-if="b.error" class="pill bad">Anmeldung fehlgeschlagen</span>
      <span class="who big" style="margin:0"><i v-for="k in boxKeys(b)" :key="k" :style="avStyle(person(k))" :title="person(k)?.name">{{ person(k)?.name[0] }}</i></span>
      <button type="button" class="btn">Bearbeiten</button><Icon name="next" class="chev" />
    </div>
    <div v-if="!boxes.length" class="empty" style="height:150px"><Icon name="people" /><b>Noch kein gemeinsames Postfach</b></div>
    <div class="prow"><div class="w"></div><button type="button" class="btn sug" @click="open()"><Icon name="plus" /> Gemeinsames Postfach einrichten …</button></div>
  </div>

  <template v-if="embedded">
    <div v-for="p in people" :key="'s' + p.key" class="group sigcard" style="margin-top:22px">
      <div class="prow go" @click="sig = { p, text: p.signature, busy: false }">
        <div class="w">Signatur<small>Gilt für alle deine Postfächer</small></div>
        <button type="button" class="btn">Ändern …</button><Icon name="next" class="chev" />
      </div>
      <div class="sigbody" :class="{ none: !p.signature }">{{ p.signature || 'Keine Signatur' }}</div>
    </div>
  </template>
  <template v-else-if="tab === 'sig'">
    <p class="small muted" style="margin:0 2px 14px">Die Signatur gilt für alle Postfächer der Person, auch für gemeinsame.</p>
    <div v-for="p in people" :key="p.key" class="group sigcard">
      <div class="prow go" @click="sig = { p, text: p.signature, busy: false }">
        <span class="avatar" :style="avStyle(p)">{{ p.name[0] }}</span>
        <div class="w">Signatur von {{ p.name }}<small v-if="p.kind === 'i'">Eingeladen, gilt ab dem Annehmen</small></div>
        <button type="button" class="btn">Ändern …</button><Icon name="next" class="chev" />
      </div>
      <div class="sigbody" :class="{ none: !p.signature }">{{ p.signature || 'Keine Signatur' }}</div>
    </div>
  </template>

  <!-- Persönliches Postfach -->
  <AppDialog v-if="pe && !pe.del" wide :title="pe.id ? pe.name + ' bearbeiten' : embedded ? 'Postfach einrichten' : 'Postfach für ' + pe.p.first + ' einrichten'" :action="pe.id ? 'Speichern' : 'Einrichten'" :busy="pe.busy" :disabled="!pe.address || (!pe.id && !pe.password) || !!provider?.refused" @close="pe = null" @act="savePersonal">
    <div v-if="pe.error" class="err">{{ pe.error }}</div>
    <div class="row2"><label class="field"><span>Name</span><input v-model="pe.name" class="inp" placeholder="z. B. Büro" /></label>
      <label class="field"><span>E-Mail-Adresse</span><input v-if="!pe.id" v-model="pe.address" class="inp" type="email" /><div v-else class="inp ro">{{ pe.address }}</div></label></div>
    <label class="field"><span>Passwort des Postfachs</span><input v-model="pe.password" class="inp" type="password" autocomplete="new-password" :placeholder="pe.id ? 'Unverändert' : ''" /><small v-if="!embedded" class="help">{{ pe.p.first }} sieht weder Passwort noch Servereinstellungen.</small></label>
    <ServerFields v-model="pe.server" v-model:provider="provider" :address="pe.address" :edit="!!pe.id" />
    <div v-if="pe.id" class="group" style="margin-top:14px"><div class="prow"><div class="w">Postfach entfernen<small>Die Mails beim Anbieter bleiben erhalten.</small></div><button type="button" class="btn dest" @click="pe.del = true">Entfernen …</button></div></div>
  </AppDialog>
  <AppDialog v-if="pe?.del" :title="embedded ? `„${pe.name}“ entfernen?` : `„${pe.name}“ bei ${pe.p.first} entfernen?`" confirm danger action="Entfernen" @close="pe.del = false" @act="removePersonal">
    <p style="margin:0">{{ embedded ? 'Du kannst' : pe.p.first + ' kann' }} das Postfach danach nicht mehr nutzen. Die Mails beim Anbieter bleiben erhalten.</p>
  </AppDialog>

  <!-- Signatur -->
  <AppDialog v-if="sig" :title="embedded ? 'Signatur' : 'Signatur von ' + sig.p.first" action="Speichern" :busy="sig.busy" @close="sig = null" @act="saveSig">
    <label class="field" style="margin-bottom:0"><span>Signatur unter E-Mails</span><textarea v-model="sig.text" class="inp" rows="5" maxlength="4000"></textarea><small class="help">{{ embedded ? 'Gilt für alle deine Postfächer.' : 'Gilt für alle Postfächer von ' + sig.p.first + ', auch für gemeinsame.' }}</small></label>
  </AppDialog>

  <!-- Gemeinsames Postfach -->
  <AppDialog v-if="ed && !ed.del" wide :title="ed.id ? ed.name + ' bearbeiten' : 'Gemeinsames Postfach einrichten'" :action="ed.id ? 'Speichern' : 'Einrichten'" :busy="ed.busy" :disabled="!ed.address || (!ed.id && !ed.password) || !!provider?.refused" @close="ed = null" @act="save">
    <div v-if="ed.error" class="err">{{ ed.error }}</div>
    <div class="row2"><label class="field"><span>Name</span><input v-model="ed.name" class="inp" placeholder="z. B. Info" /></label>
      <label class="field"><span>E-Mail-Adresse</span><input v-if="!ed.id" v-model="ed.address" class="inp" type="email" /><div v-else class="inp ro">{{ ed.address }}</div></label></div>
    <div class="row2"><label class="field"><span>Passwort des Postfachs</span><input v-model="ed.password" class="inp" type="password" autocomplete="new-password" :placeholder="ed.id ? 'Unverändert' : ''" /></label>
      <label class="field"><span>Absendername</span><input v-model="ed.displayName" class="inp" /><small class="help">Absender: „{{ state.me.name }} · {{ ed.displayName }}“</small></label></div>
    <ServerFields v-model="ed.server" v-model:provider="provider" :address="ed.address" :edit="!!ed.id" />
    <div class="field" style="margin-top:14px"><span>Wer hat Zugriff?</span><div class="wsel wselp" :class="{ many: people.length > 3 }" :style="{ '--n': cols(people.length) }">
      <button v-for="p in people" :key="p.key" type="button" :class="{ on: ed.keys.includes(p.key) }" :title="p.kind === 'i' ? 'Eingeladen' : ''" @click="toggle(p.key)"><i class="av" :style="avStyle(p)">{{ p.name[0] }}</i>{{ p.first }}<Icon v-if="ed.keys.includes(p.key)" name="check" /></button>
    </div></div>
    <div class="group" style="margin-top:14px"><div class="prow"><span class="avatar" :style="edFace">{{ (ed.name || ed.address || '?')[0] }}</span><div class="w">Bild<small>Erscheint beim Wechseln der Postfächer</small></div>
      <button v-if="edHasImage" type="button" class="ib" title="Bild entfernen" @click="ed.image = false"><Icon name="trash" /></button>
      <button type="button" class="btn" @click="picker?.click()">{{ edHasImage ? 'Bild ändern …' : 'Bild hinzufügen …' }}</button>
      <input ref="picker" type="file" accept="image/*" hidden @change="pickImage" /></div>
      <div v-if="ed.id" class="prow"><div class="w">Postfach entfernen<small>Die Mails beim Anbieter bleiben erhalten.</small></div><button type="button" class="btn dest" @click="ed.del = true">Entfernen …</button></div></div>
  </AppDialog>
  <AppDialog v-if="ed?.del" :title="`„${ed.name}“ entfernen?`" confirm danger action="Entfernen" @close="ed.del = false" @act="remove">
    <p style="margin:0">Niemand im Workspace hat danach noch Zugriff. Die Mails beim Anbieter bleiben erhalten.</p>
  </AppDialog>
</template>
