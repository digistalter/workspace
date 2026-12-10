import { reactive } from 'vue'

// Gemeinsamer Zustand: angemeldete Person, Hinweise unten (Toast)
export interface Me { id: number; name: string; first: string; login: string; color: string; avatar: string | null; role: 'admin' | 'user'; tourSeen: boolean }
const boot = JSON.parse(document.getElementById('boot')?.textContent || '{}')
export const state = reactive({ me: boot.me as Me, workspace: boot.workspace as string, single: !!boot.single as boolean, toast: null as null | { text: string; undo?: () => void }, offline: false, tour: null as number | null })

let toastTimer = 0
export function toast(text: string, undo?: () => void) {
  state.toast = { text, undo }
  window.clearTimeout(toastTimer)
  toastTimer = window.setTimeout(() => { state.toast = null }, undo ? 6000 : 3500)
}

export class ApiError extends Error {
  constructor(message: string, public data: any = null) { super(message) }
}

/** Anfrage an die eigene Schnittstelle. Bei Verbindungsabbruch wird kurz gewartet und erneut versucht. */
export async function api<T = any>(method: string, url: string, body?: unknown, tries = 3): Promise<T> {
  let res: Response
  try {
    res = await fetch(url, {
      method,
      credentials: 'same-origin',
      headers: { 'X-Workspace': '1', ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}) },
      body: body !== undefined ? JSON.stringify(body) : undefined,
    })
  } catch {
    if (tries > 1) {
      state.offline = true
      await new Promise((r) => setTimeout(r, 2000))
      return api<T>(method, url, body, tries - 1)
    }
    throw new ApiError('Keine Verbindung. Bitte versuche es gleich noch einmal.')
  }
  state.offline = false
  if (res.status === 401 || (res.redirected && res.url.includes('/anmelden'))) {
    location.href = '/anmelden'
    throw new ApiError('Bitte melde dich neu an.')
  }
  const data = res.headers.get('Content-Type')?.includes('json') ? await res.json() : null
  if (!res.ok) throw new ApiError(data?.error || 'Das hat nicht geklappt. Bitte versuche es noch einmal.', data)
  return data as T
}

/** „heute, 11:02“, „gestern“, „03.11.2026“ */
export function when(iso: string | null | undefined): string {
  if (!iso) return 'noch nie'
  const d = new Date(iso), now = new Date()
  const time = d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })
  const day = (x: Date) => new Date(x.getFullYear(), x.getMonth(), x.getDate()).getTime()
  const diff = Math.round((day(now) - day(d)) / 86400000)
  if (Date.now() - d.getTime() < 120000) return 'gerade eben'
  if (diff === 0) return `heute, ${time}`
  if (diff === 1) return `gestern, ${time}`
  return d.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' })
}

export function bytes(n: number | null): string {
  if (n == null) return 'unbekannt'
  if (n > 1e9) return (n / 1e9).toFixed(1).replace('.', ',') + ' GB'
  if (n > 1e6) return Math.round(n / 1e6) + ' MB'
  return Math.max(1, Math.round(n / 1e3)) + ' KB'
}

/** Im Browser gemerkte Einstellungen, getrennt je Person (mehrere Personen können denselben Browser nutzen) */
export const pref = {
  key: (k: string) => `${k}.${state.me?.id ?? 0}`,
  get: (k: string) => localStorage.getItem(pref.key(k)),
  set: (k: string, v: string) => localStorage.setItem(pref.key(k), v),
  remove: (k: string) => localStorage.removeItem(pref.key(k)),
}

/** Avatar: eigenes Bild, sonst Buchstabe auf Farbe */
export function avStyle(p?: { id: number; color: string; avatar?: string | null } | null): Record<string, string> {
  if (!p) return {}
  return p.avatar ? { background: `${p.color} center / cover no-repeat url("/api/avatar/${p.id}?v=${p.avatar}")`, color: 'transparent' } : { background: p.color }
}

/** Gemeinsames Postfach: Bild vom Admin, sonst Buchstabe auf Grau; `data` = gerade gewähltes, noch nicht gespeichertes Bild */
export const BOX_COLOR = '#5f6b7a'
export function boxStyle(b?: { id?: number; avatar?: string | null; data?: string | null } | null): Record<string, string> {
  const url = b?.data ?? (b?.avatar && b.id ? `/api/box-avatar/${b.id}?v=${b.avatar}` : null)
  return url ? { background: `${BOX_COLOR} center / cover no-repeat url("${url}")`, color: 'transparent' } : { background: BOX_COLOR }
}

/** Bild quadratisch zuschneiden und verkleinern (passiert im Browser, hochgeladen wird nur ein kleines JPEG) */
export async function squareJpeg(file: File, size = 256): Promise<string> {
  const bmp = await createImageBitmap(file)
  const s = Math.min(bmp.width, bmp.height)
  const c = document.createElement('canvas'); c.width = c.height = size
  const g = c.getContext('2d')!
  g.imageSmoothingQuality = 'high'
  g.drawImage(bmp, (bmp.width - s) / 2, (bmp.height - s) / 2, s, s, 0, 0, size, size)
  bmp.close()
  return c.toDataURL('image/jpeg', 0.88)
}
