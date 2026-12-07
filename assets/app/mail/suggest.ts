import { api } from '../api'

// Empfänger-Vorschläge: Kontakte und Adressen, mit denen man schon geschrieben hat
export interface Suggestion { name: string; addr: string }
const cache = new Map<string, Suggestion[]>()
export async function suggest(q: string, account: number): Promise<Suggestion[]> {
  const k = account + ':' + q.toLowerCase()
  if (cache.has(k)) return cache.get(k)!
  try {
    const r = await api<Suggestion[]>('GET', `/api/contacts/suggest?q=${encodeURIComponent(q)}&account=${account}`)
    cache.set(k, r)
    return r
  } catch { return [] }
}
