// Terminlinks: Liste, Anlegen, Teilen
import { reactive } from 'vue'
import { api } from '../api'

export interface BookingLink {
  id: number; title: string; kind: 'video' | 'phone' | 'place'; location: string; days: number; duration: number
  bufferBefore: number; bufferAfter: number; lead: number; url: string; expires: string; guest: string; eventId: number | null; start: string | null
}
export interface BookingForm { title: string; kind: 'video' | 'phone' | 'place'; location: string; days: number; duration: number; bufferBefore: number; bufferAfter: number; lead: number; busy: boolean; error: string }

export const bk = reactive({
  open: [] as BookingLink[],
  booked: [] as BookingLink[],
  mailbox: true,
  hours: '',
  list: false,
  edit: null as BookingForm | null,
  show: null as null | (BookingLink & { fresh?: boolean; del?: boolean }),
})

export const KINDS = [
  { k: 'video', name: 'Video', icon: 'video', label: 'Videokonferenz' },
  { k: 'phone', name: 'Rückruf', icon: 'phone', label: 'Rückruf' },
  { k: 'place', name: 'Vor Ort', icon: 'pin', label: 'Vor Ort' },
] as const
export const kindOf = (k: string) => KINDS.find((x) => x.k === k) ?? KINDS[0]

export async function loadLinks() {
  const r = await api<{ open: BookingLink[]; booked: BookingLink[]; mailbox: boolean }>('GET', '/api/booking-links')
  bk.open = r.open; bk.booked = r.booked; bk.mailbox = r.mailbox
}

export async function newLink() {
  bk.edit = { title: '', kind: 'video', location: '', days: 14, duration: 30, bufferBefore: 0, bufferAfter: 0, lead: 1440, busy: false, error: '' }
  try { const s = await api<{ workStart: string; workEnd: string }>('GET', '/api/settings/calendar'); bk.hours = `${s.workStart}–${s.workEnd} Uhr` } catch { bk.hours = '' }
}

const MON = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember']
const WD = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa']
export function untilText(l: BookingLink) { const d = new Date(l.expires + 'T12:00'); return `bis ${d.getDate()}. ${MON[d.getMonth()]}` }
export function leftText(l: BookingLink) {
  const n = Math.round((new Date(l.expires + 'T12:00').getTime() - new Date(new Date().toDateString() + ' 12:00').getTime()) / 86400000)
  return n <= 0 ? 'Nur noch heute' : n === 1 ? 'Noch bis morgen' : `Noch ${n} Tage`
}
export function startText(l: BookingLink) {
  if (!l.start) return ''
  const d = new Date(l.start)
  return `${WD[d.getDay()]}, ${d.getDate()}.${d.getMonth() + 1}., ${l.start.slice(11, 16)} Uhr`
}
export const durLabel = (m: number) => (m < 60 ? `${m} Minuten` : m === 60 ? '1 Stunde' : m % 60 ? `${Math.floor(m / 60)} Std. ${m % 60} Min.` : `${m / 60} Stunden`)
export const leadLabel = (m: number) => (m === 0 ? 'Keiner' : m < 1440 ? (m === 60 ? '1 Stunde' : `${m / 60} Stunden`) : m === 1440 ? '1 Tag' : `${m / 1440} Tage`)
