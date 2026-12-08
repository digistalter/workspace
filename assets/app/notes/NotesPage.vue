<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import AppDialog from '../components/AppDialog.vue'
import { api, ApiError, avStyle, pref, state, toast, when } from '../api'
import { sampleNotes, tourOn } from '../sample'
import type { NoteItem } from './types'
import { spot } from '../search'
import NoteEditor from './NoteEditor.vue'

// Notizen: privat oder geteilt. Gespeichert wird beim Schreiben; schreibt jemand anderes, ist die Notiz kurz gesperrt.
interface Person { id: number; name: string; first: string; color: string; avatar: string | null }

const list = ref<NoteItem[]>([])
const people = ref<Person[]>([])
const q = ref('')
const searchOpen = ref(false)
const searchEl = ref<HTMLInputElement>()
function openSearch() { searchOpen.value = true; nextTick(() => searchEl.value?.focus()) }
function closeSearch() { searchOpen.value = false; q.value = '' }
const filter = ref<'all' | 'mine' | 'shared'>((pref.get('ws.notes.filter') as any) || 'all')
function setFilter(f: 'all' | 'mine' | 'shared') { filter.value = f; pref.set('ws.notes.filter', f) }
const person = (id: number | null) => people.value.find((p) => p.id === id)

async function load() {
  list.value = await api<NoteItem[]>('GET', '/api/notes')
  if (tourOn() && !list.value.length) list.value = sampleNotes()
}
onMounted(async () => { people.value = await api<Person[]>('GET', '/api/notes/people'); await load(); openPending() })
// Aus der Schnellsuche geöffnet
function openPending() { const id = spot.note; if (!id) return; spot.note = 0; const n = list.value.find((x) => x.id === id); if (n) { setFilter('all'); q.value = ''; open(n) } }
watch(() => spot.note, (id) => { if (id && list.value.length) openPending() })
watch(() => state.tour == null, (ended) => { if (ended && list.value.some((n) => n.id < 0)) { cur.value = null; load() } })

const shown = computed(() => {
  const s = q.value.trim().toLowerCase()
  return list.value.filter((n) => (filter.value === 'all' || (filter.value === 'shared') === n.shared) && (!s || (n.title + ' ' + (n.preview ?? '')).toLowerCase().includes(s)))
})
const empty = computed(() => (q.value.trim() ? ['search', 'Keine Treffer'] : filter.value === 'shared' ? ['people', 'Keine geteilten Notizen'] : filter.value === 'mine' ? ['note', 'Keine privaten Notizen'] : ['note', 'Noch keine Notizen']))
// Liste in Gruppen: Heute, Diese Woche, Früher
const dayStart = (d: Date) => new Date(d.getFullYear(), d.getMonth(), d.getDate())
const today = () => dayStart(new Date())
const weekStart = () => { const t = today(); t.setDate(t.getDate() - ((t.getDay() + 6) % 7)); return t }
const groupOf = (iso: string) => { const d = new Date(iso); return d >= today() ? 'Heute' : d >= weekStart() ? 'Diese Woche' : 'Früher' }
const groups = computed(() => {
  const out: { label: string; items: NoteItem[] }[] = []
  for (const n of shown.value) { const l = groupOf(n.updatedAt); const g = out.find((x) => x.label === l); if (g) g.items.push(n); else out.push({ label: l, items: [n] }) }
  return out
})
const dateShort = (iso: string) => {
  const d = new Date(iso), g = groupOf(iso)
  if (g === 'Heute') return d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })
  if (g === 'Diese Woche') return d.toLocaleDateString('de-DE', { weekday: 'short' })
  return d.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: d.getFullYear() === new Date().getFullYear() ? undefined : '2-digit' })
}
// Mit wem geteilt, in Kurzform (Liste und Chip)
const firstNames = (ids: number[]) => ids.filter((id) => id !== state.me.id).map((id) => person(id)?.first ?? '').filter(Boolean)
const andJoin = (l: string[]) => (l.length > 1 ? l.slice(0, -1).join(', ') + ' und ' + l[l.length - 1] : l[0] ?? '')
function shareText(n: NoteItem): string {
  if (!n.mine) return 'Von ' + (person(n.owner)?.first ?? 'jemand anderem')
  if (n.all) return 'Für alle'
  const l = firstNames(n.with)
  return !l.length ? '' : l.length <= 2 ? 'Mit ' + andJoin(l) : `Mit ${l.length} Personen`
}

// ---------- Geöffnete Notiz ----------
const cur = ref<NoteItem | null>(null)
const title = ref('')
const body = ref('')
const dirty = ref(false)
const saving = ref(false)
const titleEl = ref<HTMLInputElement>()
const bodyEl = ref<InstanceType<typeof NoteEditor>>()
/** Reiner Text aus dem formatierten Inhalt (Liste, Vorschau) */
const plain = (html: string) => { const d = new DOMParser().parseFromString(html.replace(/<\/(p|h2|h3|li|td|th)>/g, ' $&'), 'text/html'); return (d.body.textContent ?? '').replace(/\s+/g, ' ').trim() }
const locked = computed(() => !!cur.value?.editing)
let timer = 0, poll = 0, applying = false

function fill(n: NoteItem) { applying = true; cur.value = n; title.value = n.title; body.value = n.body ?? ''; dirty.value = false; nextTick(() => { applying = false }) }
async function open(n: NoteItem) {
  if (cur.value?.id === n.id) return
  await leave()
  if (n.id < 0) { fill({ ...n, body: `<p>${n.preview ?? ''}</p>` }); return }
  fill(await api<NoteItem>('GET', `/api/notes/${n.id}`))
}
/** Vor dem Wechsel: offene Änderungen speichern, leere eigene Notiz verwerfen, Sperre freigeben */
async function leave() {
  const n = cur.value
  if (!n || n.id < 0) { cur.value = null; return }
  window.clearTimeout(timer)
  if (dirty.value) await save()
  if (n.mine && !title.value.trim() && !plain(body.value) && !body.value.includes('<img')) {
    await api('DELETE', `/api/notes/${n.id}`).catch(() => null)
    list.value = list.value.filter((x) => x.id !== n.id)
  } else await api('POST', `/api/notes/${n.id}/release`).catch(() => null)
  cur.value = null
}
watch([title, body], () => {
  if (applying || !cur.value || cur.value.id < 0) return
  dirty.value = true
  window.clearTimeout(timer)
  timer = window.setTimeout(save, 700)
})
async function save() {
  const n = cur.value
  if (!n || !dirty.value || saving.value) return
  saving.value = true; dirty.value = false
  try {
    const r = await api<{ version: number; updatedAt: string }>('PATCH', `/api/notes/${n.id}`, { title: title.value, body: body.value, version: n.version })
    Object.assign(n, { version: r.version, updatedAt: r.updatedAt, updatedBy: state.me.id, updatedByName: state.me.first, title: title.value.trim() })
    const item = list.value.find((x) => x.id === n.id)
    if (item) { Object.assign(item, { title: n.title, version: r.version, updatedAt: r.updatedAt, preview: plain(body.value).slice(0, 140) }); list.value = [item, ...list.value.filter((x) => x !== item)] }
  } catch (e: any) {
    if (e instanceof ApiError && e.data?.note) { fill(e.data.note); toast(e.message) } else { dirty.value = true; toast(e.message) }
  } finally { saving.value = false }
}
// Änderungen der anderen holen, solange man selbst nicht schreibt
async function refresh() {
  const n = cur.value
  if (!n || n.id < 0 || dirty.value || saving.value || document.visibilityState !== 'visible') return
  try {
    const fresh = await api<NoteItem>('GET', `/api/notes/${n.id}`)
    if (cur.value?.id !== n.id || dirty.value) return
    if (fresh.version !== n.version || !!fresh.editing !== !!n.editing) fill(fresh)
  } catch { cur.value = null; load() }
}
onMounted(() => { poll = window.setInterval(refresh, 4000); window.addEventListener('beforeunload', flushOnUnload) })
onUnmounted(() => { window.clearInterval(poll); window.removeEventListener('beforeunload', flushOnUnload); leave() })
function flushOnUnload() { if (cur.value && dirty.value) { save() } }

async function create() {
  if (tourOn()) return
  await leave()
  const n = await api<NoteItem>('POST', '/api/notes', { title: '', body: '' })
  list.value = [{ ...n, preview: '' }, ...list.value]
  if (filter.value === 'shared') setFilter('all')
  fill(n)
  nextTick(() => titleEl.value?.focus())
}

const metaLine = computed(() => {
  const n = cur.value; if (!n) return ''
  const w = when(n.updatedAt)
  const by = n.updatedBy && n.updatedBy !== state.me.id && n.updatedByName ? ` von ${n.updatedByName}` : ''
  return `Geändert ${/^\d/.test(w) ? 'am ' + w : w}${by}`
})
// Teilen-Chip: Gesichter und Kurztext
const chip = computed(() => {
  const n = cur.value; if (!n || n.id < 0) return null
  const ids = !n.mine ? [n.owner] : n.all ? people.value.map((p) => p.id).filter((id) => id !== state.me.id) : n.with.filter((id) => id !== state.me.id)
  return { faces: ids.slice(0, 3).map(person).filter(Boolean) as Person[], label: shareText(n) || 'Privat' }
})
// Am Handy: beim Schreiben Leiste unten ausblenden, Formatleiste sitzt über der Tastatur
const typing = ref(false)
watch(typing, (t) => document.body.classList.toggle('ntyping', t))
onUnmounted(() => document.body.classList.remove('ntyping'))
const more = ref(false)
const closeMore = () => { more.value = false }
onMounted(() => document.addEventListener('click', closeMore))
onUnmounted(() => document.removeEventListener('click', closeMore))

// ---------- Teilen und löschen ----------
const sh = ref<null | { mode: 'private' | 'some' | 'all'; ids: number[]; busy: boolean }>(null)
function openShare() { const n = cur.value!; sh.value = { mode: n.all ? 'all' : n.with.length ? 'some' : 'private', ids: [...n.with], busy: false } }
function togglePerson(id: number) { const s = sh.value!; const i = s.ids.indexOf(id); if (i >= 0) s.ids.splice(i, 1); else s.ids.push(id) }
const others = computed(() => people.value.filter((p) => p.id !== state.me.id))
async function saveShare() {
  const s = sh.value!, n = cur.value!; s.busy = true
  try {
    const r = await api<NoteItem>('PUT', `/api/notes/${n.id}/share`, { all: s.mode === 'all', members: s.mode === 'some' ? s.ids : [] })
    Object.assign(n, { all: r.all, with: r.with, shared: r.shared })
    const item = list.value.find((x) => x.id === n.id); if (item) Object.assign(item, { all: r.all, with: r.with, shared: r.shared })
    toast(r.all ? 'Für alle im Workspace geteilt' : r.with.length ? 'Geteilt' : 'Wieder privat'); sh.value = null
  } finally { if (sh.value) sh.value.busy = false }
}
const del = ref(false)
async function remove() {
  const n = cur.value!; del.value = false
  await api('DELETE', `/api/notes/${n.id}`)
  cur.value = null; list.value = list.value.filter((x) => x.id !== n.id); toast('Notiz gelöscht')
}
</script>

<template>
  <div class="hb nhb srch" :class="{ searching: searchOpen }">
    <button type="button" class="btn sug cnew" title="Neue Notiz" @click="create"><Icon name="plus" /><span class="lbl"> Neue Notiz</span></button>
    <span class="t hlabel">Notizen</span>
    <span class="spacer"></span>
    <div class="search csearch"><Icon name="search" /><input ref="searchEl" v-model="q" name="ws-notizsuche" aria-label="Notizen suchen" type="search" data-bwignore data-1p-ignore data-lpignore="true" data-form-type="other" placeholder="Notizen durchsuchen" autocomplete="off" @keydown.esc="closeSearch"></div>
    <IconButton class="sbtn" icon="search" title="Suchen" @click="openSearch" />
    <IconButton class="sclose" icon="x" title="Suche schließen" @click="closeSearch" />
    <slot name="user" />
  </div>
  <div class="content contacts notes" :class="{ reading: !!cur }">
    <button type="button" class="fab cfab" title="Neue Notiz" aria-label="Neue Notiz" @click="create"><Icon name="plus" /></button>
    <div class="clist">
      <div class="cseg"><span class="vseg"><button v-for="[k, l] in [['all', 'Alle'], ['mine', 'Privat'], ['shared', 'Geteilt']]" :key="k" type="button" :class="{ on: filter === k }" @click="setFilter(k as any)">{{ l }}</button></span></div>
      <template v-for="g in groups" :key="g.label">
        <div class="ngh">{{ g.label }}</div>
        <div class="ngroup">
          <div v-for="n in g.items" :key="n.id" class="nrow" :class="{ on: n.id === cur?.id }" @click="open(n)">
            <div class="nt"><b>{{ (n.id === cur?.id ? title.trim() : n.title) || 'Ohne Titel' }}</b><small>{{ dateShort(n.updatedAt) }}</small></div>
            <p>{{ (n.id === cur?.id ? plain(body) : n.preview) || 'Kein Text' }}</p>
            <span v-if="shareText(n)" class="nshare"><Icon name="people" />{{ shareText(n) }}</span>
          </div>
        </div>
      </template>
      <div v-if="!shown.length" class="empty" style="height:200px"><Icon :name="empty[0]" /><b>{{ empty[1] }}</b></div>
    </div>

    <div v-if="cur" class="cdetail">
      <div class="nbar">
        <IconButton class="nback" icon="back" title="Zurück" @click="leave" />
        <span class="nsaved" :class="{ busy: saving || dirty }"><template v-if="saving || dirty">Speichert …</template><template v-else><Icon name="check" />Gespeichert</template></span>
        <span class="nfill"></span>
        <RouterLink v-for="tk in cur.tasks ?? []" :key="tk.id" :to="'/aufgaben?id=' + tk.id" class="nchip ntask" :title="'Gehört zu „' + tk.title + '“'"><Icon name="tasks" /><span class="nct">{{ tk.title }}</span></RouterLink>
        <button v-if="chip" type="button" class="nchip" :class="{ ro: !cur.mine }" :title="cur.mine ? 'Teilen' : ''" @click="cur.mine && openShare()">
          <span v-if="chip.faces.length" class="nfaces"><i v-for="p in chip.faces" :key="p.id" :style="avStyle(p)">{{ p.name[0] }}</i></span><Icon v-else name="lock" />{{ chip.label }}
        </button>
        <span v-if="cur.mine && cur.id > 0" class="nmore">
          <IconButton icon="dots" title="Mehr" @click.stop="more = !more" />
          <div v-if="more" class="menu" style="right:0;top:calc(100% + 4px);min-width:180px" @click.stop>
            <button type="button" class="danger" @click="more = false; del = true"><Icon name="trash" /> Löschen …</button>
          </div>
        </span>
      </div>
      <div class="cbody nbody">
        <div v-if="locked" class="lockbar live"><span class="avatar sm" :style="avStyle(person(cur.editing!.id))">{{ cur.editing!.name[0] }}</span><div class="w"><b>{{ cur.editing!.name }} schreibt gerade …</b><small>Du kannst gleich weiterschreiben.</small></div></div>
        <input ref="titleEl" v-model="title" class="ntitle" placeholder="Titel" maxlength="200" :readonly="locked || cur.id < 0" aria-label="Titel" @keydown.enter.prevent="bodyEl?.focus()" @keydown.tab.exact.prevent="bodyEl?.focus()">
        <p class="nmeta">{{ metaLine }}</p>
        <NoteEditor ref="bodyEl" v-model="body" :readonly="locked || cur.id < 0" :note-id="cur.id" @typing="typing = $event" />
      </div>
    </div>
    <div v-else class="cdetail cidle">
      <div class="empty"><Icon name="note" /><b>Keine Notiz ausgewählt</b><button type="button" class="btn sug" style="margin-top:6px" @click="create"><Icon name="plus" /> Neue Notiz</button></div>
    </div>
  </div>

  <AppDialog v-if="sh" title="Notiz teilen" action="Speichern" :busy="sh.busy" :disabled="sh.mode === 'some' && !sh.ids.length" @close="sh = null" @act="saveShare">
    <div class="kinds three">
      <button type="button" :class="{ on: sh.mode === 'private' }" @click="sh.mode = 'private'"><Icon name="lock" /><span>Privat</span><small>Nur du</small></button>
      <button type="button" :class="{ on: sh.mode === 'some' }" @click="sh.mode = 'some'"><Icon name="user" /><span>Ausgewählte</span><small>Einzelne Personen</small></button>
      <button type="button" :class="{ on: sh.mode === 'all' }" @click="sh.mode = 'all'"><Icon name="people" /><span>Alle</span><small>Ganzer Workspace</small></button>
    </div>
    <p v-if="sh.mode === 'some' && !others.length" class="small muted" style="margin:14px 0 0">Außer dir ist noch niemand im Workspace. Sobald jemand die Einladung annimmt, kannst du hier mit ihm teilen.</p>
    <div v-else-if="sh.mode === 'some'" class="field" style="margin:14px 0 0"><span>Mit wem?</span><div class="wsel wselp" :class="{ many: others.length > 3 }" :style="{ '--n': others.length <= 5 ? Math.max(others.length, 1) : Math.ceil(others.length / 2) }">
      <button v-for="p in others" :key="p.id" type="button" :class="{ on: sh.ids.includes(p.id) }" @click="togglePerson(p.id)"><i class="av" :style="avStyle(p)">{{ p.name[0] }}</i>{{ p.first }}<Icon v-if="sh.ids.includes(p.id)" name="check" /></button>
    </div></div>
    <p v-if="sh.mode !== 'private'" class="small muted" style="margin:12px 0 0">Wer die Notiz sieht, kann sie auch bearbeiten. Löschen kannst nur du.</p>
  </AppDialog>
  <AppDialog v-if="del && cur" :title="`„${cur.title || 'Ohne Titel'}“ löschen?`" confirm danger action="Löschen" @close="del = false" @act="remove">
    <p style="margin:0">{{ cur.shared ? 'Die Notiz verschwindet auch bei allen, mit denen du sie geteilt hast.' : 'Die Notiz lässt sich danach nicht wiederherstellen.' }}</p>
  </AppDialog>
</template>
