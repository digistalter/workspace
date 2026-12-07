<!-- Kalender: Woche, Monat, Aufgaben -->
<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import { api, state, pref, toast } from '../api'
import AppDialog from '../components/AppDialog.vue'
import Swatches from '../components/Swatches.vue'
import { spot } from '../search'
import AgendaView from './AgendaView.vue'
import BookingDialogs from './BookingDialogs.vue'
import { bk, kindOf, leftText, loadLinks, newLink, startText } from './bookings'
import EventDialog from './EventDialog.vue'
import EventPopover from './EventPopover.vue'
import MonthView from './MonthView.vue'
import TaskDialog from './TaskDialog.vue'
import TaskList from './TaskList.vue'
import { newTask, tk } from './tasks'
import WeekView from './WeekView.vue'
import { addDays, agendaStart, ARTEN, cal, dez, load, MONTHS, parse, saveVis, startOfWeek, ymd } from './store'

const mq = window.matchMedia('(max-width: 760px)')
// Mittlere Breite: Seitenleiste als Schublade
const sideOpen = ref(false)
watch(() => [cal.view, ymd(cal.anchor)], () => { sideOpen.value = false })
const narrow = computed(() => cal.narrow)
const onMq = () => { cal.narrow = mq.matches; load() }
let poll = 0
onMounted(() => { mq.addEventListener('change', onMq); cal.agendaDays = 28; load(); poll = window.setInterval(() => document.visibilityState === 'visible' && !cal.edit && load(), 30000) })
onUnmounted(() => { mq.removeEventListener('change', onMq); window.clearInterval(poll) })
watch(() => [cal.view, ymd(cal.anchor)], () => { pref.set('ws.cal.view', cal.view); cal.agendaDays = 28; cal.agendaJump++; load() })
watch(() => state.tour == null, (ended) => { if (ended && cal.events.some((e) => e.id < 0)) load() })

function goToday() { if (ymd(cal.anchor) === ymd(new Date())) cal.agendaJump++; else cal.anchor = new Date() }
function step(n: number) {
  const a = cal.narrow ? agendaStart() : new Date(cal.anchor)
  if (cal.narrow) a.setDate(a.getDate() + 7 * n)
  else if (cal.view === 'month') a.setMonth(a.getMonth() + n, 1)
  else a.setDate(a.getDate() + 7 * n)
  cal.anchor = a
}
const title = computed(() => {
  if (cal.narrow && cal.view === 'tasks') return 'Aufgaben'
  if (cal.narrow) { const d = cal.agendaTop ? parse(cal.agendaTop) : agendaStart(); return MONTHS[d.getMonth()] + (d.getFullYear() !== new Date().getFullYear() ? ' ' + d.getFullYear() : '') }
  if (cal.view === 'tasks') return 'Aufgaben'
  if (cal.view === 'month') return `${MONTHS[cal.anchor.getMonth()]} ${cal.anchor.getFullYear()}`
  const s = startOfWeek(cal.anchor), e = addDays(s, 6)
  return s.getMonth() === e.getMonth() ? `${s.getDate()}.–${e.getDate()}. ${MONTHS[e.getMonth()]} ${e.getFullYear()}` : `${s.getDate()}. ${MONTHS[s.getMonth()]} – ${e.getDate()}. ${MONTHS[e.getMonth()]} ${e.getFullYear()}`
})

// Kleiner Monat in der Seitenleiste
const miniMonth = ref(new Date(cal.anchor.getFullYear(), cal.anchor.getMonth(), 1))
const miniCells = computed(() => { const s = startOfWeek(miniMonth.value); return Array.from({ length: 42 }, (_, i) => addDays(s, i)) })
const inWeek = (d: Date) => cal.view === 'week' && ymd(startOfWeek(d)) === ymd(startOfWeek(cal.anchor))
function miniStep(n: number) { const m = new Date(miniMonth.value); m.setMonth(m.getMonth() + n); miniMonth.value = m }

// Urlaubskarte
const v = computed(() => cal.vacation)
const leftDays = computed(() => (v.value?.total == null ? null : Math.max(0, v.value.total - v.value.used)))
const nextLabel = computed(() => { if (!v.value?.next) return ''; const d = new Date(v.value.next); return `${d.getDate()}. ${MONTHS[d.getMonth()]}` })

// Beim ersten Öffnen: Erlaubnis für Meldungen einholen (nur nach Klick, wie es die Browser verlangen)
const askNotify = ref(typeof Notification !== 'undefined' && Notification.permission === 'default' && !pref.get('ws.notify.later'))
async function allowNotify() { await Notification.requestPermission(); askNotify.value = false }
function laterNotify() { pref.set('ws.notify.later', '1'); askNotify.value = false }

// Seitenleiste: Kalender (kleiner Monat, Arten, Personen) oder Aufgaben zum Einplanen
const sideMode = ref<'cal' | 'tasks'>(pref.get('ws.cal.side') === 'tasks' ? 'tasks' : 'cal')
function setSide(m: 'cal' | 'tasks') { sideMode.value = m; pref.set('ws.cal.side', m) }
const showTasks = computed(() => cal.view === 'tasks')
function fab() {
  if (showTasks.value) newTask()
  else cal.edit = { isNew: true, kind: 'event', title: '', start: ymd(new Date()) + 'T09:00', end: ymd(new Date()) + 'T10:00' }
}

function toggle(k: string) { cal.vis[k] = cal.vis[k] === false; saveVis() }
const others = computed(() => cal.members.filter((m) => m.id !== state.me.id))
const kinds = [['event', ARTEN.event], ['task', { ...ARTEN.task, name: 'Aufgaben' }], ['vac', ARTEN.vac]] as const

// Abonnierte Kalender
const SUBCOLORS = ['#2a9db0', '#7a6ff0', '#5f8f3a', '#c2457a', '#8a6a4f', '#3b82c4', '#e8a33d', '#2e9d76']
const sub = ref<null | { id?: number; url: string; name: string; color: string; busy: boolean; checking?: boolean; error: string; preview?: { name: string; count: number } | null; del?: boolean }>(null)
async function openSub(x?: { id: number; name: string; color: string }) {
  if (x) { const all = await api<any[]>('GET', '/api/subscriptions'); const full = all.find((a) => a.id === x.id); sub.value = { id: x.id, url: full?.url ?? '', name: x.name, color: x.color, busy: false, error: full?.error ?? '' } }
  else sub.value = { url: '', name: '', color: SUBCOLORS.find((c) => !cal.subscriptions.some((s) => s.color === c)) ?? SUBCOLORS[0], busy: false, error: '', preview: null }
}
let lastPreview = ''
async function previewSub() {
  const x = sub.value; if (!x || x.id || !x.url.trim() || x.url.trim() === lastPreview) return
  lastPreview = x.url.trim(); x.checking = true; x.error = ''; x.preview = null
  try { const p = await api<{ name: string; count: number }>('POST', '/api/subscriptions/preview', { url: x.url }); x.preview = p; if (!x.name) x.name = p.name } catch (e: any) { x.error = e.message; lastPreview = '' } finally { x.checking = false }
}
async function saveSub() {
  const x = sub.value!; x.busy = true; x.error = ''
  try {
    if (x.id) await api('PATCH', `/api/subscriptions/${x.id}`, { name: x.name, color: x.color })
    else await api('POST', '/api/subscriptions', { url: x.url, name: x.name, color: x.color })
    toast(x.id ? 'Gespeichert' : `„${x.name || 'Kalender'}“ abonniert`); sub.value = null; lastPreview = ''; load()
  } catch (e: any) { x.error = e.message } finally { if (sub.value) sub.value.busy = false }
}
async function removeSub() { await api('DELETE', `/api/subscriptions/${sub.value!.id}`); toast('Abo entfernt'); sub.value = null; load() }
onMounted(() => { loadLinks().catch(() => {}) })
function openBooked(at: string | null) { if (at) cal.anchor = parse(at.slice(0, 10)) }
// Beim Öffnen: Abos aktualisieren, die älter als 30 Minuten sind
onMounted(async () => { try { const r = await api<{ refreshed: number }>('POST', '/api/subscriptions/refresh'); if (r.refreshed) load() } catch { /* ohne Abo-Aktualisierung weiter */ } })
</script>

<template>
  <div class="hb">
    <IconButton class="sidetoggle" icon="burger" title="Seitenleiste" @click="sideOpen = true" />
    <template v-if="cal.view !== 'tasks'">
      <template v-if="!narrow"><IconButton icon="prev" title="Zurück" @click="step(-1)" /><IconButton icon="next" title="Weiter" @click="step(1)" /></template>
      <button v-if="!narrow" class="btn" type="button" @click="goToday">Heute</button>
    </template>
    <span class="t" style="margin-left:6px">{{ title }}</span>
    <span class="spacer"></span>
    <span v-if="!narrow" class="vseg">
      <button type="button" :class="{ on: cal.view === 'week' }" @click="cal.view = 'week'">Woche</button>
      <button type="button" :class="{ on: cal.view === 'month' }" @click="cal.view = 'month'">Monat</button>
      <button type="button" :class="{ on: cal.view === 'tasks' }" @click="cal.view = 'tasks'">Aufgaben</button>
    </span>
    <IconButton v-if="narrow" :icon="showTasks ? 'cal' : 'list'" :title="showTasks ? 'Kalender' : 'Aufgaben'" @click="cal.view = showTasks ? 'week' : 'tasks'" />
    <IconButton v-if="narrow && !showTasks" icon="link" title="Terminlinks" @click="bk.list = true" />
    <IconButton icon="search" title="Suchen (Strg+K)" @click="spot.open = true" />
    <button v-if="narrow && !showTasks" class="ib todayib" type="button" title="Heute" aria-label="Heute" @click="goToday"><Icon name="cal" /><b>{{ new Date().getDate() }}</b></button>
    <slot name="user" />
  </div>
  <div class="content cal">
    <div v-if="sideOpen" class="drawerscrim calscrim" @click="sideOpen = false"></div>
    <div class="side calside" :class="{ open: sideOpen, tside: sideMode === 'tasks' && !showTasks }">
      <div v-if="!showTasks" class="sideseg"><span class="vseg"><button type="button" :class="{ on: sideMode === 'cal' }" @click="setSide('cal')">Kalender</button><button type="button" :class="{ on: sideMode === 'tasks' }" @click="setSide('tasks')">Aufgaben</button></span></div>
      <TaskList v-if="sideMode === 'tasks' && !showTasks" compact />
      <template v-else>
      <div class="mini">
        <div class="mt"><IconButton icon="prev" title="Voriger Monat" @click="miniStep(-1)" /><span>{{ MONTHS[miniMonth.getMonth()] }} {{ miniMonth.getFullYear() }}</span><IconButton icon="next" title="Nächster Monat" @click="miniStep(1)" /></div>
        <div class="g">
          <i v-for="w in ['M', 'D', 'M', 'D', 'F', 'S', 'S']" :key="w + Math.random()">{{ w }}</i>
          <b v-for="d in miniCells" :key="ymd(d)" :class="{ o: d.getMonth() !== miniMonth.getMonth(), today: ymd(d) === ymd(new Date()), wk: inWeek(d) && ymd(d) !== ymd(new Date()) }" @click="cal.anchor = d">{{ d.getDate() }}</b>
        </div>
      </div>
      <div v-if="v" class="vac" :title="v.total != null && v.carry ? `${v.perYear} Tage für ${v.year} und ${dez(v.carry)} Resturlaub aus ${v.year - 1}` : undefined">
        <div class="ring" :style="{ '--p': v.total ? Math.round((leftDays! / v.total) * 100) + '%' : '100%' }"><b>{{ dez(v.total != null ? leftDays! : v.used) }}</b></div>
        <div class="w"><b>Urlaub {{ v.year }}</b><small>{{ v.total != null ? `von ${dez(v.total)} Tagen übrig` : 'Tage eingetragen' }}</small><span v-if="nextLabel" class="tag" title="Nächster Urlaub"><Icon name="sun" /> ab {{ nextLabel }}</span></div>
      </div>
      <div class="sh"><span>Arten</span></div>
      <div v-for="[k, a] in kinds" :key="k" class="crow" :class="{ off: cal.vis[k] === false }" @click="toggle(k)">
        <span class="chk" :style="{ borderColor: a.color, background: cal.vis[k] !== false ? a.color : 'transparent' }"><svg v-if="cal.vis[k] !== false" viewBox="0 0 16 16"><path d="m3 8.5 3 3 7-7" /></svg></span><span class="n">{{ a.name }}</span>
      </div>
      <template v-if="others.length">
        <div class="sh"><span>Workspace</span></div>
        <div v-for="m in others" :key="m.id" class="crow" :class="{ off: cal.vis['m' + m.id] === false }" @click="toggle('m' + m.id)">
          <span class="chk" :style="{ borderColor: m.color, background: cal.vis['m' + m.id] !== false ? m.color : 'transparent' }"><svg v-if="cal.vis['m' + m.id] !== false" viewBox="0 0 16 16"><path d="m3 8.5 3 3 7-7" /></svg></span><span class="n">{{ m.name }}</span>
        </div>
      </template>
      <div class="sh"><span style="flex:1">Abonniert</span><span class="tbwrap"><IconButton icon="plus" title="Kalender abonnieren" class="sm" @click="openSub()" /></span></div>
      <div v-for="x in cal.subscriptions" :key="x.id" class="crow subrow" :class="{ off: cal.vis['s' + x.id] === false }" :title="x.error ?? ''" @click="toggle('s' + x.id)">
        <span class="chk" :style="{ borderColor: x.color, background: cal.vis['s' + x.id] !== false ? x.color : 'transparent' }"><svg v-if="cal.vis['s' + x.id] !== false" viewBox="0 0 16 16"><path d="m3 8.5 3 3 7-7" /></svg></span><span class="n">{{ x.name }}</span>
        <Icon v-if="x.error" name="spam" class="suberr" /><IconButton icon="dots" title="Abo bearbeiten" class="sm submore" @click.stop="openSub(x)" />
      </div>
      <div class="sh"><span style="flex:1">Terminlinks</span><span class="tbwrap"><IconButton icon="plus" title="Terminlink erstellen" class="sm" @click="newLink()" /></span></div>
      <div v-for="l in bk.open" :key="l.id" class="crow bkrow" @click="bk.show = l"><Icon :name="kindOf(l.kind).icon" /><span class="n">{{ l.title || 'Termin' }}<small>{{ leftText(l) }}</small></span></div>
      <div v-for="l in bk.booked" :key="l.id" class="crow bkrow" @click="openBooked(l.start)"><Icon name="check" /><span class="n">{{ l.title || 'Termin' }}<small>{{ l.guest }} · {{ startText(l) }}</small></span></div>
      </template>
    </div>
    <TaskList v-if="showTasks" />
    <AgendaView v-else-if="narrow" />
    <WeekView v-else-if="cal.view === 'week'" />
    <MonthView v-else />
  </div>
  <button v-if="narrow" class="fab" type="button" :title="showTasks ? 'Neue Aufgabe' : 'Neuer Eintrag'" :aria-label="showTasks ? 'Neue Aufgabe' : 'Neuer Eintrag'" @click="fab"><Icon name="plus" /></button>
  <div v-if="askNotify" class="remind"><Icon name="bell" /><div class="w"><b>Erinnerungen als Meldung zeigen?</b></div>
    <div class="rbtns"><button type="button" class="btn" @click="laterNotify">Später</button><button type="button" class="btn sug" @click="allowNotify">Erlauben</button></div></div>
  <EventPopover v-if="cal.ev" :key="cal.ev.id + cal.ev.occ" />
  <EventDialog v-if="cal.edit" :key="String(cal.edit.id ?? 'neu')" />
  <TaskDialog v-if="tk.edit" :key="String(tk.edit.id ?? 'neu')" />
  <BookingDialogs />
  <AppDialog v-if="sub && !sub.del" :title="sub.id ? 'Abo bearbeiten' : 'Kalender abonnieren'" :action="sub.id ? 'Speichern' : 'Abonnieren'" :busy="sub.busy" :disabled="!sub.id && !sub.url.trim()" @close="sub = null" @act="saveSub">
    <div v-if="sub.error" class="err">{{ sub.error }}</div>
    <label v-if="!sub.id" class="field"><span>Link zum Kalender</span><input v-model="sub.url" class="inp" placeholder="webcal://, https://, Dropbox- oder Nextcloud-Link" autocomplete="off" @blur="previewSub" @keydown.enter="previewSub"></label>
    <div v-if="sub.preview" class="vacinfo"><Icon name="globe" /><span><b>{{ sub.preview.name || 'Kalender' }}</b> · {{ sub.preview.count === 1 ? '1 Eintrag' : sub.preview.count + ' Einträge' }} gefunden</span></div>
    <div v-if="sub.checking" class="vacinfo"><span class="spin"></span><span>Kalender wird geprüft …</span></div>
    <label v-if="sub.id || sub.preview" class="field"><span>Name</span><input v-model="sub.name" class="inp" maxlength="120"></label>
    <div v-if="sub.id || sub.preview" class="field"><span>Farbe</span><Swatches v-model="sub.color" :colors="SUBCOLORS" /></div>
    <div v-if="sub.id" class="group" style="margin:14px 0 0"><div class="prow"><div class="w">Abo entfernen<small>{{ sub.url }}</small></div><button type="button" class="btn dest" @click="sub.del = true">Entfernen …</button></div></div>
  </AppDialog>
  <AppDialog v-if="sub?.del" :title="`„${sub.name}“ entfernen?`" confirm danger action="Entfernen" @close="sub.del = false" @act="removeSub">
    <p style="margin:0">Die Einträge dieses Kalenders verschwinden aus deinem Kalender.</p>
  </AppDialog>
</template>
