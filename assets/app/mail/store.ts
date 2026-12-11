import { reactive } from 'vue'
import { api, avStyle, BOX_COLOR, boxStyle, pref, state, toast } from '../api'

// E-Mail: Konten, Ordner, Unterhaltungen und der Lesebereich
export interface TeamMember { id: number; name: string; color: string; avatar?: string | null }
export interface Account { id: number; name: string; address: string; displayName: string; shared: boolean; avatar: string | null; unread: number; error: string | null; signature: string; team: TeamMember[]; manage: boolean }
export interface Folder { path: string; name: string; parent: string; special: string; unread: number; total: number }
export interface Addr { name: string; addr: string }
export interface ThreadState { status: 'open' | 'work' | 'answered' | 'done'; by: number | null; live: number | null; draft: { by: number; since: string } | null; at?: string; takenFrom?: number | null; lockedBy?: number | null }
export interface Thread { thread: string; uid: number; uids: number[]; from: string; fromAddr: string; to: Addr[]; subject: string; date: string; seen: boolean; att: boolean; count: number; unreadCount: number; preview: string; messageId: string; references: string[]; state?: ThreadState }
export interface Att { index: number; name: string; size: number; mime: string; inline: boolean; cid: string }
export interface Msg { uid: number; folder: string; from: string; fromAddr: string; to: Addr[]; cc: Addr[]; subject: string; date: string; html: string; messageId: string; references: string[]; attachments: Att[]; sentBy: number | null }
export interface Open { thread: string; messages: Msg[]; blocked: number; trusted: boolean; state: ThreadState | null }

export const SPECIAL: Record<string, [string, string]> = { in: ['Posteingang', 'inbox'], dr: ['Entwürfe', 'draft'], se: ['Gesendet', 'send'], ar: ['Archiv', 'archive'], sp: ['Spam', 'spam'], tr: ['Papierkorb', 'trash'] }
export const ORDER = ['in', 'dr', 'se', 'ar', 'sp', 'tr']
export const EMPTY: Record<string, [string, string]> = { in: ['inbox', 'Keine Mails'], dr: ['draft', 'Keine Entwürfe'], se: ['send', 'Noch nichts gesendet'], ar: ['archive', 'Archiv ist leer'], sp: ['spam', 'Kein Spam'], tr: ['trash', 'Papierkorb ist leer'] }
export const FILTERS: Record<string, [string, string?, string?]> = { all: ['Alle Unterhaltungen'], unread: ['Nur ungelesene', 'inbox', 'Keine ungelesenen Mails'], att: ['Nur mit Anhang', 'clip', 'Keine Mails mit Anhang'], open: ['Nur offene', 'check', 'Nichts offen'] }
export const ST_MAIL: Record<string, string> = { open: 'Offen', work: 'In Arbeit', answered: 'Beantwortet', done: 'Erledigt' }
const ACC_COLORS = ['#3b82c4', '#7a6ff0', '#2e9d76', '#e8a33d', '#c2457a']
const PAL = ['#3b82c4', '#2e9d76', '#7a6ff0', '#e8a33d', '#2a9db0', '#c2457a', '#8a6a4f', '#5f8f3a']
export const colorFor = (s: string) => PAL[[...(s || '?')].reduce((a, c) => a + c.charCodeAt(0), 0) % PAL.length]
/** Bild im Postfachwechsler: gemeinsam = Bild des Postfachs, persönlich = eigenes Bild */
export const accFace = (a: Account) => (a.shared ? boxStyle(a) : state.me.avatar ? avStyle(state.me) : { background: accColor(a) })
export const accColor = (a: Account) => (a.shared ? BOX_COLOR : ACC_COLORS[mail.accounts.filter((x) => !x.shared).indexOf(a) % ACC_COLORS.length])

export const mail = reactive({
  accounts: [] as Account[],
  acct: Number(pref.get('ws.mail.acct')) || 0,
  folders: [] as Folder[],
  folder: 'INBOX',
  threads: [] as Thread[],
  total: 0,
  page: 1,
  perPage: 50,
  filter: 'all',
  sort: 'new' as 'new' | 'old',
  q: '',
  sel: [] as string[],
  cur: null as string | null,
  open: null as Open | null,
  images: false,
  loading: false,
  reading: false,
  error: '' as string,
  compose: null as null | { mode: 'new' | 'reply' | 'replyall' | 'forward' | 'draft'; src?: Open; draftUid?: number; to?: string; subject?: string; html?: string; back?: string },
})

export const account = () => mail.accounts.find((a) => a.id === mail.acct) ?? mail.accounts[0]
export const folderOf = (path: string) => mail.folders.find((f) => f.path === path)
export const special = (role: string) => mail.folders.find((f) => f.special === role)?.path
export const folderName = (f?: Folder) => (f ? (f.special ? SPECIAL[f.special][0] : f.name) : '')
export const curRole = () => folderOf(mail.folder)?.special ?? ''

export async function loadAccounts() {
  mail.accounts = await api<Account[]>('GET', '/api/mail/accounts')
  if (!mail.accounts.some((a) => a.id === mail.acct)) mail.acct = mail.accounts[0]?.id ?? 0
}

export async function selectAccount(id: number) {
  mail.acct = id
  pref.set('ws.mail.acct', String(id))
  mail.folder = 'INBOX'; mail.cur = null; mail.open = null; mail.sel = []; mail.threads = []; mail.filter = 'all'; mail.page = 1
  await loadFolders()
  await loadList()
}

export async function loadFolders() {
  if (mail.acct <= 0) return
  mail.error = ''
  try {
    mail.folders = await api<Folder[]>('GET', `/api/mail/${mail.acct}/folders`)
    const a = account(); const inb = mail.folders.find((f) => f.special === 'in')
    if (a && inb) { a.unread = inb.unread; a.error = null }
  } catch (e: any) {
    mail.error = e.message
    const a = account(); if (a) a.error = e.message
    mail.folders = []
  }
}

let seq = 0
export async function loadList(quiet = false) {
  if (mail.acct <= 0 || mail.error) return
  const n = ++seq
  if (!quiet) mail.loading = true
  try {
    const p = new URLSearchParams({ folder: mail.folder, filter: mail.filter, page: String(mail.page), q: mail.q })
    const r = await api<{ threads: Thread[]; total: number; perPage: number }>('GET', `/api/mail/${mail.acct}/list?${p}`)
    if (n !== seq) return
    mail.threads = r.threads; mail.total = r.total; mail.perPage = r.perPage
    if (mail.cur && !r.threads.some((t) => t.thread === mail.cur)) { mail.cur = null; mail.open = null }
    mail.sel = mail.sel.filter((s) => r.threads.some((t) => t.thread === s))
  } finally { if (n === seq) mail.loading = false }
}

/** peek: automatisch geöffnet, bleibt ungelesen, bis man die Mail selbst anklickt */
export async function openThread(t: Thread, images = false, peek = false) {
  mail.cur = t.thread; mail.reading = true; mail.sel = []
  if (!images) mail.images = false
  const r = await api<Open>('GET', `/api/mail/${mail.acct}/thread?folder=${encodeURIComponent(mail.folder)}&uids=${t.uids.join(',')}${images ? '&images=1' : ''}${peek ? '&peek=1' : ''}`)
  if (mail.cur !== t.thread) return
  mail.open = r
  if (t.unreadCount && !peek) {
    t.unreadCount = 0; t.seen = true
    const f = folderOf(mail.folder); if (f) f.unread = Math.max(0, f.unread - 1)
    const a = account(); if (a && f?.special === 'in') a.unread = Math.max(0, a.unread - 1)
  }
}

export const threadsBy = (ids: string[]) => mail.threads.filter((t) => ids.includes(t.thread))
const nMails = (n: number) => (n === 1 ? 'Mail' : `${n} Mails`)

/** Aktion auf Unterhaltungen; verschoben wird mit Rückgängig */
export async function act(kind: 'read' | 'unread' | 'archive' | 'spam' | 'inbox' | 'trash' | 'delete' | 'move', ids: string[], target?: string) {
  const ts = threadsBy(ids); if (!ts.length) return
  const uids = ts.flatMap((t) => t.uids)
  const a = account()
  const from = mail.folder, acct = mail.acct, thread = ts.length === 1 ? ts[0].thread : undefined
  const r = await api<{ moved: { folder: string | null; uids: number[] }; prev: { status: string; by: number | null } | null }>('POST', `/api/mail/${acct}/action`, { folder: from, uids, action: kind, target, thread })
  const n = ts.length
  if (kind === 'read' || kind === 'unread') {
    ts.forEach((t) => { t.unreadCount = kind === 'unread' ? 1 : 0; t.seen = kind === 'read' })
    toast(kind === 'read' ? (n === 1 ? 'Als gelesen markiert' : `${n} als gelesen markiert`) : (n === 1 ? 'Als ungelesen markiert' : `${n} als ungelesen markiert`))
    await loadFolders()
    return
  }
  if (ids.includes(mail.cur ?? '')) { mail.cur = null; mail.open = null; mail.reading = false }
  mail.sel = []
  const label = { trash: `${nMails(n)} in den Papierkorb verschoben`, archive: a.shared ? (n === 1 ? 'Als erledigt abgelegt' : `${n} als erledigt abgelegt`) : `${nMails(n)} archiviert`, spam: `${nMails(n)} als Spam markiert`, inbox: `${nMails(n)} in den Posteingang verschoben`, move: `${nMails(n)} nach „${folderName(folderOf(target ?? ''))}“ verschoben`, delete: n === 1 ? 'Endgültig gelöscht' : `${n} endgültig gelöscht` }[kind]
  await Promise.all([loadList(true), loadFolders()])
  // Rückgängig: dieselben Mails aus dem Zielordner zurückholen, im gemeinsamen Postfach auch den Stand
  const back = r.moved.folder && r.moved.uids.length ? async () => {
    await api('POST', `/api/mail/${acct}/action`, { folder: r.moved.folder, uids: r.moved.uids, action: 'move', target: from, thread, restore: r.prev ?? undefined })
    if (mail.acct === acct) await Promise.all([loadList(true), loadFolders()])
  } : undefined
  toast(label, back)
}

/** „09:14“, „Gestern“, „Mittwoch“, „12. Oktober“ */
export function shortDate(iso: string) {
  const d = new Date(iso), now = new Date()
  const day = (x: Date) => new Date(x.getFullYear(), x.getMonth(), x.getDate()).getTime()
  const diff = Math.round((day(now) - day(d)) / 86400000)
  if (diff === 0) return d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })
  if (diff === 1) return 'Gestern'
  if (diff > 1 && diff < 7) return d.toLocaleDateString('de-DE', { weekday: 'long' })
  return d.toLocaleDateString('de-DE', d.getFullYear() === now.getFullYear() ? { day: 'numeric', month: 'long' } : { day: 'numeric', month: 'long', year: 'numeric' })
}
/** „Heute, 09:14“, „Gestern, 17:40“, „Mittwoch, 16:20“, „12. Oktober 2026, 10:00“ */
export function longDate(iso: string) {
  const d = new Date(iso), t = d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }), s = shortDate(iso)
  if (/^\d\d:\d\d$/.test(s)) return `Heute, ${t}`
  return `${/^\d/.test(s) && !s.match(/\d{4}$/) ? s + ' ' + d.getFullYear() : s}, ${t}`
}
export const addrLine = (x: Addr) => (x.name ? `${x.name} <${x.addr}>` : x.addr)
export const plain = (html: string) => { const el = document.createElement('div'); el.innerHTML = html; return (el.textContent || '').replace(/\s+/g, ' ').trim() }

/** Treffer aus der Suche öffnen: Konto und Ordner wechseln, dann die Unterhaltung */
export async function openHit(acct: number, t: Thread & { folder: string }) {
  if (mail.acct !== acct || !mail.folders.length) { mail.acct = acct; pref.set('ws.mail.acct', String(acct)); await loadFolders() }
  mail.folder = t.folder; mail.filter = 'all'; mail.q = ''; mail.page = 1; mail.sel = []
  await loadList()
  await openThread(t)
}
