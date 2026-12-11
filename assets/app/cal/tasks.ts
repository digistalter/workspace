import { reactive } from 'vue'
import { api, state, toast } from '../api'
import { addDays, cal, parse, startOfWeek, WD, ymd, local } from './store'

// ---------- Aufgaben: was, wer, bis wann. Wann daran gearbeitet wird, steht in Arbeitsblöcken im Kalender. ----------
export interface TaskItem { t: string; who: number | null; done: boolean; min?: number | null; planned?: boolean }
export interface Task {
  id: number; title: string; note: string; mode: 'due' | 'open' | 'routine'; due: string | null; spent: number | null
  rhythm: '' | 'daily' | 'weekly' | 'monthly'; rday: number | null; owner: number; assignee: number
  items: TaskItem[]; done: boolean; doneAt: string | null; planned: boolean; next: string | null
  late: boolean; stale: number | null; unseen: TaskNews | null; canEdit: boolean; canSchedule: boolean; canDelete: boolean
  blocks: TaskBlock[]; notes: TaskNote[]; log: TaskLog[]
}
/** Arbeitsblock im Kalender (kommend oder Serie) */
export interface TaskBlock { id: number; start: string; end: string; allDay: boolean; repeat: boolean; mine: boolean; items: number[] | null }
/** Angehängte Notiz; ohne Zugriff nur als Platzhalter */
export interface TaskNote { id: number; title: string; updatedAt: string | null; visible: boolean }
/** Verlauf: angelegt, vergeben, Schritt erledigt, erledigt, wieder offen, eingeplant, Notiz angehängt */
export interface TaskLog { k: 'new' | 'assign' | 'step' | 'done' | 'reopen' | 'plan' | 'note'; by: number | null; at: string; t?: string; to?: number }
/** Ungelesener Hinweis: neu zugeteilt, von jemand anderem erledigt, zurück (Person hat den Workspace verlassen) */
export interface TaskNews { k: 'new' | 'done' | 'back'; by: number | null }

export const tk = reactive({
  list: [] as Task[],
  loaded: false,
})

export async function loadTasks() {
  try { tk.list = await api<Task[]>('GET', '/api/tasks'); tk.loaded = true } catch { /* Liste bleibt, wie sie ist */ }
  import('../reminders').then((m) => m.refreshNews())
}

/** Für mich zu tun: verantwortlich oder für eine Unteraufgabe eingetragen */
export const isMine = (t: Task) => t.assignee === state.me.id || t.items.some((x) => x.who === state.me.id)
/** Von mir an andere vergeben */
export const isGiven = (t: Task) => t.owner === state.me.id && t.assignee !== state.me.id

/** Darf ich abhaken? Vergebende und Verantwortliche alles, sonst nur eigene Unteraufgaben */
export const mayCheck = (t: Task, i: number | 'all') => t.owner === state.me.id || t.assignee === state.me.id || (i !== 'all' && t.items[i]?.who === state.me.id)

export const RHYTHM: Record<string, string> = { daily: 'Täglich', weekly: 'Jede Woche', monthly: 'Jeden Monat' }
export const PERIOD: Record<string, string> = { daily: 'heute', weekly: 'diese Woche', monthly: 'diesen Monat' }

/** „Do 17.12.“ */
export const short = (s: string) => { const d = parse(s); return `${WD[(d.getDay() + 6) % 7]} ${d.getDate()}.${d.getMonth() + 1}.` }
/** Zeile unter dem Titel: wann und von wem */
export function when(t: Task): string {
  if (t.mode === 'routine') return RHYTHM[t.rhythm] + (t.rhythm === 'weekly' && t.rday != null ? ', ' + WD[t.rday] : t.rhythm === 'monthly' && t.rday != null ? ', am ' + t.rday + '.' : '')
  if (t.mode === 'open') return 'Ohne Datum'
  const today = ymd(new Date())
  if (t.due === today) return 'Heute fällig'
  if (t.due === ymd(addDays(new Date(), 1))) return 'Morgen fällig'
  return 'Fällig ' + short(t.due!)
}

export async function checkTask(t: Task, index: number | 'all', day?: string) {
  try {
    const r = await api<Task>('POST', `/api/tasks/${t.id}/check`, { index, ...(day ? { day } : {}) })
    const i = tk.list.findIndex((x) => x.id === t.id)
    if (i >= 0) tk.list[i] = r
    return r
  } catch (e) { toast((e as Error).message) }
}

/** Hinweis „neu“ gelesen */
export function seenTask(t: Task) {
  if (t.unseen) { api('POST', `/api/tasks/${t.id}/seen`).then(() => import('../reminders').then((m) => m.refreshNews())).catch(() => {}); t.unseen = null }
}
/** Aufgabe im Bereich Aufgaben öffnen */
export const taskLink = (id: number | 'neu') => (id === 'neu' ? '/aufgaben?neu=1' : `/aufgaben?id=${id}`)
/** Stand einer Aufgabe in der Liste ersetzen */
export function putTask(t: Task) {
  const i = tk.list.findIndex((x) => x.id === t.id)
  if (i >= 0) tk.list[i] = t
  else tk.list.push(t)
}

/** Nächste freie Stunde in meinen Arbeitszeiten (8–18 Uhr, an Arbeitstagen) in den nächsten drei Wochen */
export async function freeSlot(): Promise<Date | null> {
  const me = cal.members.find((m) => m.id === state.me.id)
  const work = me?.workdays?.length ? me.workdays : [0, 1, 2, 3, 4]
  const from = new Date(), to = addDays(from, 21)
  let events: { start: string; end: string; allDay: boolean; owner: number; mine: boolean; busy: boolean; free?: boolean; myStatus?: string | null; kind: string }[] = []
  try { events = (await api<any>('GET', `/api/calendar?from=${ymd(from)}&to=${ymd(to)}`)).events } catch { return null }
  const busy = events.filter((e) => !e.allDay && !e.free && e.kind !== 'sub' && (e.owner === state.me.id || (e.mine && e.myStatus !== 'no')))
  const slot = new Date(from); slot.setMinutes(Math.ceil(slot.getMinutes() / 15) * 15, 0, 0)
  for (let i = 0; i < 21 * 24 * 4; i++) {
    const s = new Date(slot.getTime() + i * 15 * 60000), e = new Date(s.getTime() + 3600000)
    const wd = (s.getDay() + 6) % 7
    const sm = s.getHours() * 60 + s.getMinutes()
    if (!work.includes(wd) || sm < 8 * 60 || sm + 60 > 18 * 60) continue
    if (busy.some((b) => b.start < local(e) && b.end > local(s))) continue
    return s
  }
  return null
}

/** Aufgabe aus der Liste in die Woche gezogen: Block von einer Stunde, mit allen offenen eigenen Unteraufgaben */
export async function dropTask(id: number, start: Date) {
  const t = tk.list.find((x) => x.id === id)
  if (!t) return
  const open = t.items.map((x, i) => ({ x, i })).filter(({ x }) => !x.done && (x.who == null || x.who === state.me.id))
  const end = new Date(start.getTime() + 3600000)
  try {
    await api('POST', '/api/events', { kind: 'task', taskId: id, start: local(start), end: local(end), items: open.length && open.length < t.items.length ? open.map((o) => o.i) : null })
    toast(`„${t.title}“ eingeplant`)
    await loadTasks()
  } catch (e) { toast((e as Error).message) }
}

export interface TaskGroup { key: string; name: string; list: Task[] }
const byDue = (a: Task, b: Task) => (a.due ?? '').localeCompare(b.due ?? '') || a.id - b.id
/**
 * Offene Aufgaben gruppiert: nach Fälligkeit (Überfällig, Heute, Diese Woche, Später), dann Ohne Datum und Routinen.
 * byTime = false: nur Überfällig und Offen (für „Vergeben“).
 */
export function groupTasks(list: Task[], byTime = true): TaskGroup[] {
  const today = ymd(new Date())
  const weekEnd = ymd(addDays(startOfWeek(new Date()), 7))
  const open = list.filter((t) => t.mode === 'routine' || !t.done)
  const dueOpen = open.filter((t) => t.mode === 'due').sort(byDue)
  const g = byTime
    ? [
        { key: 'late', name: 'Überfällig', list: dueOpen.filter((t) => t.late) },
        { key: 'today', name: 'Heute', list: dueOpen.filter((t) => t.due === today) },
        { key: 'week', name: 'Diese Woche', list: dueOpen.filter((t) => t.due! > today && t.due! < weekEnd) },
        { key: 'later', name: 'Später', list: dueOpen.filter((t) => t.due! >= weekEnd) },
        { key: 'open', name: 'Ohne Datum', list: open.filter((t) => t.mode === 'open') },
        { key: 'routine', name: 'Routinen', list: open.filter((t) => t.mode === 'routine') },
      ]
    : [
        { key: 'late', name: 'Überfällig', list: dueOpen.filter((t) => t.late) },
        { key: 'given', name: 'Offen', list: [...dueOpen.filter((t) => !t.late), ...open.filter((t) => t.mode !== 'due')] },
      ]
  return g.filter((x) => x.list.length)
}
/** Erledigte, zuletzt erledigte zuerst (ohne Routinen) */
export const doneTasks = (list: Task[]) => list.filter((t) => t.mode !== 'routine' && t.done).sort((a, b) => (b.doneAt ?? '').localeCompare(a.doneAt ?? ''))
