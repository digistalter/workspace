import { reactive } from 'vue'
import { api, state, toast } from '../api'
import { addDays, parse, startOfWeek, WD, ymd } from './store'

// ---------- Aufgaben: was, wer, bis wann. Wann daran gearbeitet wird, steht in Arbeitsblöcken im Kalender. ----------
/** Schritt: feste Kennung, eigene Person (null = wer für die Aufgabe zuständig ist), angenommen (ok), Aufwand in Minuten */
export interface TaskItem { id: number; t: string; who: number | null; ok: boolean; done: boolean; min: number | null }
export interface Task {
  id: number; title: string; note: string; mode: 'due' | 'open'; due: string | null; spent: number | null
  owner: number; assignee: number; accepted: boolean
  items: TaskItem[]; done: boolean; doneAt: string | null
  late: boolean; stale: number | null; unseen: TaskNews | null; canEdit: boolean; canSchedule: boolean; canDelete: boolean
  blocks: TaskBlock[]; notes: TaskNote[]; log: TaskLog[]
}
/** Kommender Termin eines Arbeitsblocks, in dem die Aufgabe steht (steps: gewählte Schritte) */
export interface TaskBlock { id: number; start: string; allDay: boolean; mine: boolean; who: number; steps: number[] | null }
/** Angehängte Notiz; ohne Zugriff nur als Platzhalter */
export interface TaskNote { id: number; title: string; updatedAt: string | null; visible: boolean }
/** Verlauf: angelegt, vergeben, angenommen, abgelehnt (r = Begründung), Schritt erledigt, erledigt, wieder offen, eingeplant, Notiz angehängt */
export interface TaskLog { k: 'new' | 'assign' | 'accept' | 'decline' | 'step' | 'done' | 'reopen' | 'plan' | 'note'; by: number | null; at: string; t?: string; to?: number; r?: string }
/** Ungelesener Hinweis: neu zugeteilt, erledigt, zurück (Person hat den Workspace verlassen), abgelehnt */
export interface TaskNews { k: 'new' | 'done' | 'back' | 'declined'; by: number | null }
/** Vorlage: wiederkehrender Ablauf, daraus entsteht bei Bedarf eine Aufgabe */
export interface Template { id: number; title: string; note: string; items: string[] }

export const tk = reactive({
  list: [] as Task[],
  loaded: false,
  templates: [] as Template[],
})

export async function loadTemplates() {
  try { tk.templates = await api<Template[]>('GET', '/api/templates') } catch { /* bleibt */ }
}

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

/** Wartet auf meine Antwort: mir zugeteilte Aufgabe oder Schritt, noch nicht angenommen */
export const needsMe = (t: Task) => (t.assignee === state.me.id && !t.accepted) || t.items.some((x) => x.who === state.me.id && !x.ok)

/** Schritte, die ich in einen Arbeitsblock nehmen kann (wie auf dem Server) */
export const myStepIds = (t: Task) => t.items.filter((x) => (x.who === state.me.id && x.ok) || (x.who == null && t.assignee === state.me.id && t.accepted)).map((x) => x.id)
/** Steht im Backlog: offen, angenommen, mir */
export function inBacklog(t: Task): boolean {
  if (t.done) return false
  if (!t.items.length) return t.assignee === state.me.id && t.accepted
  const mine = myStepIds(t)
  return t.items.some((x) => !x.done && mine.includes(x.id))
}

/** „Do 17.12.“ */
export const short = (s: string) => { const d = parse(s); return `${WD[(d.getDay() + 6) % 7]} ${d.getDate()}.${d.getMonth() + 1}.` }
/** Zeile unter dem Titel: wann und von wem */
export function when(t: Task): string {
  if (t.mode === 'open') return 'Ohne Datum'
  const today = ymd(new Date())
  if (t.due === today) return 'Heute fällig'
  if (t.due === ymd(addDays(new Date(), 1))) return 'Morgen fällig'
  return 'Fällig ' + short(t.due!)
}

export async function checkTask(t: Task, index: number | 'all') {
  try {
    const r = await api<Task>('POST', `/api/tasks/${t.id}/check`, { index })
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

export interface TaskGroup { key: string; name: string; list: Task[] }
const byDue = (a: Task, b: Task) => (a.due ?? '').localeCompare(b.due ?? '') || a.id - b.id
/**
 * Offene Aufgaben gruppiert: Neu (wartet auf meine Antwort), dann nach Fälligkeit (Überfällig, Heute, Diese Woche, Später)
 * und Ohne Datum. byTime = false: nur Überfällig und Offen (für „Vergeben“).
 */
export function groupTasks(list: Task[], byTime = true): TaskGroup[] {
  const today = ymd(new Date())
  const weekEnd = ymd(addDays(startOfWeek(new Date()), 7))
  const fresh = byTime ? list.filter((t) => !t.done && needsMe(t)) : []
  const open = list.filter((t) => !t.done && !fresh.includes(t))
  const dueOpen = open.filter((t) => t.mode === 'due').sort(byDue)
  const g = byTime
    ? [
        { key: 'new', name: 'Neu', list: fresh },
        { key: 'late', name: 'Überfällig', list: dueOpen.filter((t) => t.late) },
        { key: 'today', name: 'Heute', list: dueOpen.filter((t) => t.due === today) },
        { key: 'week', name: 'Diese Woche', list: dueOpen.filter((t) => t.due! > today && t.due! < weekEnd) },
        { key: 'later', name: 'Später', list: dueOpen.filter((t) => t.due! >= weekEnd) },
        { key: 'open', name: 'Ohne Datum', list: open.filter((t) => t.mode === 'open') },
      ]
    : [
        { key: 'late', name: 'Überfällig', list: dueOpen.filter((t) => t.late) },
        { key: 'given', name: 'Offen', list: [...dueOpen.filter((t) => !t.late), ...open.filter((t) => t.mode !== 'due')] },
      ]
  return g.filter((x) => x.list.length)
}
/** Erledigte, zuletzt erledigte zuerst */
export const doneTasks = (list: Task[]) => list.filter((t) => t.done).sort((a, b) => (b.doneAt ?? '').localeCompare(a.doneAt ?? ''))
