// Erinnerungen nur als Meldung, solange der Workspace in einem Tab offen ist (kein Push über fremde Server)
import { reactive } from 'vue'
import { api, toast } from './api'

export interface Reminder { id: number; occ: string; title: string; at: string; start: string; location: string; minutes: number }
export const reminders = reactive({ card: null as Reminder | null })

const shown = new Set<string>(JSON.parse(sessionStorage.getItem('ws.reminded') || '[]'))
const timers: number[] = []

function fire(r: Reminder) {
  const key = `${r.id}|${r.occ}|${r.at}`
  if (shown.has(key)) return
  shown.add(key)
  sessionStorage.setItem('ws.reminded', JSON.stringify([...shown]))
  const when = r.minutes === 0 ? 'Jetzt' : r.minutes >= 1440 ? 'Morgen' : r.minutes >= 60 ? `In ${Math.round(r.minutes / 60)} ${r.minutes >= 120 ? 'Stunden' : 'Stunde'}` : `In ${r.minutes} Minuten`
  if (typeof Notification !== 'undefined' && Notification.permission === 'granted') {
    // Systemmeldung, auch wenn der Tab im Hintergrund liegt
    new Notification(r.title, { body: `${when} · ${r.start.slice(11)}${r.location ? ' · ' + r.location : ''}`, tag: key })
  }
  if (document.visibilityState === 'visible') reminders.card = r
}

async function refresh() {
  timers.splice(0).forEach((t) => window.clearTimeout(t))
  try {
    const list = await api<Reminder[]>('GET', '/api/reminders')
    for (const r of list) {
      const ms = new Date(r.at).getTime() - Date.now()
      if (ms <= 0) fire(r)
      else if (ms < 6 * 60000) timers.push(window.setTimeout(() => fire(r), ms))
    }
  } catch { /* beim nächsten Mal */ }
}

// ---------- Aufgaben: neu zugeteilt, von jemand anderem erledigt, zurückgegeben ----------
export interface TaskNotice { id: number; title: string; k: 'new' | 'done' | 'back' | 'declined'; by: number | null; byName: string }
export const news = reactive({ tasks: [] as TaskNotice[] })
const known = new Set<string>(JSON.parse(sessionStorage.getItem('ws.news') || '[]'))
let first = !sessionStorage.getItem('ws.news')

export const noticeText = (n: TaskNotice) => n.k === 'done' ? `${n.byName || 'Jemand'} hat „${n.title}“ erledigt` : n.k === 'back' ? `„${n.title}“ ist zurück bei dir` : n.k === 'declined' ? `${n.byName || 'Jemand'} hat „${n.title}“ abgelehnt` : `${n.byName || 'Jemand'} hat dir „${n.title}“ gegeben`

export async function refreshNews() {
  let list: TaskNotice[]
  try { list = await api<TaskNotice[]>('GET', '/api/tasks/news') } catch { return }
  news.tasks = list
  for (const n of list) {
    const key = `${n.id}|${n.k}|${n.by}`
    if (known.has(key)) continue
    known.add(key)
    // Beim ersten Laden nur den Punkt zeigen, Meldungen erst für Neues
    if (first) continue
    if (typeof Notification !== 'undefined' && Notification.permission === 'granted' && document.visibilityState !== 'visible') new Notification('Aufgaben', { body: noticeText(n), tag: 'task' + key })
    else if (document.visibilityState === 'visible') toast(noticeText(n))
  }
  first = false
  sessionStorage.setItem('ws.news', JSON.stringify([...known]))
}

export function startReminders() {
  refresh()
  refreshNews()
  window.setInterval(refresh, 5 * 60000)
  window.setInterval(refreshNews, 60000)
}
