<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue'
import Icon from '../components/Icon.vue'
import PeopleStack from './PeopleStack.vue'
import TodoMarks from './TodoMarks.vue'
import { dropTask } from './tasks'
import { api, avStyle, state, toast } from '../api'
import {
  addDays, blockStyle, cal, chipStyle, color, hm, icon, isOther, load, local, member, parse, startOfWeek, visible, WD, wdIdx, ymd,
  type CalEvent, bdayTitle, dayName, dur, routinesOn,
} from './store'

const HH = 44 // Pixel je Stunde
const SNAP = 0.25 // 15 Minuten
const grid = ref<HTMLElement | null>(null)
const now = ref(new Date())
let timer = 0
// Kopf und Ganztags-Zeile lassen rechts so viel frei, wie der Scrollbalken des Rasters breit ist: Linien bleiben bündig
const sbw = ref(0)
const ro = new ResizeObserver(() => { if (grid.value) sbw.value = grid.value.offsetWidth - grid.value.clientWidth })
onMounted(async () => {
  await nextTick()
  if (grid.value) { grid.value.scrollTop = 7 * HH - 8; ro.observe(grid.value) }
  timer = window.setInterval(() => (now.value = new Date()), 60000)
})
onUnmounted(() => { window.clearInterval(timer); ro.disconnect() })

const days = computed(() => { const s = startOfWeek(cal.anchor); return Array.from({ length: 7 }, (_, i) => addDays(s, i)) })
const today = computed(() => ymd(now.value))
const hours = Array.from({ length: 24 }, (_, h) => h)

// ---------- Ganztägige Zeile ----------
// Feiertage, Geburtstage und der Urlaub der anderen stehen im Tageskopf. Alles andere läuft als Balken über die Tage,
// zuerst mehrtägige; eingeklappt höchstens zwei Zeilen, der Rest als „+2 weitere“ je Tag.
const keys = computed(() => days.value.map(ymd))
// Gibt es in der Woche einen Feiertag, bekommen alle Tagesköpfe die Zeile dafür (gleiche Höhe)
const weekHol = computed(() => cal.vis.hol && keys.value.some((k) => cal.holidays[k]))
const othersVac = (e: CalEvent) => e.kind === 'vac' && isOther(e)
const allDone = (e: CalEvent) => !!e.tasks?.length && e.tasks.every((t) => t.done)
function vacPeople(d: Date) {
  const k = ymd(d)
  const ids = cal.events.filter((e) => e.allDay && othersVac(e) && visible(e) && e.start.slice(0, 10) <= k && e.end.slice(0, 10) >= k).map((e) => e.owner)
  return [...new Set(ids)]
}
interface Bar { e?: CalEvent; bday?: string; due?: number; rt?: boolean; a: number; b: number; row: number }
const allOpen = ref(false)
const lane = computed(() => {
  const ks = keys.value, first = ks[0], last = ks[ks.length - 1]
  const list = cal.events.filter((e) => e.allDay && visible(e) && !othersVac(e) && e.start.slice(0, 10) <= last && e.end.slice(0, 10) >= first)
  const items: Omit<Bar, 'row'>[] = list.map((e) => ({ e, a: Math.max(0, ks.indexOf(e.start.slice(0, 10))), b: e.end.slice(0, 10) > last ? ks.length - 1 : ks.indexOf(e.end.slice(0, 10)) }))
  items.sort((x, y) => (y.b - y.a) - (x.b - x.a) || Number(!x.e) - Number(!y.e) || Number(!!x.e && allDone(x.e)) - Number(!!y.e && allDone(y.e)) || x.a - y.a || (x.e?.title ?? '').localeCompare(y.e?.title ?? ''))
  // Fälligkeiten (Fähnchen) und Routinen (ein Eintrag je Tag) der eigenen Aufgaben
  if (cal.vis.task !== false) {
    ks.forEach((k, i) => {
      cal.todo.due.filter((d) => d.date === k).forEach((d) => items.push({ due: d.id, a: i, b: i }))
      if (routinesOn(k).length) items.push({ rt: true, a: i, b: i })
    })
  }
  if (allOpen.value && cal.vis.bday) ks.forEach((k, i) => (cal.birthdays[k] ?? []).forEach((b) => items.push({ bday: bdayTitle(b), a: i, b: i })))
  // Zeilen vergeben: erster freier Platz
  const used: boolean[][] = []
  const bars: Bar[] = items.map((it) => {
    let row = 0
    while (used[row]?.slice(it.a, it.b + 1).some(Boolean)) row++
    used[row] ??= Array(ks.length).fill(false)
    for (let i = it.a; i <= it.b; i++) used[row][i] = true
    return { ...it, row }
  })
  const count = ks.map((_, i) => bars.filter((x) => x.a <= i && x.b >= i).length)
  if (allOpen.value) return { bars, more: [] as { i: number; n: number }[], rows: Math.max(1, used.length) + 1, extra: true }
  const over = ks.map((_, i) => count[i] > 2)
  const shown = bars.filter((x) => x.row === 0 || (x.row === 1 && !over.slice(x.a, x.b + 1).some(Boolean)))
  const more = ks.map((_, i) => ({ i, n: count[i] - shown.filter((x) => x.a <= i && x.b >= i).length })).filter((m) => m.n > 0)
  return { bars: shown, more, rows: Math.max(1, Math.min(2, used.length)), extra: false }
})
const half = (e: CalEvent) => (e.halfStart || e.halfEnd ? ' · ½' : '')

// Zeitlich festgelegte Einträge je Tag, mit Lage nebeneinander (bis zwei) oder überlappend wie Karten (ab drei)
interface Placed { e: CalEvent; top: number; height: number; style: Record<string, string> }
function timed(d: Date): Placed[] {
  const k = ymd(d), next = ymd(addDays(d, 1))
  const list = cal.events.filter((e) => !e.allDay && visible(e) && e.start < next + 'T00:00' && e.end > k + 'T00:00')
  const span = (e: CalEvent): [number, number] => {
    const s = e.start.slice(0, 10) < k ? 0 : hours2(e.start)
    const en = e.end.slice(0, 10) > k ? 24 : hours2(e.end)
    return [s, Math.max(en, s + 0.25)]
  }
  // Als frei angezeigte Einträge liegen hinten in voller Breite; echte Termine darüber, links etwas eingerückt
  const hit = (a: [number, number], b: [number, number]) => b[0] < a[1] && a[0] < b[1]
  return list.map((e) => {
    const [s, en] = span(e)
    const overl = list.filter((o) => o !== e && !!o.free === !!e.free && hit([s, en], span(o)))
    const group = [e, ...overl].sort((a, b) => a.start.localeCompare(b.start) || a.id - b.id)
    const n = group.length, i = group.indexOf(e)
    const a0 = !e.free && list.some((o) => o.free && hit([s, en], span(o))) ? 22 : 0, w = 100 - a0
    const pos: Record<string, string> = n < 3
      ? { left: `calc(${a0 + (i * w) / n}% + 3px)`, right: 'auto', width: `calc(${w / n}% - 6px)` }
      : { left: `calc(${a0 + (i * w * 0.4) / (n - 1)}% + 3px)`, right: 'auto', width: `calc(${w * 0.6}% - 6px)`, zIndex: String(i + 1) }
    if (e.free) pos.zIndex = '0'
    return { e, top: s * HH + 1, height: (en - s) * HH - 2, style: pos }
  })
}
const hours2 = (s: string) => { const d = parse(s); return d.getHours() + d.getMinutes() / 60 }
const faces = (e: CalEvent) => [{ id: e.owner, status: 'host' }, ...(e.with ?? [])].filter((p) => p.status !== 'no')
const doneCount = (e: CalEvent) => (e.tasks ?? []).filter((t) => t.done).length

// Homeoffice-Leiste
async function toggleHome(d: Date, home: boolean) {
  try {
    await api('POST', '/api/workplace', { date: ymd(d), place: home ? 'home' : 'office' })
    toast(`${dayName(d)}: ${home ? 'Homeoffice' : 'kein Homeoffice'}`)
    load()
  } catch (e) { toast((e as Error).message) }
}

// ---------- Aufgabe aus der Seitenleiste in die Woche ziehen ----------
function dropHour(ev: DragEvent): number {
  const el = (ev.currentTarget as HTMLElement).getBoundingClientRect()
  return Math.max(0, Math.min(23, Math.floor(((ev.clientY - el.top) / HH) / SNAP) * SNAP))
}
function dragOver(ev: DragEvent, d: Date) {
  if (!ev.dataTransfer?.types.includes('application/x-ws-task')) return
  ev.preventDefault()
  ev.dataTransfer.dropEffect = 'copy'
  const h = dropHour(ev)
  ghost.value = { d: ymd(d), s: h, e: h + 1, label: `${fmt(h)}–${fmt(h + 1)}`, c: color({ kind: 'task' } as CalEvent) }
}
async function dropOn(ev: DragEvent, d: Date) {
  const id = Number(ev.dataTransfer?.getData('application/x-ws-task'))
  ghost.value = null
  if (!id) return
  ev.preventDefault()
  const start = new Date(d); start.setHours(0, dropHour(ev) * 60, 0, 0)
  await dropTask(id, start)
  load()
}

// ---------- Klicken und Ziehen ----------
interface Drag { kind: 'new' | 'move'; d: Date; h0: number; el?: HTMLElement; e?: CalEvent; offset?: number; len?: number; to?: { d: Date; s: number }; moved: boolean; copy?: boolean }
let P: Drag | null = null
const ghost = ref<null | { d: string; s: number; e: number; label: string; c: string }>(null)

function slotAt(ev: PointerEvent): { d: Date; h: number } | null {
  const el = (document.elementFromPoint(ev.clientX, ev.clientY) as HTMLElement | null)?.closest<HTMLElement>('.day')
  if (!el) return null
  const r = el.getBoundingClientRect()
  const h = Math.max(0, Math.min(24 - SNAP, Math.floor(((ev.clientY - r.top) / HH) / SNAP) * SNAP))
  return { d: parse(el.dataset.d!), h }
}
function down(ev: PointerEvent, d: Date, e?: CalEvent) {
  if (ev.button !== 0) return
  const s = slotAt(ev)
  if (!s) return
  if (e) {
    if (!e.host || e.kind === 'busy' || e.cancelled) return
    P = { kind: 'move', d, h0: s.h, e, offset: s.h - (e.start.slice(0, 10) === ymd(d) ? hours2(e.start) : 0), len: (parse(e.end).getTime() - parse(e.start).getTime()) / 3600000, moved: false }
  } else {
    P = { kind: 'new', d: s.d, h0: s.h, moved: false }
  }
  window.addEventListener('pointermove', move)
  window.addEventListener('pointerup', up, { once: true })
}
function move(ev: PointerEvent) {
  if (!P) return
  const s = slotAt(ev)
  if (!s) return
  if (P.kind === 'new') {
    if (s.h === P.h0 && ymd(s.d) === ymd(P.d)) return
    P.moved = true
    const a = Math.min(P.h0, s.h), b = Math.max(P.h0, s.h) + SNAP
    P.to = { d: P.d, s: a }
    ghost.value = { d: ymd(P.d), s: a, e: b, label: `${fmt(a)}–${fmt(b)}`, c: '#3b82c4' }
    P.len = b - a
  } else {
    const start = Math.max(0, Math.min(24 - SNAP, Math.round((s.h - P.offset!) / SNAP) * SNAP))
    if (!P.moved && start === hours2(P.e!.start) && ymd(s.d) === P.e!.start.slice(0, 10)) return
    P.moved = true
    P.copy = ev.ctrlKey || ev.metaKey
    P.to = { d: s.d, s: start }
    document.body.classList.add('evdragging')
    ghost.value = { d: ymd(s.d), s: start, e: start + P.len!, label: `${P.e!.title} · ${fmt(start)}–${fmt(start + P.len!)}${P.copy ? ' · Kopie' : ''}`, c: color(P.e!) }
  }
}
async function up() {
  window.removeEventListener('pointermove', move)
  document.body.classList.remove('evdragging')
  const p = P; P = null; ghost.value = null
  if (!p) return
  if (p.kind === 'new') {
    const s = p.moved && p.to ? p.to.s : p.h0
    const len = p.moved ? p.len! : 1
    const start = new Date(p.d); start.setHours(0, s * 60)
    cal.edit = { isNew: true, kind: 'event', title: '', start: local(start), end: local(new Date(start.getTime() + len * 3600000)), allDay: false }
    return
  }
  if (!p.moved || !p.to || !p.e) { cal.ev = p.e ?? null; return }
  const e = p.e
  const start = new Date(p.to.d); start.setHours(0, p.to.s * 60)
  const end = new Date(start.getTime() + p.len! * 3600000)
  const where = `${dayName(start)}, ${hm(start)}`
  try {
    if (p.copy) {
      await api('POST', '/api/events', { kind: e.kind, title: e.title, start: local(start), end: local(end), location: e.location, note: e.note, private: e.private, reminder: e.reminder, travel: e.travel, buffer: e.buffer, ...(e.taskId ? { taskId: e.taskId, items: e.taskItems ?? null } : { tasks: (e.tasks ?? []).map((t) => ({ t: t.t, done: false })) }) })
      toast(`Kopiert auf ${where}`)
    } else {
      const old = { start: e.start, end: e.end }
      await api('PATCH', `/api/events/${e.id}`, { start: local(start), end: local(end), allDay: false, ...(e.repeat ? { scope: 'one', occ: e.occ } : {}) })
      toast(`Verschoben auf ${where}`, e.repeat ? undefined : async () => { await api('PATCH', `/api/events/${e.id}`, old); load() })
    }
    load()
  } catch (x) { toast((x as Error).message) }
}
function newDay(d: Date) { cal.edit = { isNew: true, kind: 'event', title: '', start: ymd(d), end: ymd(d), allDay: true } }
const fmt = (h: number) => `${String(Math.floor(h)).padStart(2, '0')}:${String(Math.round((h % 1) * 60)).padStart(2, '0')}`
const nowTop = computed(() => (now.value.getHours() + now.value.getMinutes() / 60) * HH)
const isPast = (e: CalEvent) => e.end < local(now.value)
function open(e: CalEvent) { if (!P) cal.ev = e }
</script>

<template>
  <div class="week" id="week" :style="{ '--sbw': sbw + 'px' }">
    <div class="gut" style="border-bottom:1px solid var(--line-soft)"></div>
    <div v-for="d in days" :key="'h' + ymd(d)" class="dh" :class="{ today: ymd(d) === today, hol: cal.holidays[ymd(d)] && cal.vis.hol }">
      {{ WD[wdIdx(d)] }}<b>{{ d.getDate() }}</b>
      <span v-if="weekHol" class="holname" :title="cal.holidays[ymd(d)]">{{ cal.vis.hol ? cal.holidays[ymd(d)] ?? '' : '' }}</span>
      <PeopleStack :vac="vacPeople(d)" :presence="cal.presence[ymd(d)]" @home="toggleHome(d, $event)">
        <button v-if="cal.vis.bday && cal.birthdays[ymd(d)]?.length" type="button" class="bdayic" :title="(cal.birthdays[ymd(d)] ?? []).map(bdayTitle).join(', ')" @click="allOpen = true"><Icon name="cake" /></button>
      </PeopleStack>
    </div>
    <div class="sbf"></div>
    <div class="gut" style="border-bottom:1px solid var(--line-soft);padding-top:6px">ganztags</div>
    <div class="alllane" :style="{ gridTemplateRows: `repeat(${lane.rows}, 22px)` }">
      <div v-for="(d, i) in days" :key="'a' + ymd(d)" class="allday" :class="{ hol: cal.holidays[ymd(d)] && cal.vis.hol }" :style="{ gridColumn: i + 1, gridRow: `1 / span ${lane.rows}` }" title="Ganztägigen Eintrag anlegen" @click.self="newDay(d)"></div>
      <template v-for="x in lane.bars" :key="x.e ? x.e.id + x.e.occ : x.due ? 'd' + x.due + x.a : x.rt ? 'r' + x.a : 'b' + x.a + x.bday">
        <TodoMarks v-if="x.due" :day="keys[x.a]" part="due" :id="x.due" :style="{ gridColumn: `${x.a + 1} / ${x.b + 2}`, gridRow: String(x.row + 1) }" />
        <TodoMarks v-else-if="x.rt" :day="keys[x.a]" part="routines" :style="{ gridColumn: `${x.a + 1} / ${x.b + 2}`, gridRow: String(x.row + 1) }" />
        <span v-else-if="x.bday" class="chip" :style="{ background: '#c2457a', gridColumn: `${x.a + 1} / ${x.b + 2}`, gridRow: x.row + 1 }"><Icon name="cake" /> {{ x.bday }}</span>
        <span v-else-if="x.e" class="chip" :class="{ done: allDone(x.e), cont: x.e.start.slice(0, 10) < keys[0] }" :style="{ ...chipStyle(x.e), gridColumn: `${x.a + 1} / ${x.b + 2}`, gridRow: x.row + 1 }" @click="cal.ev = x.e">
          <i v-if="isOther(x.e) && !x.e.with?.length" class="evwho" :style="avStyle(member(x.e.owner))" :title="member(x.e.owner)?.first">{{ member(x.e.owner)?.name[0] }}</i>
          <Icon :name="icon(x.e)" /> {{ x.e.title }}{{ isOther(x.e) ? ' · ' + member(x.e.owner)?.first : '' }}{{ half(x.e) }}
        </span>
      </template>
      <button v-for="m in lane.more" :key="'m' + m.i" type="button" class="amore" :style="{ gridColumn: m.i + 1, gridRow: 2 }" @click="allOpen = true">+{{ m.n }} {{ m.n === 1 ? 'weiterer' : 'weitere' }}</button>
      <button v-if="lane.extra" type="button" class="aless" :style="{ gridRow: lane.rows }" @click="allOpen = false">Weniger anzeigen</button>
    </div>
    <div class="sbf"></div>
    <div ref="grid" class="grid">
      <div class="hours"><div v-for="h in hours" :key="h">{{ h ? h + ':00' : '' }}</div></div>
      <div v-for="d in days" :key="'d' + ymd(d)" class="day" :class="{ past: ymd(d) < today, isToday: ymd(d) === today, hol: cal.holidays[ymd(d)] && cal.vis.hol }" :data-d="ymd(d)" :style="{ height: 24 * HH + 'px' }" @pointerdown.self="down($event, d)" @dragover="dragOver($event, d)" @dragleave="ghost = null" @drop="dropOn($event, d)">
        <div v-if="ymd(d) === today" class="nowline" :style="{ top: nowTop + 'px' }"></div>
        <template v-for="p in timed(d)" :key="p.e.id + p.e.occ">
          <div v-if="p.e.travel && !p.e.busy && p.e.start.slice(0, 10) === ymd(d)" class="travel" :style="{ ...p.style, top: p.top - p.e.travel / 60 * HH + 'px', height: p.e.travel / 60 * HH - 2 + 'px', '--c': color(p.e) }"><Icon name="car" /> {{ dur(p.e.travel) }}</div>
          <div v-if="p.e.buffer && !p.e.busy && p.e.end.slice(0, 10) === ymd(d)" class="travel" :style="{ ...p.style, top: p.top + p.height + 2 + 'px', height: p.e.buffer / 60 * HH - 2 + 'px', '--c': color(p.e) }"><Icon name="car" /> {{ dur(p.e.buffer) }}</div>
          <div class="ev" :class="{ dim: isPast(p.e), other: isOther(p.e), busy: p.e.busy, free: p.e.free, bare: p.e.free && !p.e.title, declined: p.e.myStatus === 'no', cancelled: p.e.cancelled, evstack: timed(d).length >= 3, alldone: p.e.tasks?.length && doneCount(p.e) === p.e.tasks.length }"
            :data-move="p.e.host && !p.e.cancelled ? 1 : null" :style="{ ...blockStyle(p.e), top: p.top + 'px', height: p.height + 'px', ...p.style }"
            @pointerdown.stop="down($event, d, p.e)" @click.stop="open(p.e)">
            <i v-if="isOther(p.e) && !p.e.with?.length" class="evwho" :style="avStyle(member(p.e.owner))" :title="member(p.e.owner)?.first">{{ member(p.e.owner)?.name[0] }}</i>
            <i v-if="p.e.unseen" class="evnew" title="Geändert"></i>
            <b v-if="p.e.title || !p.e.free"><Icon :name="icon(p.e)" /> {{ p.e.cancelled ? 'Abgesagt: ' : '' }}{{ p.e.title }}</b>
            <span v-if="p.e.title || !p.e.free" class="evt">{{ p.e.start.slice(11) }}–{{ p.e.end.slice(11) }}{{ isOther(p.e) && !p.e.with?.length ? ' · ' + member(p.e.owner)?.first : '' }}</span>
            <span v-if="p.e.with?.length && !p.e.busy" class="who"><i v-for="f in faces(p.e)" :key="f.id" :class="f.status" :style="avStyle(member(f.id))" :title="member(f.id)?.first">{{ member(f.id)?.name[0] }}</i></span>
            <div v-if="p.e.tasks?.length && !p.e.busy" class="tp" :style="{ '--c': color(p.e) }"><span class="segs"><i v-for="(t, i) in p.e.tasks" :key="i" :class="{ on: t.done, nx: !t.done && i === doneCount(p.e) }"></i></span><em>{{ doneCount(p.e) }}/{{ p.e.tasks.length }}</em></div>
          </div>
        </template>
        <div v-if="ghost && ghost.d === ymd(d)" class="evghost" :style="{ top: ghost.s * HH + 1 + 'px', height: (ghost.e - ghost.s) * HH - 2 + 'px', '--c': ghost.c }"><b>{{ ghost.label }}</b></div>
      </div>
    </div>
  </div>
</template>
