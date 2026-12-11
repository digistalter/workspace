import { reactive } from 'vue'
import { api, avStyle } from './api'

// Personen im Workspace nach E-Mail-Adresse: Mails und Kontakte von Kolleginnen zeigen ihr Profilbild
export interface Person { id: number; name: string; color: string; avatar: string | null; addresses: string[] }
const byAddr = reactive(new Map<string, Person>())
/** Alle im Workspace, für Avatar-Stapel */
export const team = reactive<Person[]>([])
let loading: Promise<void> | null = null
export function loadPeople(force = false) {
  if (loading && !force) return loading
  loading = api<Person[]>('GET', '/api/people').then((list) => {
    byAddr.clear(); team.splice(0, team.length, ...list)
    list.forEach((p) => p.addresses.forEach((a) => byAddr.set(a.toLowerCase(), p)))
  }).catch(() => { loading = null })
  return loading
}
export const personByAddr = (addr?: string | null) => (addr ? byAddr.get(addr.toLowerCase()) ?? null : null)
/** Profilbild, wenn die Adresse zu jemandem im Workspace gehört, sonst Buchstabe auf der angegebenen Farbe */
export const faceFor = (addr: string | null | undefined, color: string) => { const p = personByAddr(addr); return p ? avStyle(p) : { background: color } }
