import { reactive } from 'vue'
import { api, state, toast, pref } from '../api'
import { sampleEvents, tourOn } from '../sample'
import { loadTasks } from './tasks'

// ---------- Typen ----------
export interface CalMember { id: number; name: string; first: string; color: string; avatar?: string | null; details: boolean; workdays: number[] }
export interface CalEvent {
  id: number; occ: string; owner: number; start: string; end: string; allDay: boolean; mine: boolean; host: boolean; busy: boolean; repeat: boolean
  kind: 'event' | 'task' | 'vac' | 'busy' | 'hol' | 'sub'; title: string
  sub?: number; subName?: string; color?: string
  location?: string; note?: string; private?: boolean; free?: boolean; reminder?: number | null; travel?: number; buffer?: number
  tasks?: { t: string; done: boolean; who?: number | null }[]; taskId?: number | null; taskItems?: number[] | null; due?: string | null; repeatRule?: string; with?: { id: number; status: string }[]; myStatus?: string | null
  guests?: { email: string; name: string; status: string }[]; guestAccount?: number | null
  unseen?: boolean; changeNote?: string | null; cancelled?: boolean; vacationDays?: Record<string, number> | null; halfStart?: boolean; halfEnd?: boolean
}
export interface DueMark { id: number; title: string; date: string; done: boolean; late: boolean }
export interface RoutineMark { id: number; title: string; date: string; rhythm: string; done: boolean; items: { t: string; who: number | null; done: boolean }[] }
export interface Presence { people: { id: number; state: 'home' | 'off' }[]; canHome: boolean }
export interface VacSummary { year: number; used: number; total: number | null; perYear: number | null; carry: number; next: string | null }

// ---------- Arten (Farbe = Art, auch bei anderen) ----------
export const ARTEN = {
  event: { name: 'Termin', color: '#3b82c4', icon: 'cal' },
  task: { name: 'Arbeitsblock', color: '#2e9d76', icon: 'check' },
  vac: { name: 'Urlaub', color: '#e8a33d', icon: 'sun' },
  bday: { name: 'Geburtstage', color: '#c2457a', icon: 'cake' },
  hol: { name: 'Feiertage', color: '#8a8a85', icon: 'flag' },
} as const
export const GREY = '#8a8a85'

// ---------- Datum ----------
export const WD = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So']
export const WDL = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag']
export const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember']
export const ymd = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
export const parse = (s: string) => { const [d, t] = s.split('T'); const [y, m, dd] = d.split('-').map(Number); const [h, mi] = (t || '00:00').split(':').map(Number); return new Date(y, m - 1, dd, h, mi) }
export const addDays = (d: Date, n: number) => { const x = new Date(d); x.setDate(x.getDate() + n); return x }
export const startOfWeek = (d: Date) => { const x = new Date(d.getFullYear(), d.getMonth(), d.getDate()); x.setDate(x.getDate() - ((x.getDay() + 6) % 7)); return x }
export const wdIdx = (d: Date) => (d.getDay() + 6) % 7
export const hm = (d: Date) => `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`
export const local = (d: Date) => `${ymd(d)}T${hm(d)}`
export const sameDay = (a: Date, b: Date) => ymd(a) === ymd(b)
export const dayLabel = (d: Date) => `${WDL[wdIdx(d)]}, ${String(d.getDate()).padStart(2, '0')}.${String(d.getMonth() + 1).padStart(2, '0')}.${d.getFullYear()}`
/** „Dienstag, 1. Dezember“ */
export const dayName = (d: Date) => `${WDL[wdIdx(d)]}, ${d.getDate()}. ${MONTHS[d.getMonth()]}`
/** „1 Stunde 30 Minuten“ */
export const dur = (m: number) => [Math.floor(m / 60) ? (Math.floor(m / 60) === 1 ? '1 Stunde' : Math.floor(m / 60) + ' Stunden') : '', m % 60 ? (m % 60) + ' Minuten' : ''].filter(Boolean).join(' ') || '0 Minuten'
export const dez = (n: number) => String(Math.round(n * 2) / 2).replace('.', ',')

// ---------- Zustand ----------
const savedVis = JSON.parse(pref.get('ws.cal.vis') || '{}')
export const cal = reactive({
  view: (pref.get('ws.cal.view') as 'week' | 'month' | 'tasks') || 'week',
  anchor: new Date(),
  from: '', to: '',
  members: [] as CalMember[],
  events: [] as CalEvent[],
  holidays: {} as Record<string, string>,
  birthdays: {} as Record<string, { name: string; age: number | null; id: number }[]>,
  subscriptions: [] as { id: number; name: string; color: string; error: string | null }[],
  presence: {} as Record<string, Presence>,
  todo: { due: [] as DueMark[], routines: [] as RoutineMark[] },
  vacation: null as VacSummary | null,
  // Geburtstage und Feiertage sind immer sichtbar (früher abschaltbar)
  vis: { event: true, task: true, vac: true, ...savedVis, bday: true, hol: true } as Record<string, boolean>,
  loading: false,
  narrow: window.matchMedia('(max-width: 760px)').matches,
  agendaDays: 28,   // Handy: so viele Tage ab dem Starttag, wächst beim Scrollen
  agendaTop: '',    // Handy: oberster sichtbarer Tag (für den Monat in der Kopfzeile)
  agendaJump: 0,    // Handy: „Heute“ bei schon gewähltem Heute scrollt nach oben
  ev: null as CalEvent | null,           // offene Kurzansicht
  pendingOpen: null as null | { id: number; occ: string }, // nach dem Laden öffnen (aus einer Erinnerung)
  edit: null as null | Partial<CalEvent> & { isNew?: boolean }, // Dialog Neuer Eintrag / Bearbeiten
})

export function saveVis() { pref.set('ws.cal.vis', JSON.stringify(cal.vis)) }
export const member = (id: number) => cal.members.find((m) => m.id === id)
export const isOther = (e: CalEvent) => e.owner !== state.me.id && !e.mine

/** Zeitraum der aktuellen Ansicht laden (Woche: Mo–So, Monat: 6 Wochen ab dem Montag vor dem 1.) */
export function range(): [Date, Date] {
  if (cal.narrow) { const s = agendaStart(); return [s, addDays(s, cal.agendaDays)] }
  if (cal.view === 'month') {
    const first = new Date(cal.anchor.getFullYear(), cal.anchor.getMonth(), 1)
    const s = startOfWeek(first)
    return [s, addDays(s, 42)]
  }
  if (cal.view === 'tasks') { const s = startOfWeek(cal.anchor); return [addDays(s, -21), addDays(s, 42)] }
  const s = startOfWeek(cal.anchor)
  return [s, addDays(s, 7)]
}

export async function load() {
  const [f, t] = range()
  cal.loading = true
  let r: any
  try { r = await api<any>('GET', `/api/calendar?from=${ymd(f)}&to=${ymd(t)}`) } catch (e: any) { cal.loading = false; toast(e.message); return }
  Object.assign(cal, { from: r.from, to: r.to, members: r.members, events: r.events, holidays: r.holidays, birthdays: r.birthdays ?? {}, subscriptions: r.subscriptions ?? [], presence: r.presence, todo: r.todo ?? { due: [], routines: [] }, vacation: r.vacation, loading: false })
  loadTasks()
  // Rundgang ohne eigene Einträge: Beispielwoche zeigen
  if (tourOn() && !cal.events.some((e) => e.kind !== 'hol')) cal.events = sampleEvents().filter((e) => e.start >= r.from && e.start < r.to)
  if (cal.ev) cal.ev = cal.events.find((e) => e.id === cal.ev!.id && e.occ === cal.ev!.occ) ?? null
  if (cal.pendingOpen) { cal.ev = cal.events.find((e) => e.id === cal.pendingOpen!.id && e.occ === cal.pendingOpen!.occ) ?? null; cal.pendingOpen = null }
}

/** Handy: Liste ab heute oder ab dem gewählten Tag */
export function agendaStart(): Date {
  const t = new Date(); t.setHours(0, 0, 0, 0)
  const a = new Date(cal.anchor); a.setHours(0, 0, 0, 0)
  return a < t ? a : (ymd(a) === ymd(new Date()) ? t : a)
}

/** Sichtbar? Eigene nach Art, andere nach Person (Häkchen in der Seitenleiste) */
export function visible(e: CalEvent): boolean {
  if (e.kind === 'sub') return cal.vis['s' + e.sub] !== false
  if (e.owner === state.me.id || e.mine) return cal.vis[e.kind] !== false
  return cal.vis['m' + e.owner] !== false
}

export function color(e: CalEvent): string {
  if (e.kind === 'busy') return GREY
  if (e.kind === 'sub') return e.color ?? GREY
  return (ARTEN as any)[e.kind]?.color ?? ARTEN.event.color
}

/** Gestaltung: eigene kräftig mit Strich links; andere blasser, gestrichelt umrandet */
export function blockStyle(e: CalEvent) {
  const c = color(e)
  // Als frei angezeigt: nur ein gestrichelter Rahmen, bei anderen ganz blass
  if (e.free) return isOther(e)
    ? { background: 'transparent', border: `1px dashed color-mix(in srgb, ${c} 40%, transparent)`, color: `color-mix(in srgb, ${c} 30%, var(--muted))` }
    : { background: `color-mix(in srgb, ${c} 6%, var(--paper))`, border: `1.5px dashed color-mix(in srgb, ${c} 65%, transparent)`, color: `color-mix(in srgb, ${c} 45%, var(--ink))` }
  return isOther(e)
    ? { background: `color-mix(in srgb, ${c} 6%, var(--paper))`, border: `1.5px dashed color-mix(in srgb, ${c} 75%, transparent)`, color: `color-mix(in srgb, ${c} 45%, var(--ink))` }
    : { background: `color-mix(in srgb, ${c} 15%, var(--paper))`, borderLeftColor: c, color: `color-mix(in srgb, ${c} 45%, var(--ink))` }
}
export function chipStyle(e: CalEvent) {
  const c = color(e)
  if (e.free) return { background: 'transparent', color: `color-mix(in srgb, ${c} ${isOther(e) ? 35 : 55}%, var(--ink))`, border: `1px dashed color-mix(in srgb, ${c} ${isOther(e) ? 40 : 70}%, transparent)`, padding: '0 6px 0 3px' }
  return isOther(e)
    ? { background: `color-mix(in srgb, ${c} 10%, var(--paper))`, color: `color-mix(in srgb, ${c} 50%, var(--ink))`, border: `1.5px dashed color-mix(in srgb, ${c} 75%, transparent)`, padding: '0 6px 0 3px' }
    : { background: c }
}
export function icon(e: CalEvent): string {
  if (e.kind === 'busy') return 'lock'
  if (e.kind === 'sub') return 'globe'
  return (ARTEN as any)[e.kind]?.icon ?? 'cal'
}

/** Urlaub an freien Tagen oder Feiertagen zählt nicht und erscheint blasser (nach den Arbeitstagen der Person) */
export function vacOff(e: CalEvent, day: Date): boolean {
  if (e.kind !== 'vac') return false
  const m = member(e.owner)
  return !!cal.holidays[ymd(day)] || (!!m && !m.workdays.includes(wdIdx(day)))
}

/** Routinen eines Tages – ohne die, für die an dem Tag schon ein Arbeitsblock steht (dort wird abgehakt) */
export const routinesOn = (day: string) => cal.todo.routines.filter((r) => r.date === day && !cal.events.some((e) => e.taskId === r.id && e.start.slice(0, 10) === day))

/** „Ben Roth wird 34“ oder „Geburtstag Ben Roth“ */
export const bdayTitle = (b: { name: string; age: number | null }) => (b.age ? `${b.name} wird ${b.age}` : `Geburtstag ${b.name}`)
