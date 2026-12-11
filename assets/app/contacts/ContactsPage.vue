<script setup lang="ts">
import { faceFor, loadPeople, team, type Person } from '../people'
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { spot } from '../search'
import IconButton from '../components/IconButton.vue'
import AppDialog from '../components/AppDialog.vue'
import { api, ApiError, avStyle, state, toast, when, pref } from '../api'
import { sampleContacts, tourOn } from '../sample'
import { colorFor, mail, openHit, shortDate } from '../mail/store'
import { cal } from '../cal/store'

interface Contact { id: number; name: string; firstName: string; lastName: string; company: string; address: string; phone: string; birthday: string; note: string; shared: boolean; auto: boolean; source: string; bdayShow: boolean; by: number | null; byName: string | null; at: string; dup: null | { id: number; fields: string[]; values: Record<string, string> } }
const FIELDS: Record<string, string> = { firstName: 'Vorname', lastName: 'Nachname', company: 'Firma', phone: 'Telefon', birthday: 'Geburtstag', note: 'Notiz' }
const router = useRouter()
const route = useRoute()
const list = ref<Contact[]>([])
// Single: alle Kontakte sind privat, kein Filter
const filter = ref<'all' | 'shared' | 'mine'>(state.single ? 'all' : (pref.get('ws.contacts.filter') as any) || 'all')
const load = async () => { list.value = await api<Contact[]>('GET', '/api/contacts'); if (tourOn() && !list.value.length) list.value = sampleContacts(); if (selId.value && !list.value.some((c) => c.id === selId.value)) selId.value = null }

// Auswahl rechts: Angaben, letzte Mails, nächste Termine
const selId = ref<number | null>(null)
const sel = computed(() => list.value.find((c) => c.id === selId.value) ?? null)
// Wer den Kontakt sieht, als Avatare wie bei Notizen: gemeinsam alle (ich zuerst), privat nur ich
const seenBy = computed(() => {
  const me = team.find((p) => p.id === state.me.id)
  const l = (sel.value?.shared ? [...(me ? [me] : []), ...team.filter((p) => p.id !== state.me.id)] : me ? [me] : []) as Person[]
  return { faces: l.slice(0, l.length > 4 ? 3 : 4), more: l.length > 4 ? l.length - 3 : 0 }
})
// Unter dem Namen wie bei Notizen: Firma und wer zuletzt geändert hat
const heroMeta = computed(() => {
  const c = sel.value; if (!c) return ''
  const by = c.shared && c.byName ? `Geändert von ${c.by === state.me.id ? 'dir' : c.byName} · ${when(c.at)}` : c.shared && c.source ? `Aus dem gemeinsamen Postfach „${c.source}“` : ''
  return [c.company && c.company !== c.name ? c.company : '', by].filter(Boolean).join(' · ')
})
interface DMail { account: number; accountName: string; folder: string; special: string; thread: string; uids: number[]; uid: number; subject: string; from: string; fromAddr: string; to: { name: string; addr: string }[]; date: string; seen: boolean; att: boolean; count: number; unreadCount: number; messageId: string; references: string[] }
interface DEvent { id: number; occ: string; title: string; start: string; allDay: boolean; past?: boolean }
const details = ref<null | { mails: DMail[]; events: DEvent[] }>(null)
const loadingDetails = ref(false)
let dseq = 0
async function pick(c: Contact) {
  selId.value = c.id; details.value = null; loadingDetails.value = true
  const n = ++dseq
  try { const d = await api<{ mails: DMail[]; events: DEvent[] }>('GET', `/api/contacts/${c.id}/details`); if (n === dseq) details.value = d } catch { if (n === dseq) details.value = { mails: [], events: [] } } finally { if (n === dseq) loadingDetails.value = false }
}
function openMail(m: DMail) { router.push('/mail'); openHit(m.account, { ...m, preview: '', cc: [], thread: m.thread } as any) }
function openEvent(e: DEvent) { cal.anchor = new Date(e.occ + 'T12:00'); cal.pendingOpen = { id: e.id, occ: e.occ }; router.push('/kalender') }
const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember']
const WDL = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag']
/** Nächster Geburtstag: Datum, Tage bis dahin, Alter (wenn Jahr bekannt); 29.2. in Jahren ohne 29.2. am 28.2. */
function nextBday(s: string): null | { date: Date; days: number; age: number | null } {
  const m = /^(\d{1,2})\.(\d{1,2})\.(\d{4})?$/.exec((s || '').trim()); if (!m) return null
  const d = +m[1], mo = +m[2] - 1, y = m[3] ? +m[3] : null
  const today = new Date(); today.setHours(0, 0, 0, 0)
  const at = (yr: number) => { const leap = (yr % 4 === 0 && yr % 100 !== 0) || yr % 400 === 0; return new Date(yr, mo, mo === 1 && d === 29 && !leap ? 28 : d) }
  let date = at(today.getFullYear()); if (date < today) date = at(today.getFullYear() + 1)
  return { date, days: Math.round((date.getTime() - today.getTime()) / 86400000), age: y ? date.getFullYear() - y : null }
}
const bdayText = (s: string) => {
  const b = nextBday(s); if (!b) return s
  const m = /^(\d{1,2})\.(\d{1,2})\.(\d{4})?$/.exec(s.trim())!
  const rel = b.days === 0 ? 'heute' : b.days === 1 ? 'morgen' : `in ${b.days} Tagen`
  return `${+m[1]}. ${MONTHS[+m[2] - 1]}${m[3] ? ' ' + m[3] : ''} · ${b.age ? `wird ${b.age} ` : ''}${rel}`
}
const upcoming = computed(() => list.value.map((c) => ({ c, b: nextBday(c.birthday) })).filter((x) => x.b && x.b.days <= 60).sort((a, b) => a.b!.days - b.b!.days).slice(0, 8))
const dayText = (b: { date: Date; days: number }) => (b.days === 0 ? 'Heute' : b.days === 1 ? 'Morgen' : b.days < 7 ? WDL[b.date.getDay()] : `${b.date.getDate()}. ${MONTHS[b.date.getMonth()]}`)
const evText = (e: DEvent) => { const d = new Date(e.start); return `${WDL[d.getDay()]}, ${d.getDate()}. ${MONTHS[d.getMonth()]}${e.allDay ? '' : ', ' + e.start.slice(11) + ' Uhr'}` }
const telHref = (p: string) => 'tel:' + p.replace(/[^+\d]/g, '')

// Verlauf: kommende Termine oben, darunter Mails und vergangene Termine nach Monaten
const hf = ref<'all' | 'mails' | 'events'>('all')
const tab = ref<'info' | 'hist'>('info')
const soon = computed(() => (hf.value === 'mails' ? [] : (details.value?.events ?? []).filter((e) => !e.past)))
interface HItem { key: string; kind: 'in' | 'out' | 'ev'; date: string; mail?: DMail; ev?: DEvent }
const timeline = computed(() => {
  const d = details.value; if (!d) return []
  const items: HItem[] = [
    ...(hf.value === 'events' ? [] : d.mails.map((m): HItem => ({ key: 'm' + m.account + m.thread, kind: m.special === 'se' ? 'out' : 'in', date: m.date, mail: m }))),
    ...(hf.value === 'mails' ? [] : d.events.filter((e) => e.past).map((e): HItem => ({ key: 'e' + e.id + e.occ, kind: 'ev', date: e.start, ev: e }))),
  ].sort((a, b) => +new Date(b.date) - +new Date(a.date))
  const year = new Date().getFullYear()
  const groups: { label: string; items: HItem[] }[] = []
  for (const it of items) {
    const t = new Date(it.date), label = MONTHS[t.getMonth()] + (t.getFullYear() !== year ? ' ' + t.getFullYear() : '')
    if (groups.at(-1)?.label !== label) groups.push({ label, items: [] })
    groups.at(-1)!.items.push(it)
  }
  return groups
})
const who = computed(() => sel.value?.firstName || sel.value?.name || '')
const mailMeta = (m: DMail) => `${m.special === 'se' ? 'An' : 'Von'} ${who.value} · ${m.accountName}`
const histEmpty = computed(() => (hf.value === 'mails' ? 'Noch keine Mails' : hf.value === 'events' ? 'Keine Termine' : 'Noch keine Mails oder Termine'))
onMounted(async () => { loadPeople(); await load(); openPending(); pickFirst() })
// Breite Ansicht: immer ein Kontakt geöffnet, anfangs der erste (am Handy bleibt die Liste stehen)
function pickFirst() {
  if (!window.matchMedia('(min-width: 761px)').matches) return
  if (sel.value && shown.value.includes(sel.value)) return
  if (shown.value.length) pick(shown.value[0])
}
// Aus der Suche geöffnet
function openPending() {
  if (route.query.id) { spot.contact = Number(route.query.id); router.replace('/kontakte') }
  const id = spot.contact; if (!id) return; spot.contact = 0; const c = list.value.find((x) => x.id === id); if (c) { setFilter('all'); pick(c) } }
watch(() => spot.contact, (id) => { if (id && list.value.length) openPending() })
watch(() => state.tour == null, (ended) => { if (ended && list.value.some((c) => c.id < 0)) load() })
const shown = computed(() => {
  return list.value.filter((c) => filter.value === 'all' || (filter.value === 'shared') === c.shared)
})
function setFilter(f: 'all' | 'shared' | 'mine') { filter.value = f; pref.set('ws.contacts.filter', f); pickFirst() }
const empty = computed(() => (filter.value === 'shared' ? ['people', 'Noch keine gemeinsamen Kontakte'] : filter.value === 'mine' ? ['book', 'Keine privaten Kontakte'] : ['book', 'Noch keine Kontakte']))

// Bearbeiten und anlegen
const ed = ref<null | { c: Contact | null; firstName: string; lastName: string; company: string; address: string; phone: string; birthday: string; note: string; shared: boolean; bdayShow: boolean; busy: boolean; error: string }>(null)
function open(c?: Contact) {
  ed.value = c ? { c, firstName: c.firstName, lastName: c.lastName, company: c.company, address: c.address, phone: c.phone, birthday: c.birthday, note: c.note, shared: c.shared, bdayShow: c.bdayShow, busy: false, error: '' }
    : { c: null, firstName: '', lastName: '', company: '', address: '', phone: '', birthday: '', note: '', shared: false, bdayShow: true, busy: false, error: '' }
}
const unshare = ref(false)
function toggleShared() { const e = ed.value!; if (e.shared && e.c?.shared) unshare.value = true; else e.shared = !e.shared }
async function save() {
  const e = ed.value!; e.busy = true; e.error = ''
  const body = { firstName: e.firstName, lastName: e.lastName, company: e.company, address: e.address, phone: e.phone, birthday: e.birthday, note: e.note, shared: e.shared, ...(e.c?.shared && e.shared ? { bdayShow: e.bdayShow } : {}) }
  try {
    if (e.c) await api('PATCH', `/api/contacts/${e.c.id}`, body); else await api('POST', '/api/contacts', body)
    const created = !e.c ? e.address.trim().toLowerCase() : null
    toast(e.c ? 'Gespeichert' : 'Kontakt angelegt'); ed.value = null; await load()
    if (created) { const c = list.value.find((x) => x.address === created); if (c) pick(c) }
  } catch (x) {
    // Gibt es die Adresse schon gemeinsam: zusammenführen
    const r = await mergeInfo(e.c ? `/api/contacts/${e.c.id}` : '/api/contacts', e.c ? 'PATCH' : 'POST', body, x)
    if (!r) e.error = (x as Error).message
  } finally { if (ed.value) ed.value.busy = false }
}
async function mergeInfo(_url: string, _method: string, body: Record<string, unknown>, x: unknown): Promise<boolean> {
  if (!(x instanceof ApiError) || x.message !== 'merge') return false
  const sh: Contact = x.data.shared
  const mine: Record<string, string> = { firstName: String(body.firstName || ''), lastName: String(body.lastName || ''), company: String(body.company || ''), phone: String(body.phone || ''), birthday: String(body.birthday || ''), note: String(body.note || '') }
  const fields = Object.keys(FIELDS).filter((k) => mine[k].trim() && mine[k].trim() !== (sh as any)[k].trim())
  merge.value = { sh, values: mine, fields, pick: Object.fromEntries(fields.map((k) => [k, 'sh'])) }
  return true
}

// Zusammenführen: je abweichender Angabe wählen, welche bleibt (vorgewählt: gemeinsam)
const merge = ref<null | { sh: Contact; values: Record<string, string>; fields: string[]; pick: Record<string, 'sh' | 'mine'> }>(null)
function openMerge(c: Contact) { merge.value = { sh: c, values: c.dup!.values, fields: c.dup!.fields, pick: Object.fromEntries(c.dup!.fields.map((k) => [k, 'sh'])) } }
async function mergeOk() {
  const m = merge.value!
  await api('POST', `/api/contacts/${m.sh.id}/merge`, { pick: m.pick, values: m.values })
  merge.value = null; ed.value = null; toast('Zusammengeführt'); load()
}

// Löschen mit Rückgängig; gemeinsame erst nach Rückfrage
const delShared = ref(false)
async function remove() {
  const c = ed.value!.c!
  if (c.shared && !delShared.value) { delShared.value = true; return }
  await api('DELETE', `/api/contacts/${c.id}`)
  delShared.value = false; ed.value = null
  toast(c.shared ? 'Für alle gelöscht' : 'Gelöscht', async () => { await api('POST', `/api/contacts/${c.id}/restore`); load() })
  load()
}
function write(c: Contact) { mail.compose = { mode: 'new', to: c.name && c.name !== c.address ? `${c.name} <${c.address}>` : c.address, back: '/kontakte?id=' + c.id }; router.push('/mail') }
const edName = computed(() => (ed.value ? `${ed.value.firstName} ${ed.value.lastName}`.trim() || ed.value.company : ''))
const byLine = computed(() => { const c = ed.value?.c; if (!c?.shared) return ''; return c.by ? `Zuletzt geändert von ${c.by === state.me.id ? 'dir' : c.byName} · ${when(c.at)}` : c.source ? `Aus dem gemeinsamen Postfach „${c.source}“` : '' })
</script>

<template>
  <div class="hb">
    <button type="button" class="btn sug cnew" title="Neuer Kontakt" @click="open()"><Icon name="plus" /><span class="lbl"> Neuer Kontakt</span></button>
    <span class="t hlabel">Kontakte</span>
    <span class="spacer"></span>
    <IconButton icon="search" title="Suchen (Strg+K)" @click="spot.open = true" />
    <slot name="user" />
  </div>
  <div class="content contacts" :class="{ reading: !!sel }">
    <button type="button" class="fab cfab" title="Neuer Kontakt" aria-label="Neuer Kontakt" @click="open()"><Icon name="plus" /></button>
    <div class="clist">
      <div v-if="!state.single" class="cseg"><span class="vseg"><button v-for="[k, l] in [['all', 'Alle'], ['shared', 'Gemeinsam'], ['mine', 'Privat']]" :key="k" type="button" :class="{ on: filter === k }" @click="setFilter(k as any)">{{ l }}</button></span></div>
      <div v-for="c in shown" :key="c.id" class="crow" :class="{ on: c.id === selId }" @click="pick(c)">
        <span class="avatar" :style="faceFor(c.address, colorFor(c.name))">{{ c.name[0]?.toUpperCase() }}</span>
        <div class="w"><b>{{ c.name }}<span v-if="c.shared" class="cshared" title="Gemeinsamer Kontakt"><Icon name="people" /></span></b><small v-if="c.name !== c.address">{{ c.company && c.company !== c.name ? c.company + ' · ' : '' }}{{ c.address }}</small></div>
        <button v-if="c.dup" type="button" class="pill warn" title="Du hast diesen Kontakt auch privat, mit anderen Angaben" @click.stop="openMerge(c)">Doppelt</button>
      </div>
      <div v-if="!shown.length" class="empty" style="height:200px"><Icon :name="empty[0]" /><b>{{ empty[1] }}</b></div>
    </div>

    <div v-if="sel" class="cdetail" :class="'ct-' + tab">
      <div class="cbar">
        <IconButton class="cback" icon="back" title="Zurück" @click="selId = null" />
        <span class="nfill"></span>
        <button v-if="!state.single && seenBy.faces.length" type="button" class="nchip only" :title="(sel.shared ? 'Für alle im Workspace' : 'Privat') + ' – Bearbeiten'" :aria-label="sel.shared ? 'Für alle im Workspace' : 'Privat'" @click="open(sel)">
          <span class="nfaces"><i v-for="p in seenBy.faces" :key="p.id" :style="avStyle(p)">{{ p.name[0] }}</i><i v-if="seenBy.more" class="more">+{{ seenBy.more }}</i></span>
        </button>
        <IconButton icon="pen" title="Bearbeiten" @click="open(sel)" />
      </div>
      <div class="cwrap">
        <div class="cbody cinfo">
          <div class="chero">
            <span class="avatar xl" :style="faceFor(sel.address, colorFor(sel.name))">{{ sel.name[0]?.toUpperCase() }}</span>
            <div class="w"><h2>{{ sel.name }}</h2><small v-if="heroMeta">{{ heroMeta }}</small></div>
          </div>
          <div class="cacts">
            <button type="button" class="btn sug" @click="write(sel)"><Icon name="send" /> Mail schreiben</button>
            <a v-if="sel.phone" class="btn" :href="telHref(sel.phone)"><Icon name="phone" /> Anrufen</a>
          </div>
          <div class="ctabs"><span class="vseg"><button type="button" :class="{ on: tab === 'info' }" @click="tab = 'info'">Angaben</button><button type="button" :class="{ on: tab === 'hist' }" @click="tab = 'hist'">Verlauf</button></span></div>
          <div class="cpinfo">
            <div class="group">
              <div class="prow"><Icon name="mail" /><div class="w">E-Mail<small>{{ sel.address }}</small></div></div>
              <div v-if="sel.phone" class="prow"><Icon name="phone" /><div class="w">Telefon<small>{{ sel.phone }}</small></div></div>
              <div v-if="sel.company && sel.company !== sel.name" class="prow"><Icon name="building" /><div class="w">Firma<small>{{ sel.company }}</small></div></div>
              <div v-if="sel.birthday" class="prow"><Icon name="cake" /><div class="w">Geburtstag<small>{{ bdayText(sel.birthday) }}</small></div></div>
            </div>
            <template v-if="sel.note"><div class="gt">Notiz</div><div class="group"><p class="cnote">{{ sel.note }}</p></div></template>
          </div>
        </div>
        <aside class="chist">
          <h3 class="chh">Verlauf</h3>
          <div class="hseg"><span class="vseg"><button v-for="[k, l] in [['all', 'Alles'], ['mails', 'Mails'], ['events', 'Termine']]" :key="k" type="button" :class="{ on: hf === k }" @click="hf = k as any">{{ l }}</button></span></div>
          <div v-if="loadingDetails" class="hempty"><span class="spin"></span>Postfächer werden durchsucht …</div>
          <template v-else>
            <template v-if="soon.length">
              <div class="hsec soon">Demnächst</div>
              <div v-for="e in soon" :key="e.id + e.occ" class="hrow hsoon" @click="openEvent(e)"><span class="hic ev"><Icon name="cal" /></span><div class="w"><b>{{ e.title }}</b><small>{{ evText(e) }}</small></div></div>
            </template>
            <template v-for="g in timeline" :key="g.label">
              <div class="hsec">{{ g.label }}</div>
              <div v-for="it in g.items" :key="it.key" class="hrow" @click="it.mail ? openMail(it.mail) : openEvent(it.ev!)">
                <span class="hic" :class="it.kind"><Icon :name="it.kind === 'ev' ? 'cal' : it.kind === 'out' ? 'send' : 'inbox'" /></span>
                <div v-if="it.mail" class="w"><b :class="{ unread: it.mail.unreadCount }">{{ it.mail.subject || '(Ohne Betreff)' }}</b><small>{{ mailMeta(it.mail) }}</small></div>
                <div v-else class="w"><b>{{ it.ev!.title }}</b><small>{{ evText(it.ev!) }}</small></div>
                <time>{{ shortDate(it.date) }}</time>
              </div>
            </template>
            <div v-if="!soon.length && !timeline.length" class="hempty">{{ histEmpty }}</div>
          </template>
        </aside>
      </div>
    </div>
    <div v-else class="cdetail cidle">
      <div class="cbody">
        <h2 class="ctitle">Bald Geburtstag</h2>
        <div v-if="upcoming.length" class="group">
          <div v-for="x in upcoming" :key="x.c.id" class="prow cmrow" @click="pick(x.c)">
            <span class="avatar" :style="faceFor(x.c.address, colorFor(x.c.name))">{{ x.c.name[0]?.toUpperCase() }}</span>
            <div class="w">{{ x.c.name }}<small>{{ x.b!.date.getDate() }}. {{ MONTHS[x.b!.date.getMonth()] }}{{ x.b!.age ? ' · wird ' + x.b!.age : '' }}</small></div>
            <span class="pill" :class="x.b!.days <= 1 ? 'ok' : ''">{{ dayText(x.b!) }}</span>
          </div>
        </div>
        <div v-else class="group"><div class="empty" style="height:160px"><Icon name="cake" /><b>In den nächsten Wochen keine Geburtstage</b></div></div>
      </div>
    </div>
  </div>

  <AppDialog v-if="ed && !merge && !unshare && !delShared" :title="ed.c ? 'Kontakt bearbeiten' : 'Neuer Kontakt'" :action="ed.c ? 'Speichern' : 'Anlegen'" :busy="ed.busy" :disabled="!ed.address.trim()" @close="ed = null" @act="save">
    <div v-if="ed.error" class="err">{{ ed.error }}</div>
    <div class="row2">
      <label class="field"><span>Vorname</span><input v-model="ed.firstName" class="inp" autocomplete="off" /></label>
      <label class="field"><span>Nachname</span><input v-model="ed.lastName" class="inp" autocomplete="off" /></label>
    </div>
    <label class="field"><span>Firma</span><input v-model="ed.company" class="inp" autocomplete="off" /></label>
    <label class="field"><span>E-Mail-Adresse</span><input v-model="ed.address" class="inp" type="email" inputmode="email" :readonly="!!ed.c" /></label>
    <label class="field"><span>Telefon (freiwillig)</span><input v-model="ed.phone" class="inp" inputmode="tel" /></label>
    <label class="field"><span>Geburtstag (freiwillig)</span><input v-model="ed.birthday" class="inp" placeholder="z. B. 14.03. oder 14.03.1990" /></label>
    <label class="field" style="margin-bottom:0"><span>Notiz (freiwillig)</span><textarea v-model="ed.note" class="inp" rows="2"></textarea><small v-if="ed.shared" class="help">Alle im Workspace sehen die Notiz.</small></label>
    <div v-if="!state.single" class="cswitch">
      <div class="prow"><div class="w">Für alle im Workspace</div><button type="button" class="sw" :class="{ on: ed.shared }" role="switch" :aria-checked="ed.shared" @click="toggleShared"></button></div>
      <div v-if="ed.shared && ed.c?.shared" class="prow"><div class="w">Geburtstag in meinem Kalender</div><button type="button" class="sw" :class="{ on: ed.bdayShow }" role="switch" :aria-checked="ed.bdayShow" @click="ed.bdayShow = !ed.bdayShow"></button></div>
    </div>
    <p v-if="byLine" class="small muted" style="margin:10px 0 0">{{ byLine }}</p>
    <div v-if="ed.c" class="prow" style="border-top:1px solid var(--line-soft);margin-top:12px;padding-bottom:0"><div class="w"></div><button type="button" class="btn dest" @click="remove">{{ ed.c.shared ? 'Für alle löschen' : 'Löschen' }}</button></div>
  </AppDialog>

  <AppDialog v-if="merge" title="Kontakt zusammenführen" action="Zusammenführen" @close="merge = null" @act="mergeOk">
    <p class="small muted" style="margin:0 0 14px">„{{ merge.sh.name }}“ gibt es schon als gemeinsamen Kontakt.</p>
    <div v-for="k in merge.fields" :key="k" class="field"><span>{{ FIELDS[k] }}</span><div class="wsel">
      <button type="button" class="cpick" :class="{ on: merge.pick[k] === 'sh' }" @click="merge.pick[k] = 'sh'"><span class="w"><b>{{ (merge.sh as any)[k] || '–' }}</b><small>{{ merge.sh.byName ? 'Gemeinsam · ' + merge.sh.byName : 'Gemeinsam' }}</small></span><Icon v-if="merge.pick[k] === 'sh'" name="check" /></button>
      <button type="button" class="cpick" :class="{ on: merge.pick[k] === 'mine' }" @click="merge.pick[k] = 'mine'"><span class="w"><b>{{ merge.values[k] }}</b><small>Deine Angabe</small></span><Icon v-if="merge.pick[k] === 'mine'" name="check" /></button>
    </div></div>
  </AppDialog>

  <AppDialog v-if="ed && unshare" :title="`„${edName || ed.address}“ nur noch privat?`" confirm danger action="Privat machen" cancel="Zurück" @close="unshare = false" @act="ed.shared = false; unshare = false">
    <p style="margin:0">Bei den anderen im Workspace verschwindet der Kontakt.</p>
  </AppDialog>
  <AppDialog v-if="ed && delShared" :title="`„${edName || ed.address}“ für alle löschen?`" confirm danger action="Für alle löschen" @close="delShared = false" @act="remove">
    <p style="margin:0">Der Kontakt ist gemeinsam. Er verschwindet bei allen im Workspace.</p>
  </AppDialog>
</template>
