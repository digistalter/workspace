import { reactive } from 'vue'
import { api, state, toast } from '../api'
import { addDays, cal, parse, WD, ymd, local } from './store'

// ---------- Aufgaben: was, wer, bis wann. Wann daran gearbeitet wird, steht in Arbeitsblöcken im Kalender. ----------
export interface TaskItem { t: string; who: number | null; done: boolean; planned?: boolean }
export interface Task {
  id: number; title: string; note: string; mode: 'due' | 'open' | 'routine'; due: string | null
  rhythm: '' | 'daily' | 'weekly' | 'monthly'; rday: number | null; owner: number; assignee: number
  items: TaskItem[]; done: boolean; doneAt: string | null; planned: boolean; next: string | null
  late: boolean; stale: number | null; unseen: TaskNews | null; canEdit: boolean; canSchedule: boolean; canDelete: boolean
}
/** Ungelesener Hinweis: neu zugeteilt, von jemand anderem erledigt, zurück (Person hat den Workspace verlassen) */
export interface TaskNews { k: 'new' | 'done' | 'back'; by: number | null }
export type TaskEdit = Partial<Task> & { isNew?: boolean }

export const tk = reactive({
  list: [] as Task[],
  loaded: false,
  edit: null as TaskEdit | null,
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

export function openTask(t: Task) {
  tk.edit = { ...t, items: t.items.map((x) => ({ ...x })) }
  if (t.unseen) { api('POST', `/api/tasks/${t.id}/seen`).then(() => import('../reminders').then((m) => m.refreshNews())).catch(() => {}); t.unseen = null }
}
export function newTask(over: TaskEdit = {}) {
  tk.edit = { isNew: true, title: '', note: '', mode: 'due', due: ymd(addDays(new Date(), 1)), rhythm: 'weekly', rday: null, assignee: state.me.id, items: [], ...over }
}

/**
 * Zeit einplanen: nächste freie Stunde in meinen Arbeitszeiten (8–18 Uhr, an Arbeitstagen) bis zur Fälligkeit,
 * dann den Arbeitsblock zum Bestätigen öffnen.
 */
export async function planTask(t: Task) {
  const me = cal.members.find((m) => m.id === state.me.id)
  const work = me?.workdays?.length ? me.workdays : [0, 1, 2, 3, 4]
  const from = new Date(), to = addDays(from, 21)
  let events: { start: string; end: string; allDay: boolean; owner: number; mine: boolean; busy: boolean; free?: boolean; myStatus?: string | null; kind: string }[] = []
  try { events = (await api<any>('GET', `/api/calendar?from=${ymd(from)}&to=${ymd(to)}`)).events } catch { /* ohne Belegung vorschlagen */ }
  const busy = events.filter((e) => !e.allDay && !e.free && e.kind !== 'sub' && (e.owner === state.me.id || (e.mine && e.myStatus !== 'no')))
  const slot = new Date(from); slot.setMinutes(Math.ceil(slot.getMinutes() / 15) * 15, 0, 0)
  let found: Date | null = null
  for (let i = 0; i < 21 * 24 * 4 && !found; i++) {
    const s = new Date(slot.getTime() + i * 15 * 60000), e = new Date(s.getTime() + 3600000)
    const wd = (s.getDay() + 6) % 7
    if (!work.includes(wd) || s.getHours() < 8 || e.getHours() > 18 || (e.getHours() === 18 && e.getMinutes() > 0)) continue
    if (busy.some((b) => b.start < local(e) && b.end > local(s))) continue
    found = s
  }
  const s = found ?? (() => { const d = addDays(new Date(), 1); d.setHours(9, 0, 0, 0); return d })()
  tk.edit = null
  cal.edit = { isNew: true, kind: 'task', title: t.title, start: local(s), end: local(new Date(s.getTime() + 3600000)), allDay: false, taskId: t.id } as any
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
  } catch (e) { toast((e as Error).message) }
}
