// Terminlinks: Liste, Anlegen, Teilen
import { reactive } from 'vue'
import { api } from '../api'

export type Kind = 'video' | 'phone' | 'place'
export interface BookingLink {
  id: number; title: string; kinds: Kind[]; videoUrl: string; address: string; days: number; duration: number
  bufferBefore: number; bufferAfter: number; lead: number; maxPerDay: number; url: string; upcoming: number
}
/** Ein gebuchter Termin über einen Terminlink */
export interface Booked { id: number; linkId: number; title: string; kinds: Kind[]; guest: string; start: string }
export interface BookingForm { title: string; kinds: Kind[]; videoUrl: string; address: string; days: number; duration: number; bufferBefore: number; bufferAfter: number; lead: number; maxPerDay: number; busy: boolean; error: string }

export const bk = reactive({
  links: [] as BookingLink[],
  booked: [] as Booked[],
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
/** Symbol eines Links: die Art, bei mehreren Arten das Link-Symbol */
export const linkIcon = (l: { kinds: Kind[] }) => (l.kinds.length === 1 ? kindOf(l.kinds[0]).icon : 'link')
export const kindsText = (l: { kinds: Kind[] }) => l.kinds.map((k) => kindOf(k).name).join(', ')

export async function loadLinks() {
  const r = await api<{ links: BookingLink[]; booked: Booked[]; mailbox: boolean }>('GET', '/api/booking-links')
  bk.links = r.links; bk.booked = r.booked; bk.mailbox = r.mailbox
}

export async function newLink() {
  bk.edit = { title: '', kinds: ['video'], videoUrl: '', address: '', days: 14, duration: 30, bufferBefore: 0, bufferAfter: 0, lead: 1440, maxPerDay: 0, busy: false, error: '' }
  try { const s = await api<{ workStart: string; workEnd: string }>('GET', '/api/settings/calendar'); bk.hours = `${s.workStart}–${s.workEnd} Uhr` } catch { bk.hours = '' }
}

const WD = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa']
export const upcomingText = (l: BookingLink) => (l.upcoming ? `${l.upcoming} gebucht` : 'Noch nicht gebucht')
export function startText(l: { start: string | null }) {
  if (!l.start) return ''
  const d = new Date(l.start)
  return `${WD[d.getDay()]}, ${d.getDate()}.${d.getMonth() + 1}., ${l.start.slice(11, 16)} Uhr`
}
export const durLabel = (m: number) => (m < 60 ? `${m} Minuten` : m === 60 ? '1 Stunde' : m % 60 ? `${Math.floor(m / 60)} Std. ${m % 60} Min.` : `${m / 60} Stunden`)
export const leadLabel = (m: number) => (m === 0 ? 'Keiner' : m < 1440 ? (m === 60 ? '1 Stunde' : `${m / 60} Stunden`) : m === 1440 ? '1 Tag' : `${m / 1440} Tage`)
