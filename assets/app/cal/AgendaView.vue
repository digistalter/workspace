<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import PeopleStack from './PeopleStack.vue'
import TodoMarks from './TodoMarks.vue'
import { api, toast } from '../api'
import { addDays, agendaStart, parse, cal, color, isOther, load, member, visible, WD, wdIdx, ymd, MONTHS, bdayTitle, routinesOn, type CalEvent } from './store'

// Handy-Ansicht: fortlaufende Liste wie ein Terminplan. Datum links, Einträge als Karten, leere Tage zusammengefasst.
const today = ref(ymd(new Date()))
const now = ref(new Date())
let tick = 0
onMounted(() => { tick = window.setInterval(() => { now.value = new Date(); today.value = ymd(now.value) }, 60000) })
onUnmounted(() => window.clearInterval(tick))

// Urlaub der anderen steht als Kopf neben dem Tag, nicht als eigene Karte
const othersVac = (e: CalEvent) => e.kind === 'vac' && isOther(e)
const covers = (e: CalEvent, k: string) => {
  const sd = e.start.slice(0, 10)
  // Endet ein Termin um Mitternacht, gehört der Folgetag nicht mehr dazu
  const ed = !e.allDay && e.end.slice(11) === '00:00' && e.end.slice(0, 10) > sd ? ymd(addDays(parse(e.end), -1)) : e.end.slice(0, 10)
  return sd <= k && ed >= k
}
const vacPeople = (k: string) => [...new Set(cal.events.filter((e) => e.allDay && othersVac(e) && visible(e) && covers(e, k)).map((e) => e.owner))]
const entries = (k: string) => cal.events.filter((e) => visible(e) && !othersVac(e) && covers(e, k)).sort((a, b) => Number(b.allDay) - Number(a.allDay) || a.start.localeCompare(b.start))
const people = (k: string) => vacPeople(k).length + (cal.presence[k]?.people.length ?? 0)

type Extra = { key: string; title: string; sub: string; color: string }
const extras = (k: string): Extra[] => [
  ...(cal.holidays[k] ? [{ key: 'h', title: cal.holidays[k], sub: 'Feiertag', color: '#8a8a85' }] : []),
  ...(cal.birthdays[k] ?? []).map((b) => ({ key: 'b' + b.id, title: bdayTitle(b), sub: 'Geburtstag', color: '#c2457a' })),
]
const hasRt = (k: string) => cal.vis.task !== false && routinesOn(k).length > 0
const hasDue = (k: string) => cal.vis.task !== false && cal.todo.due.some((r) => r.date === k)

type Row =
  | { t: 'month'; key: string; label: string }
  | { t: 'gap'; key: string; label: string }
  | { t: 'day'; key: string; d: Date; k: string; list: CalEvent[]; extras: Extra[] }
const rows = computed<Row[]>(() => {
  const out: Row[] = []
  const s = agendaStart()
  let gap: Date[] = []
  const flush = () => {
    if (!gap.length) return
    const a = gap[0], b = gap[gap.length - 1]
    const label = gap.length === 1 ? `${WD[wdIdx(a)]}, ${a.getDate()}. ${MONTHS[a.getMonth()].slice(0, 3)}.`
      : a.getMonth() === b.getMonth() ? `${a.getDate()}.–${b.getDate()}. ${MONTHS[b.getMonth()].slice(0, 3)}.` : `${a.getDate()}. ${MONTHS[a.getMonth()].slice(0, 3)}. – ${b.getDate()}. ${MONTHS[b.getMonth()].slice(0, 3)}.`
    out.push({ t: 'gap', key: 'g' + ymd(a), label: label.replace('Mai.', 'Mai') + ' · keine Termine' })
    gap = []
  }
  for (let i = 0; i < cal.agendaDays; i++) {
    const d = addDays(s, i), k = ymd(d)
    if (i > 0 && d.getDate() === 1) { flush(); out.push({ t: 'month', key: 'm' + k, label: MONTHS[d.getMonth()] + (d.getFullYear() !== new Date().getFullYear() ? ' ' + d.getFullYear() : '') }) }
    const list = entries(k), ex = extras(k)
    if (k !== today.value && !list.length && !ex.length && !hasRt(k) && !hasDue(k) && !people(k)) { gap.push(d); continue }
    flush()
    out.push({ t: 'day', key: k, d, k, list, extras: ex })
  }
  flush()
  return out
})

/** Uhrzeit je Tag: über mehrere Tage „ab“ und „bis“ */
function time(e: CalEvent, k: string) {
  if (e.allDay) {
    const n = Math.round((parse(e.end.slice(0, 10)).getTime() - parse(e.start.slice(0, 10)).getTime()) / 864e5) + 1
    return n > 1 ? `Tag ${Math.round((parse(k).getTime() - parse(e.start.slice(0, 10)).getTime()) / 864e5) + 1} von ${n}` : 'ganztags'
  }
  const sd = e.start.slice(0, 10), ed = e.end.slice(0, 10)
  if (sd === ed) return `${e.start.slice(11)}–${e.end.slice(11)}`
  if (sd === k) return 'ab ' + e.start.slice(11)
  if (ed === k) return 'bis ' + e.end.slice(11)
  return 'ganztags'
}
function sub(e: CalEvent, k: string) {
  const parts = [time(e, k)]
  if (e.tasks?.length) parts.push(`${e.tasks.filter((x) => x.done).length}/${e.tasks.length} erledigt`)
  else if (e.location) parts.push(e.location)
  if (isOther(e)) parts.push(member(e.owner)?.first ?? '')
  else if (e.kind === 'sub' && e.subName) parts.push(e.subName)
  return parts.filter(Boolean).join(' · ')
}
const cardStyle = (e: CalEvent) => {
  const c = color(e)
  return isOther(e) || e.free
    ? { borderColor: `color-mix(in srgb, ${c} 75%, transparent)`, color: `color-mix(in srgb, ${c} 40%, var(--ink))` }
    : { background: c }
}
// Jetzt-Linie: vor dem ersten heutigen Termin, der noch nicht begonnen hat
const nowAt = (list: CalEvent[]) => {
  const t = ymd(now.value) + 'T' + now.value.toTimeString().slice(0, 5)
  const i = list.findIndex((e) => !e.allDay && e.start >= t)
  return i === -1 ? list.length : i
}

async function toggleHome(k: string, home: boolean) { try { await api('POST', '/api/workplace', { date: k, place: home ? 'home' : 'office' }); load() } catch (e) { toast((e as Error).message) } }

// Monat oben in der Kopfzeile folgt dem Scrollen; unten wird nachgeladen
const root = ref<HTMLElement | null>(null)
let more = false
function onScroll() {
  const el = root.value
  if (!el) return
  const top = el.scrollTop + 4
  let k = ''
  for (const d of el.querySelectorAll<HTMLElement>('[data-day]')) { if (d.offsetTop > top) break; k = d.dataset.day! }
  cal.agendaTop = k || ymd(agendaStart())
  if (!more && !cal.loading && cal.agendaDays < 366 && el.scrollTop + el.clientHeight > el.scrollHeight - 600) {
    more = true; cal.agendaDays += 28
    load().finally(() => { more = false })
  }
}
watch(() => cal.agendaJump, () => nextTick(() => root.value?.scrollTo({ top: 0, behavior: 'smooth' })))
watch(rows, () => nextTick(onScroll))
onMounted(() => nextTick(onScroll))
</script>

<template>
  <div ref="root" class="agenda" @scroll.passive="onScroll">
    <template v-for="r in rows" :key="r.key">
      <div v-if="r.t === 'month'" class="amonth" :data-day="r.key.slice(1)">{{ r.label }}</div>
      <div v-else-if="r.t === 'gap'" class="agap">{{ r.label }}</div>
      <div v-else class="aday" :class="{ today: r.k === today }" :data-day="r.k">
        <div class="adate"><small>{{ WD[wdIdx(r.d)] }}</small><b>{{ r.d.getDate() }}</b></div>
        <div class="aglist">
          <div v-if="people(r.k) || (r.k === today && cal.presence[r.k]?.canHome)" class="aprs">
            <PeopleStack :vac="vacPeople(r.k)" :presence="cal.presence[r.k]" :max="5" label @home="toggleHome(r.k, $event)" />
          </div>
          <div v-if="hasRt(r.k)" class="atodo"><TodoMarks :day="r.k" part="routines" block /></div>
          <div v-for="x in r.extras" :key="x.key" class="agcard" :style="{ background: x.color }"><b>{{ x.title }}</b><small>{{ x.sub }}</small></div>
          <template v-for="(e, i) in r.list" :key="e.id + e.occ">
            <div v-if="r.k === today && i === nowAt(r.list)" class="anow"><i></i></div>
            <button type="button" class="agcard" :class="{ other: isOther(e) || e.free, cancelled: e.cancelled, declined: e.myStatus === 'no' }" :style="cardStyle(e)" @click="cal.ev = e">
              <i v-if="e.unseen" class="evnew" title="Geändert"></i>
              <b>{{ e.cancelled ? 'Abgesagt: ' : '' }}{{ e.title || 'Belegt' }}</b><small>{{ sub(e, r.k) }}</small>
            </button>
          </template>
          <div v-if="r.k === today && r.list.length && nowAt(r.list) === r.list.length" class="anow"><i></i></div>
          <div v-if="hasDue(r.k)" class="atodo"><TodoMarks :day="r.k" part="due" block /></div>
          <div v-if="r.k === today && !r.list.length && !r.extras.length && !hasRt(r.k) && !hasDue(r.k)" class="anone">Keine Termine</div>
        </div>
      </div>
    </template>
  </div>
</template>
