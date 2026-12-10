<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from './Icon.vue'
import { api, state } from '../api'
import { account, colorFor, loadAccounts, mail, openHit, shortDate, type Thread } from '../mail/store'
import { ARTEN, cal, member } from '../cal/store'
import { spot } from '../search'
import { loadTasks, tk, when } from '../cal/tasks'

// Suchfenster über Mails (aktuelles Konto), Termine, Aufgaben, Kontakte und Notizen; Strg+K öffnet es überall
interface Ev { id: number; occ: string; title: string; location: string; kind: string; owner: number; start: string; allDay: boolean }
interface Nt { id: number; title: string; preview: string; updatedAt: string; shared: boolean }
interface Ct { id: number; name: string; company: string; address: string; phone: string; shared: boolean }
interface Item { kind: 'mail' | 'ev' | 'note' | 'task' | 'contact'; key: string; title: string; sub: string; meta: string; color: string; letter?: string; icon?: string; go: () => void }
const route = useRoute(), router = useRouter()
const q = ref('')
const inp = ref<HTMLInputElement>()
const mails = ref<(Thread & { folder: string })[]>([])
const evs = ref<Ev[]>([])
const notes = ref<Nt[]>([])
const contacts = ref<Ct[]>([])
const sel = ref(0)
const busy = ref(false)

function onKey(e: KeyboardEvent) {
  if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); spot.open = !spot.open }
}
onMounted(() => document.addEventListener('keydown', onKey))
onUnmounted(() => document.removeEventListener('keydown', onKey))
watch(() => spot.open, async (o) => { if (o) { q.value = ''; mails.value = []; evs.value = []; notes.value = []; sel.value = 0; if (!mail.accounts.length) await loadAccounts().catch(() => {}); if (!tk.loaded) loadTasks(); api<Ct[]>('GET', '/api/contacts').then((c) => { contacts.value = c }).catch(() => {}); await nextTick(); inp.value?.focus() } })

let t = 0, n = 0
watch(q, (v) => {
  window.clearTimeout(t)
  t = window.setTimeout(async () => {
    const s = v.trim(), my = ++n
    if (s.length < 2) { mails.value = []; evs.value = []; notes.value = []; return }
    busy.value = true
    const acc = account()
    const [m, e, no] = await Promise.all([
      acc ? api<(Thread & { folder: string })[]>('GET', `/api/mail/${acc.id}/search?q=${encodeURIComponent(s)}`).catch(() => []) : Promise.resolve([]),
      api<Ev[]>('GET', `/api/search/events?q=${encodeURIComponent(s)}`).catch(() => []),
      api<Nt[]>('GET', `/api/notes/search?q=${encodeURIComponent(s)}`).catch(() => []),
    ])
    if (my !== n) return
    mails.value = m; evs.value = e; notes.value = no; sel.value = 0; busy.value = false
  }, 250)
})

const fmtEv = (e: Ev) => { const d = new Date(e.start); return `${d.toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' })}${e.allDay ? '' : ' · ' + e.start.slice(11)}` }
const term = computed(() => q.value.trim().toLowerCase())
const hasAll = (hay: string) => term.value.split(/\s+/).every((w) => hay.toLowerCase().includes(w))
const groups = computed(() => {
  const acc = account()
  const s = term.value.length >= 2
  const ta: Item[] = (s ? tk.list.filter((x) => hasAll(x.title + ' ' + x.note + ' ' + x.items.map((i) => i.t).join(' '))) : []).slice(0, 8).map((x) => ({ kind: 'task', key: 't' + x.id, title: x.title, sub: x.done ? 'Erledigt' : when(x), meta: '', color: '#2f8a5f', icon: 'tasks',
    go: () => { close(); router.push({ path: '/aufgaben', query: { id: x.id } }) } }))
  const ct: Item[] = (s ? contacts.value.filter((x) => hasAll(x.name + ' ' + x.company + ' ' + x.address + ' ' + x.phone)) : []).slice(0, 8).map((x) => ({ kind: 'contact', key: 'c' + x.id, title: x.name, sub: x.company || x.phone, meta: '', color: colorFor(x.name), letter: x.name[0]?.toUpperCase(),
    go: () => { close(); spot.contact = x.id; router.push('/kontakte') } }))
  const m: Item[] = mails.value.map((x) => ({ kind: 'mail', key: 'm' + x.folder + x.thread, title: x.subject || '(Ohne Betreff)', sub: x.from, meta: shortDate(x.date), color: colorFor(x.from), letter: x.from[0]?.toUpperCase(), go: () => { const accId = acc!.id; close(); router.push('/mail'); openHit(accId, x) } }))
  const e: Item[] = evs.value.map((x) => ({ kind: 'ev', key: 'e' + x.id, title: x.title, sub: (x.owner === state.me.id ? 'Mein Kalender' : member(x.owner)?.name ?? '') + (x.location ? ' · ' + x.location : ''), meta: fmtEv(x), color: (ARTEN as any)[x.kind]?.color ?? '#3b82c4', icon: (ARTEN as any)[x.kind]?.icon ?? 'cal',
    go: () => { close(); cal.anchor = new Date(x.occ + 'T12:00'); cal.pendingOpen = { id: x.id, occ: x.occ }; router.push('/kalender') } }))
  const nt: Item[] = notes.value.map((x) => ({ kind: 'note', key: 'n' + x.id, title: x.title || 'Ohne Titel', sub: x.preview || (x.shared ? 'Geteilt' : 'Privat'), meta: shortDate(x.updatedAt), color: '#8a6a4f', icon: 'note',
    go: () => { close(); spot.note = x.id; router.push('/notizen') } }))
  const g = [{ name: acc ? `E-Mail · ${acc.name}` : 'E-Mail', items: m, at: '/mail' }, { name: 'Kalender', items: e, at: '/kalender' }, { name: 'Aufgaben', items: ta, at: '/aufgaben' }, { name: 'Kontakte', items: ct, at: '/kontakte' }, { name: 'Notizen', items: nt, at: '/notizen' }]
  // Bereich, in dem gesucht wird, zuerst
  const here = g.findIndex((x) => route.path.startsWith(x.at))
  if (here > 0) g.unshift(g.splice(here, 1)[0])
  return g.filter((x) => x.items.length)
})
const flat = computed(() => groups.value.flatMap((g) => g.items))
function close() { spot.open = false }
function key(e: KeyboardEvent) {
  if (e.key === 'Escape') { e.preventDefault(); close() }
  else if (e.key === 'ArrowDown') { e.preventDefault(); sel.value = Math.min(flat.value.length - 1, sel.value + 1) }
  else if (e.key === 'ArrowUp') { e.preventDefault(); sel.value = Math.max(0, sel.value - 1) }
  else if (e.key === 'Enter') { e.preventDefault(); flat.value[sel.value]?.go() }
}
const idx = (it: Item) => flat.value.indexOf(it)
</script>

<template>
  <Teleport to="body">
    <template v-if="spot.open">
      <div class="spscrim fixed" @click="close"></div>
      <div class="spot fixed" role="dialog" aria-label="Suchen">
        <div class="spinp"><Icon name="search" /><input ref="inp" v-model="q" name="ws-suche" role="searchbox" aria-label="Suchen" type="search" data-bwignore data-1p-ignore data-lpignore="true" data-form-type="other" placeholder="Suchen" autocomplete="off" spellcheck="false" @keydown="key" /><kbd>esc</kbd></div>
        <template v-if="q.trim().length >= 2">
          <div v-if="!flat.length && !busy" class="spres"><div class="empty"><Icon name="search" /><b>Keine Treffer</b></div></div>
          <div v-else-if="flat.length" class="spres">
            <template v-for="g in groups" :key="g.name">
              <div class="spg">{{ g.name }}</div>
              <button v-for="it in g.items" :key="it.key" type="button" class="spi" :class="{ on: idx(it) === sel }" @mouseenter="sel = idx(it)" @click="it.go()">
                <span v-if="it.letter" class="avatar sm" :style="{ background: it.color }">{{ it.letter }}</span>
                <span v-else class="spic" :style="{ background: `color-mix(in srgb, ${it.color} 16%, var(--paper))`, color: it.color }"><Icon :name="it.icon!" /></span>
                <span class="spt"><b>{{ it.title }}</b><small>{{ it.sub }}<span v-if="it.meta" class="spm2">{{ it.sub ? ' · ' : '' }}{{ it.meta }}</span></small></span><span class="spm">{{ it.meta }}</span><kbd v-if="idx(it) === sel" class="spk">↵</kbd>
              </button>
            </template>
          </div>
          <div v-if="flat.length" class="spf"><span><kbd>↑</kbd><kbd>↓</kbd> auswählen</span><span><kbd>↵</kbd> öffnen</span><span><kbd>esc</kbd> schließen</span></div>
        </template>
      </div>
    </template>
  </Teleport>
</template>
