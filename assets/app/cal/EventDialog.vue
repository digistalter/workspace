<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import AppDialog from '../components/AppDialog.vue'
import Icon from '../components/Icon.vue'
import { api, avStyle, state, toast } from '../api'
import { suggest } from '../mail/suggest'
import { ARTEN, cal, dez, dur, load, local, parse, ymd } from './store'
import DurationSelect from './DurationSelect.vue'
import { isMine, loadTasks, tk } from './tasks'

// Formular aus dem Eintrag (neu oder bearbeiten)
const src = cal.edit!
const isNew = !!src.isNew
const allDay0 = !!src.allDay
const f = reactive({
  kind: (src.kind === 'busy' ? 'event' : src.kind) as 'event' | 'task' | 'vac',
  title: src.title ?? '',
  allDay: allDay0,
  startDate: (src.start ?? ymd(new Date())).slice(0, 10),
  startTime: src.start && src.start.length > 10 ? src.start.slice(11, 16) : '09:00',
  endDate: (src.end ?? src.start ?? ymd(new Date())).slice(0, 10),
  endTime: src.end && src.end.length > 10 ? src.end.slice(11, 16) : '10:00',
  with: (src.with ?? []).map((w) => w.id),
  guests: (src.guests ?? []).map((g) => ({ ...g })) as { email: string; name: string; status?: string }[],
  guestAccount: (src.guestAccount ?? null) as number | null,
  repeat: src.repeatRule ?? '',
  repeatUntil: (src as any).repeatUntil ?? '',
  reminder: src.reminder === undefined ? 15 : src.reminder,
  travel: src.travel ?? 0,
  buffer: src.buffer ?? 0,
  location: src.location ?? '',
  note: src.note ?? '',
  private: !!src.private,
  free: !!src.free,
  tasks: (src.tasks ?? []).map((t) => ({ ...t })),
  newTask: '',
  halfStart: !!src.halfStart,
  halfEnd: !!src.halfEnd,
})
// Arbeitsblock: an welcher Aufgabe, mit welchen Unteraufgaben (null = alle)
const taskId = ref<number>(src.taskId ?? 0)
const pickedItems = ref<number[] | null>(src.taskItems ?? null)
const newItems = ref<string[]>([])
const newItem = ref('')
if (!tk.loaded) loadTasks()
const myTasks = computed(() => tk.list.filter((t) => isMine(t) && (!t.done || t.mode === 'routine' || t.id === taskId.value)))
const chosen = computed(() => tk.list.find((t) => t.id === taskId.value) ?? null)
watch(taskId, (v, o) => { if (o !== undefined && v !== o) { pickedItems.value = chosen.value ? openIdx(chosen.value) : null; newItems.value = [] } })
// Beim Einplanen: alle offenen Unteraufgaben, die mir gehören
function openIdx(t: NonNullable<typeof chosen.value>): number[] | null {
  const idx = t.items.map((x, i) => ({ x, i })).filter(({ x }) => !x.done && (x.who == null || x.who === state.me.id)).map(({ i }) => i)
  return idx.length === t.items.length ? null : idx
}
if (isNew && src.taskId && src.taskItems === undefined) { const t = tk.list.find((x) => x.id === src.taskId); if (t) pickedItems.value = openIdx(t) }
const isPicked = (i: number) => pickedItems.value === null || pickedItems.value.includes(i)
function togglePick(i: number) {
  const all = chosen.value?.items.map((_, k) => k) ?? []
  const cur = pickedItems.value ?? all
  const next = cur.includes(i) ? cur.filter((k) => k !== i) : [...cur, i].sort((a, b) => a - b)
  pickedItems.value = next.length === all.length ? null : next
}
function addNewItem() { const t = newItem.value.trim(); if (t) { newItems.value.push(t); newItem.value = '' } }

const busy = ref(false)
const error = ref('')
const others = computed(() => cal.members.filter((m) => m.id !== state.me.id))

// Urlaub: zählen lassen (Server rechnet mit Arbeitstagen und Feiertagen)
const vac = ref<null | { perYear: Record<string, number>; summary: { total: number | null; used: number; year: number } }>(null)
const override = ref<number | null>(null)
const editCount = ref(false)
async function count() {
  if (f.kind !== 'vac' || f.endDate < f.startDate) { vac.value = null; return }
  vac.value = await api('GET', `/api/vacation/count?from=${f.startDate}&to=${f.endDate}&halfStart=${f.halfStart ? 1 : 0}&halfEnd=${f.halfEnd ? 1 : 0}`)
}
watch(() => [f.kind, f.startDate, f.endDate, f.halfStart, f.halfEnd], () => { override.value = null; editCount.value = false; count() }, { immediate: true })
const auto = computed(() => Object.values(vac.value?.perYear ?? {}).reduce((a, b) => a + Number(b), 0))
const take = computed(() => override.value ?? auto.value)
const years = computed(() => Object.keys(vac.value?.perYear ?? {}))
const thisYear = computed(() => {
  const y = String(vac.value?.summary.year)
  if (override.value != null) return Math.max(0, override.value - years.value.filter((k) => k !== y).reduce((a, k) => a + Number(vac.value!.perYear[k]), 0))
  return Number(vac.value?.perYear[y] ?? 0)
})
const left = computed(() => (vac.value?.summary.total == null ? null : vac.value.summary.total - vac.value.summary.used))

function addTask() { if (f.newTask.trim()) { f.tasks.push({ t: f.newTask.trim(), done: false }); f.newTask = '' } }
function toggleWith(id: number) { f.with = f.with.includes(id) ? f.with.filter((x) => x !== id) : [...f.with, id] }
function setKind(k: 'event' | 'task' | 'vac') {
  f.kind = k
  if (k === 'vac') { f.allDay = true }
}

// Einladen: ein Feld für Personen aus dem Workspace und Gäste per E-Mail
type Pick = { kind: 'm'; id: number; name: string; first: string; color: string } | { kind: 'g'; name: string; addr: string }
const guestInp = ref('')
const guestSug = ref<{ items: Pick[]; i: number } | null>(null)
const guestErr = ref('')
const memberStatus: Record<number, string> = Object.fromEntries((src.with ?? []).map((w) => [w.id, w.status]))
const invitedMembers = computed(() => f.with.map((id) => others.value.find((m) => m.id === id)).filter(Boolean) as typeof others.value)
const mailAccounts = ref<{ id: number; name: string; address: string }[]>([])
api<any[]>('GET', '/api/mail/accounts').then((l) => {
  mailAccounts.value = l.filter((a) => !a.shared)
  if (f.guestAccount == null || !mailAccounts.value.some((a) => a.id === f.guestAccount)) f.guestAccount = mailAccounts.value[0]?.id ?? null
}).catch(() => {})
let gt = 0
const norm = (x: string) => x.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '')
function memberPicks(q: string): Pick[] {
  return others.value.filter((m) => !f.with.includes(m.id) && (!q || norm(m.name).split(' ').some((w) => w.startsWith(norm(q))) || norm(m.name).startsWith(norm(q))))
    .map((m) => ({ kind: 'm' as const, id: m.id, name: m.name, first: m.first, color: m.color }))
}
function onGuestInput() {
  guestErr.value = ''
  window.clearTimeout(gt)
  const q = guestInp.value.trim()
  const ms = memberPicks(q)
  guestSug.value = ms.length || q ? { items: ms, i: 0 } : null
  if (q.length < 1) return
  gt = window.setTimeout(async () => {
    const cs = (await suggest(q, 0)).filter((x) => !f.guests.some((g) => g.email === x.addr)).map((x) => ({ kind: 'g' as const, name: x.name, addr: x.addr }))
    if (guestInp.value.trim() === q) guestSug.value = { items: [...memberPicks(q), ...cs], i: 0 }
  }, 150)
}
function onGuestFocus() { if (!guestInp.value.trim()) { const ms = memberPicks(''); guestSug.value = ms.length ? { items: ms, i: 0 } : null } }
function addPick(p?: Pick) {
  if (p?.kind === 'm') { if (!f.with.includes(p.id)) f.with.push(p.id); guestInp.value = ''; guestSug.value = null; return }
  const raw = p ? `${p.name} <${p.addr}>` : guestInp.value.trim().replace(/[,;]$/, '')
  if (!raw) return
  const m = raw.match(/^\s*"?([^"<]*?)"?\s*<([^>]+)>\s*$/)
  const email = (m ? m[2] : raw).trim().toLowerCase(), name = m ? m[1].trim() : ''
  if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) { guestErr.value = `„${raw}“ ist keine gültige Adresse.`; return }
  if (!f.guests.some((g) => g.email === email)) f.guests.push({ email, name })
  guestInp.value = ''; guestSug.value = null
}
const addGuest = () => addPick()
function guestKey(e: KeyboardEvent) {
  const s = guestSug.value
  if (s?.items.length && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) { e.preventDefault(); s.i = (s.i + (e.key === 'ArrowDown' ? 1 : s.items.length - 1)) % s.items.length; return }
  if (e.key === 'Enter' || e.key === ',' || e.key === ';' || (e.key === 'Tab' && guestInp.value.trim())) {
    e.preventDefault()
    addPick(s?.items.length && (guestInp.value.trim() || e.key === 'Enter') ? s.items[s.i] : undefined)
  } else if (e.key === 'Backspace' && !guestInp.value) {
    if (f.guests.length) f.guests.pop(); else f.with.pop()
  } else if (e.key === 'Escape' && s) { e.stopPropagation(); guestSug.value = null }
}
const GST: Record<string, string> = { yes: 'Zugesagt', maybe: 'Vielleicht', no: 'Abgesagt', open: 'Keine Antwort' }

async function save() {
  error.value = ''
  const start = f.allDay || f.kind === 'vac' ? f.startDate : `${f.startDate}T${f.startTime}`
  let end = f.allDay || f.kind === 'vac' ? f.endDate : `${f.endDate}T${f.endTime}`
  if (end < start) { error.value = 'Das Ende liegt vor dem Beginn.'; return }
  if (!f.allDay && f.kind !== 'vac' && end === start) end = local(new Date(parse(start).getTime() + 3600000))
  const body: Record<string, unknown> = {
    kind: f.kind, title: f.title, start, end, allDay: f.allDay || f.kind === 'vac', repeat: f.kind === 'vac' ? '' : f.repeat, repeatUntil: f.kind === 'vac' || !f.repeat ? null : f.repeatUntil || null,
    reminder: f.reminder, travel: f.travel, buffer: f.buffer, location: f.location, note: f.note, private: f.private, free: f.kind === 'event' && f.free,
  }
  if (f.kind === 'event') {
    body.with = f.with
    if (guestInp.value.trim()) addGuest()
    if (guestErr.value) return
    body.guests = f.guests.map((g) => ({ email: g.email, name: g.name }))
    body.guestAccount = f.guestAccount
  }
  if (f.kind === 'task') {
    if (taskId.value) { addNewItem(); body.taskId = taskId.value; body.items = pickedItems.value; body.newItems = newItems.value; delete body.title }
    else { addTask(); body.tasks = f.tasks }
  }
  if (f.kind === 'vac') { body.halfStart = f.halfStart; body.halfEnd = f.halfEnd; if (override.value != null) body.vacationOverride = override.value }
  busy.value = true
  try {
    const r = isNew ? await api<{ warning?: string | null }>('POST', '/api/events', body) : await api<{ warning?: string | null }>('PATCH', `/api/events/${src.id}`, body)
    const invited = f.kind === 'event' && f.guests.length
    toast(r?.warning || (isNew ? (f.kind === 'vac' ? 'Urlaub eingetragen' : invited ? 'Hinzugefügt, Einladungen verschickt' : 'Hinzugefügt') : 'Gespeichert'))
    cal.edit = null
    load()
  } catch (e) { error.value = (e as Error).message; busy.value = false }
}
// Routinen: Vorlagen für Aufgaben übernehmen Titel, Dauer und Unteraufgaben
interface Routine { id: number; name: string; minutes: number; tasks: string[] }
const routines = ref<Routine[]>([])
const routineId = ref<number | ''>('')
if (isNew) api<Routine[]>('GET', '/api/routines').then((r) => { routines.value = r }).catch(() => {})
const durText = dur
watch(routineId, (id) => {
  const r = routines.value.find((x) => x.id === id)
  if (!r) return
  f.title = r.name
  f.tasks = r.tasks.map((t) => ({ t, done: false }))
  if (!f.allDay) { const e = new Date(parse(`${f.startDate}T${f.startTime}`).getTime() + r.minutes * 60000); f.endDate = ymd(e); f.endTime = local(e).slice(11) }
})
const kinds = (['event', 'task', 'vac'] as const).map((k) => ({ k, ...ARTEN[k] }))
const endMin = computed(() => f.startDate)
watch(() => f.startDate, (v, o) => { if (f.endDate < v || f.endDate === o) f.endDate = v })
</script>

<template>
  <AppDialog :title="isNew ? 'Neuer Eintrag' : 'Eintrag bearbeiten'" :action="isNew ? 'Hinzufügen' : 'Speichern'" :busy="busy" @close="cal.edit = null" @act="save">
    <div v-if="error" class="err">{{ error }}</div>
    <div v-if="isNew" class="kinds" style="grid-template-columns:repeat(3, minmax(0, 1fr))">
      <button v-for="k in kinds" :key="k.k" type="button" :class="{ on: f.kind === k.k }" @click="setKind(k.k)"><Icon :name="k.icon" /><span>{{ k.name }}</span></button>
    </div>

    <template v-if="f.kind === 'vac'">
      <div class="row2">
        <label class="field"><span>Erster Urlaubstag</span><input v-model="f.startDate" class="inp" type="date"><span class="chk halfday"><button type="button" class="sw" :class="{ on: f.halfStart }" @click="f.halfStart = !f.halfStart"></button> Halber Tag</span></label>
        <label class="field"><span>Letzter Urlaubstag</span><input v-model="f.endDate" class="inp" type="date" :min="endMin"><span class="chk halfday"><button type="button" class="sw" :class="{ on: f.halfEnd }" @click="f.halfEnd = !f.halfEnd"></button> Halber Tag</span></label>
      </div>
      <div v-if="vac" class="vacinfo" :class="{ warn: left != null && thisYear > left && !editCount }">
        <Icon name="sun" />
        <template v-if="editCount"><span style="flex:1">Urlaubstage</span><input class="inp vacnum" :value="dez(take)" inputmode="decimal" @input="override = parseFloat((($event.target as HTMLInputElement).value || '').replace(',', '.')) || 0"><button type="button" class="link" @click="override = null; editCount = false">Automatisch</button></template>
        <template v-else>
          <span style="flex:1">Du nimmst <b>{{ dez(take) }} {{ take === 1 ? 'Urlaubstag' : 'Urlaubstage' }}</b><template v-if="years.length > 1 && override == null"> ({{ years.map((y) => dez(vac!.perYear[y]) + ' in ' + y).join(', ') }})</template><template v-if="left != null"><template v-if="thisYear > left">, für {{ vac.summary.year }} also <b>{{ dez(thisYear - left) }} mehr als geplant</b>. Du kannst den Urlaub trotzdem eintragen.</template><template v-else>. Danach hast du {{ years.length > 1 ? 'für ' + vac.summary.year + ' ' : '' }}noch <b>{{ dez(left - thisYear) }} von {{ dez(vac.summary.total!) }}</b>.</template></template><template v-else>.</template></span>
          <button type="button" class="link" @click="editCount = true">Ändern</button>
        </template>
      </div>
    </template>

    <template v-else>
      <label v-if="f.kind === 'task'" class="field"><span>Aufgabe</span><select v-model="taskId" class="inp"><option :value="0">Neue Aufgabe</option><option v-for="t in myTasks" :key="t.id" :value="t.id">{{ t.title }}</option></select></label>
      <label v-if="isNew && f.kind === 'task' && !taskId && routines.length" class="field"><span>Vorlage</span><select v-model="routineId" class="inp"><option value="">Keine</option><option v-for="r in routines" :key="r.id" :value="r.id">{{ r.name }} · {{ durText(r.minutes) }}{{ r.tasks.length ? ' · ' + r.tasks.length + (r.tasks.length === 1 ? ' Unteraufgabe' : ' Unteraufgaben') : '' }}</option></select></label>
      <label v-if="f.kind !== 'task' || !taskId" class="field"><span>Titel</span><input v-model="f.title" class="inp" maxlength="200" autofocus></label>
      <label v-if="f.kind === 'event'" class="chk"><button type="button" class="sw" :class="{ on: f.allDay }" @click="f.allDay = !f.allDay"></button> Ganztägig</label>
      <div :class="f.allDay ? 'row2' : ''">
        <label class="field"><span>Beginn</span><span class="dt"><input v-model="f.startDate" class="inp" type="date"><input v-if="!f.allDay" v-model="f.startTime" class="inp" type="time" step="900"></span></label>
        <label class="field"><span>Ende</span><span class="dt"><input v-model="f.endDate" class="inp" type="date" :min="endMin"><input v-if="!f.allDay" v-model="f.endTime" class="inp" type="time" step="900"></span></label>
      </div>
      <div v-if="f.kind === 'task' && chosen" class="field"><span>In diesem Block</span>
        <div class="subt">
          <button v-for="(x, i) in chosen.items" :key="i" type="button" class="titem" :class="{ done: x.done }" @click="togglePick(i)"><span class="cb" :class="{ on: isPicked(i) }"><Icon name="check" /></span><span style="flex:1">{{ x.t }}</span><i v-if="x.who && x.who !== state.me.id" class="av" :style="avStyle(cal.members.find((m) => m.id === x.who))">{{ cal.members.find((m) => m.id === x.who)?.name[0] }}</i></button>
          <div v-for="(t, i) in newItems" :key="'n' + i" class="titem"><span class="cb on"><Icon name="check" /></span><span style="flex:1">{{ t }}</span><button type="button" class="ib sm" title="Entfernen" @click="newItems.splice(i, 1)"><Icon name="x" /></button></div>
          <input v-model="newItem" class="inp" placeholder="Unteraufgabe hinzufügen" @keydown.enter.prevent="addNewItem">
        </div>
      </div>
      <div v-if="f.kind === 'task' && !taskId" class="field"><span>Unteraufgaben</span>
        <div class="subt">
          <div v-for="(t, i) in f.tasks" :key="i" class="titem"><span class="cb" :class="{ on: t.done }"><Icon name="check" /></span><span style="flex:1">{{ t.t }}</span><button type="button" class="ib sm" title="Entfernen" @click="f.tasks.splice(i, 1)"><Icon name="x" /></button></div>
          <input v-model="f.newTask" class="inp" placeholder="Unteraufgabe hinzufügen" @keydown.enter.prevent="addTask">
        </div>
      </div>
      <div v-if="f.kind === 'event'" class="field gfield"><span>Einladen</span>
        <div class="ginp" @click="($refs.gin as HTMLInputElement)?.focus()">
          <span v-for="m in invitedMembers" :key="'m' + m.id" class="gchip" :title="memberStatus[m.id] ? GST[memberStatus[m.id]] : 'Aus dem Workspace'"><i class="av" :style="avStyle(cal.members.find((x) => x.id === m.id))">{{ m.name[0] }}</i>{{ m.first }}<i v-if="memberStatus[m.id]" class="gst" :class="memberStatus[m.id]"></i><button type="button" class="ib sm" title="Entfernen" @click.stop="toggleWith(m.id)"><Icon name="x" /></button></span>
          <span v-for="(g, i) in f.guests" :key="g.email" class="gchip" :title="g.email + (g.status ? ' · ' + GST[g.status] : '')"><i class="gav"><Icon name="mail" /></i>{{ g.name || g.email }}<i v-if="g.status" class="gst" :class="g.status"></i><button type="button" class="ib sm" title="Entfernen" @click.stop="f.guests.splice(i, 1)"><Icon name="x" /></button></span>
          <input ref="gin" v-model="guestInp" :placeholder="f.guests.length || f.with.length ? '' : 'Name oder E-Mail-Adresse'" autocomplete="off" data-bwignore data-1p-ignore data-lpignore="true" @input="onGuestInput" @focus="onGuestFocus" @keydown="guestKey" @blur="guestInp.trim() && !guestSug?.items.length ? addGuest() : (guestSug = null)">
        </div>
        <div v-if="guestSug?.items.length" class="sugbox">
          <button v-for="(x, i) in guestSug.items" :key="x.kind === 'm' ? 'm' + x.id : x.addr" type="button" :class="{ on: i === guestSug.i }" @mousedown.prevent="addPick(x)">
            <template v-if="x.kind === 'm'"><i class="av lg" :style="avStyle(cal.members.find((c) => c.id === x.id))">{{ x.name[0] }}</i><span class="w"><b>{{ x.name }}</b><small>Aus dem Workspace</small></span></template>
            <template v-else><i class="gav lg"><Icon name="mail" /></i><span class="w"><b>{{ x.name || x.addr }}</b><small>{{ x.addr }}</small></span></template>
          </button>
        </div>
        <small v-if="guestErr" class="help errtxt">{{ guestErr }}</small>
        <template v-else-if="f.guests.length">
          <small v-if="!mailAccounts.length" class="help errtxt">Für Einladungen per E-Mail brauchst du ein eigenes E-Mail-Konto im Workspace.</small>
          <label v-else-if="mailAccounts.length > 1" class="gfrom"><span>Einladung senden von</span><select v-model="f.guestAccount" class="inp"><option v-for="a in mailAccounts" :key="a.id" :value="a.id">{{ a.name }} · {{ a.address }}</option></select></label>
        </template>
      </div>
      <div class="row2">
        <label class="field"><span>Wiederholen</span><select v-model="f.repeat" class="inp"><option value="">Nie</option><option value="daily">Täglich</option><option value="weekly">Jede Woche</option><option value="biweekly">Alle 2 Wochen</option><option value="monthly">Jeden Monat</option><option value="yearly">Jedes Jahr</option></select></label>
        <label class="field"><span>Erinnerung</span><select v-model="f.reminder" class="inp"><option :value="null">Keine</option><option :value="0">Zur Startzeit</option><option :value="15">15 Minuten vorher</option><option :value="60">1 Stunde vorher</option><option :value="1440">1 Tag vorher</option></select></label>
      </div>
      <label v-if="f.repeat" class="field"><span>Wiederholen bis (freiwillig)</span><input v-model="f.repeatUntil" class="inp" type="date" :min="f.startDate"></label>
      <div v-if="f.kind === 'event' && !f.allDay" class="row2">
        <div class="field"><span>Reisezeit/Puffer davor</span><DurationSelect v-model="f.travel" /></div>
        <div class="field"><span>Reisezeit/Puffer danach</span><DurationSelect v-model="f.buffer" /></div>
      </div>
      <label v-if="f.kind === 'event'" class="field"><span>Ort oder Videolink</span><input v-model="f.location" class="inp" maxlength="200" placeholder="Adresse oder Link"></label>
      <label class="field"><span>Notiz</span><textarea v-model="f.note" class="inp" rows="2"></textarea></label>
      <label v-if="f.kind === 'event'" class="chk" style="margin:0 0 8px"><button type="button" class="sw" :class="{ on: f.free }" @click="f.free = !f.free"></button> Als frei anzeigen <span class="small muted">· steht im Kalender, blockiert dich aber nicht</span></label>
      <label class="chk" style="margin:0"><button type="button" class="sw" :class="{ on: f.private }" @click="f.private = !f.private"></button> Privat <span class="small muted">· {{ f.kind === 'event' && f.free ? 'die anderen sehen nur einen Rahmen' : 'der Workspace sieht nur „Belegt“' }}</span></label>
    </template>
  </AppDialog>
</template>
