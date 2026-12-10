// Beispiele nur für den Rundgang, solange noch nichts Eigenes da ist. Nichts davon wird gespeichert.
import { state } from './api'
import type { Account, Folder, Thread } from './mail/store'
import type { CalEvent } from './cal/store'
import type { NoteItem } from './notes/types'

export const SAMPLE_ACCT = -1
export const tourOn = () => state.tour != null

const pad = (n: number) => String(n).padStart(2, '0')
const ymd = (d: Date) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
const at = (d: Date, h: number, m = 0) => `${ymd(d)}T${pad(h)}:${pad(m)}`
const ago = (min: number) => new Date(Date.now() - min * 60000).toISOString()
const monday = () => { const x = new Date(); x.setHours(0, 0, 0, 0); x.setDate(x.getDate() - ((x.getDay() + 6) % 7)); return x }
const plus = (d: Date, n: number) => { const x = new Date(d); x.setDate(x.getDate() + n); return x }

export function sampleMail(): { account: Account; folders: Folder[]; threads: Thread[] } {
  const account: Account = { id: SAMPLE_ACCT, name: 'Beispiel', address: 'du@beispiel.de', displayName: '', shared: false, avatar: null, unread: 2, error: null, signature: '', team: [], manage: false }
  const f = (path: string, special: string, unread = 0, total = 0): Folder => ({ path, name: path, parent: '', special, unread, total })
  const folders = [f('INBOX', 'in', 2, 4), f('Entwürfe', 'dr'), f('Gesendet', 'se'), f('Archiv', 'ar'), f('Spam', 'sp'), f('Papierkorb', 'tr')]
  const t = (n: number, from: string, addr: string, subject: string, min: number, seen: boolean, att = false, count = 1): Thread => ({
    thread: 'beispiel-' + n, uid: -n, uids: [-n], from, fromAddr: addr, to: [{ name: '', addr: account.address }], subject, date: ago(min), seen, att, count, unreadCount: seen ? 0 : 1, preview: '', messageId: '', references: [],
  })
  const threads = [
    t(1, 'Lena Hoffmann', 'lena@beispiel.de', 'Angebot für das Frühjahr', 25, false, true),
    t(2, 'Markus Weber', 'markus@beispiel.de', 'Termin nächste Woche', 140, false, false, 3),
    t(3, 'Sophie Klein', 'sophie@beispiel.de', 'Rechnung März', 60 * 26, true, true),
    t(4, 'Jonas Becker', 'jonas@beispiel.de', state.single ? 'Fotos vom Messestand' : 'Fotos vom Teamtag', 60 * 50, true),
  ]
  return { account, folders, threads }
}

export function sampleEvents(): CalEvent[] {
  const mo = monday(), me = state.me.id
  const e = (n: number, day: number, kind: CalEvent['kind'], title: string, h: number, m: number, h2: number, m2: number, allDay = false, location = ''): CalEvent => {
    const d = plus(mo, day)
    return { id: -n, occ: ymd(d), owner: me, start: allDay ? at(d, 0) : at(d, h, m), end: allDay ? at(d, 0) : at(d, h2, m2), allDay, mine: true, host: true, busy: true, repeat: false, kind, title, location }
  }
  return [
    e(1, 0, 'event', state.single ? 'Wochenplanung' : 'Wochenstart im Team', 9, 0, 9, 30),
    e(2, 1, 'event', 'Kundentermin', 14, 0, 15, 30, false, 'Büro Lena Hoffmann'),
    e(3, 2, 'task', 'Angebot schicken', 10, 0, 10, 30),
    e(4, 3, 'event', 'Mittagessen mit Markus', 12, 0, 13, 0),
    e(5, 4, 'event', 'Planung nächste Woche', 15, 0, 16, 0),
  ]
}

export function sampleContacts() {
  const c = (n: number, name: string, address: string, phone: string, shared: boolean) => ({ id: -n, name, firstName: name.split(' ')[0], lastName: name.split(' ').slice(1).join(' '), company: '', address, phone, birthday: '', note: '', shared, auto: false, source: '', bdayShow: true, by: null, byName: null, at: '', dup: null })
  return [c(1, 'Jonas Becker', 'jonas@beispiel.de', '', false), c(2, 'Lena Hoffmann', 'lena@beispiel.de', '0211 123456', !state.single), c(3, 'Sophie Klein', 'sophie@beispiel.de', '', false), c(4, 'Markus Weber', 'markus@beispiel.de', '0170 1234567', true)]
}

export function sampleNotes(): NoteItem[] {
  const me = state.me.id
  const n = (id: number, title: string, preview: string, min: number, shared: boolean): NoteItem => ({ id: -id, title, preview, owner: me, mine: true, all: shared, with: [], shared, version: 1, updatedAt: ago(min), updatedBy: me, updatedByName: state.me.first, editing: null })
  return [
    state.single ? n(1, 'Ideen für die Website', 'Neue Referenzen, Kontaktformular kürzen, Fotos austauschen', 30, false) : n(1, 'Ideen für den Teamtag', 'Kletterhalle oder Kochkurs? Termin im Juni, Budget klären', 30, true),
    n(2, 'Anruf Lena Hoffmann', 'Angebot bis Freitag, Rückfrage zu den Lieferzeiten', 180, false),
    n(3, 'Einkauf Büro', 'Druckerpapier, Kaffee, Batterien für die Maus', 60 * 26, !state.single),
  ]
}
