<!-- Aufgaben: links die Ansichten (Meine, Vergeben, Vorlagen, Erledigt, Team), in der Mitte die Liste, rechts die geöffnete Aufgabe oder Vorlage -->
<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { spot } from '../search'
import IconButton from '../components/IconButton.vue'
import { avStyle, pref, state, toast } from '../api'
import { cal, load as loadCal, member } from '../cal/store'
import { checkTask, doneTasks, groupTasks, isGiven, isMine, loadTasks, loadTemplates, mayCheck, needsMe, seenTask, tk, when, type Task, type TaskGroup, type Template } from '../cal/tasks'
import TaskDetail from './TaskDetail.vue'
import TemplateDetail from './TemplateDetail.vue'

const route = useRoute()
const router = useRouter()
onMounted(async () => {
  if (!cal.members.length) loadCal()
  await Promise.all([loadTasks(), loadTemplates()])
  fromRoute()
})

// Ansicht: eigene Liste, vergebene, Vorlagen, erledigte oder die einer Person
type View = 'mine' | 'given' | 'tpl' | 'done' | number
const saved = pref.get('ws.tasks.view')
// Single: Offen, Vorlagen, Erledigt (nichts zu vergeben, kein Team)
const view = ref<View>(saved === 'tpl' || saved === 'done' ? saved : state.single ? 'mine' : saved && /^\d+$/.test(saved) ? Number(saved) : saved === 'given' ? 'given' : 'mine')
function setView(v: View) { view.value = v; pref.set('ws.tasks.view', String(v)); if (v !== 'tpl') closeTpl() }


const mine = computed(() => tk.list.filter(isMine))
const given = computed(() => tk.list.filter(isGiven))
const team = computed(() => cal.members.filter((m) => m.id !== state.me.id).map((m) => {
  const open = tk.list.filter((t) => t.assignee === m.id && !t.done)
  return { m, open: open.length, late: open.filter((t) => t.late).length }
}))
const counts = computed(() => ({
  mine: mine.value.filter((t) => !t.done).length,
  given: given.value.filter((t) => !t.done).length,
  fresh: mine.value.filter((t) => !t.done && needsMe(t)).length,
  tpl: tk.templates.length,
}))

const groups = computed<TaskGroup[]>(() => {
  const v = view.value
  let g: TaskGroup[]
  if (v === 'mine') g = groupTasks(mine.value)
  else if (v === 'given') g = groupTasks(given.value, false)
  else if (v === 'tpl') g = []
  else if (v === 'done') g = [{ key: 'done', name: 'Erledigt', list: doneTasks(tk.list) }]
  else g = groupTasks(tk.list.filter((t) => t.assignee === v), false)
  return g.filter((x) => x.list.length)
})
const viewName = computed(() => (typeof view.value === 'number' ? member(view.value)?.first ?? '' : { mine: state.single ? 'Offen' : 'Meine', given: 'Vergeben', tpl: 'Vorlagen', done: 'Erledigt' }[view.value]))
const empty = computed(() => (view.value === 'done' ? 'Noch nichts erledigt' : view.value === 'given' ? 'Nichts vergeben' : 'Nichts zu tun'))

// Vorlagen: geöffnete oder neue
const selTpl = ref<Template | null>(null)
const tplDraft = ref(false)
function openTpl(x: Template) { selId.value = null; draft.value = false; tplDraft.value = false; selTpl.value = x }
function closeTpl() { selTpl.value = null; tplDraft.value = false }
function tplCreated(x: Template) { tplDraft.value = false; selTpl.value = x }
function tplUsed(id: number) { closeTpl(); setView('mine'); created(id) }

// Geöffnete Aufgabe oder neue (Entwurf)
const selId = ref<number | null>(null)
const draft = ref(false)
const sel = computed(() => tk.list.find((t) => t.id === selId.value) ?? null)
function select(t: Task) { closeTpl(); draft.value = false; selId.value = t.id; seenTask(t); router.replace({ query: { id: t.id } }) }
function startNew() {
  if (view.value === 'tpl') { selTpl.value = null; tplDraft.value = true; return }
  selId.value = null; draft.value = true; router.replace({ query: { neu: '1' } })
}
const newLabel = computed(() => (view.value === 'tpl' ? 'Neue Vorlage' : 'Neue Aufgabe'))
function close() { selId.value = null; draft.value = false; router.replace({ query: {} }) }
function created(id: number) { draft.value = false; selId.value = id; router.replace({ query: { id } }) }
function fromRoute() {
  if (route.query.neu) { startNew(); return }
  const id = Number(route.query.id)
  const t = tk.list.find((x) => x.id === id)
  if (!t) return
  // Ansicht passend wählen, damit die Aufgabe in der Liste steht
  if (!isMine(t) && isGiven(t) && view.value === 'mine') setView('given')
  if (t.done) setView('done')
  select(t)
}
watch(() => route.query, () => { if (tk.loaded && (route.query.neu || (route.query.id && Number(route.query.id) !== selId.value))) fromRoute() })
// Breite Ansicht: immer ein Eintrag geöffnet, sonst der erste der Liste (am Handy bleibt die Liste stehen)
function pickFirst() {
  if (!tk.loaded || draft.value || tplDraft.value || route.query.neu || !window.matchMedia('(min-width: 761px)').matches) return
  if (view.value === 'tpl') { if (!selTpl.value && tk.templates.length) openTpl(tk.templates[0]); return }
  const flat = groups.value.flatMap((g) => g.list)
  if (sel.value && flat.includes(sel.value)) return
  if (flat.length) select(flat[0])
}
watch(() => [tk.loaded, view.value, selId.value, selTpl.value, draft.value, tplDraft.value, tk.templates.length, groups.value.map((g) => g.list.length).join()], () => pickFirst(), { flush: 'post' })

const doneN = (t: Task) => t.items.filter((x) => x.done).length
const showAssignee = (t: Task) => !state.single && view.value === 'given' || view.value === 'done' || (t.assignee !== state.me.id && typeof view.value !== 'number')
/** Wer beteiligt ist, als Gesichter: bei neuer Zuteilung von wem, sonst zuständig und Personen an Schritten (ohne mich in „Meine“) */
function faces(t: Task) {
  if (state.single) return { list: [], more: 0, label: '' }
  let ids: number[]
  if (needsMe(t)) ids = [t.owner]
  else {
    ids = [...new Set([t.assignee, ...t.items.map((x) => x.who).filter((x): x is number => x != null)])]
    if (!showAssignee(t)) ids = ids.filter((id) => id !== state.me.id && id !== t.assignee)
  }
  const ms = ids.map((id) => member(id)).filter((m): m is NonNullable<typeof m> => !!m)
  const label = (needsMe(t) ? 'Von ' : '') + ms.map((m) => (m.id === state.me.id ? 'dir' : m.first)).join(', ')
  return { list: ms.slice(0, ms.length > 4 ? 3 : 4), more: ms.length > 4 ? ms.length - 3 : 0, label }
}
async function toggle(t: Task) {
  const was = t.done
  const r = await checkTask(t, 'all')
  if (r) toast(was ? 'Wieder offen' : 'Erledigt', async () => { await checkTask(r, 'all') })
}
const sub = (t: Task) => {
  if (needsMe(t)) return t.assignee === state.me.id && !t.accepted ? 'Annehmen oder ablehnen' : 'Schritt annehmen oder ablehnen'
  if (t.stale && t.mode === 'open') return `seit ${t.stale} Wochen offen`
  return when(t)
}
</script>

<template>
  <div class="hb thb">
    <button type="button" class="btn sug cnew" :title="newLabel" @click="startNew"><Icon name="plus" /><span class="lbl"> {{ newLabel }}</span></button>
    <span class="t hlabel">Aufgaben</span>
    <span class="spacer"></span>
    <IconButton icon="search" title="Suchen (Strg+K)" @click="spot.open = true" />
    <slot name="user" />
  </div>
  <div class="content taskpage" :class="{ reading: !!sel || draft || !!selTpl || tplDraft }">
    <nav class="side tside2">
      <div class="frow" :class="{ on: view === 'mine' }" @click="setView('mine')"><Icon :name="state.single ? 'tasks' : 'user'" /><span class="n">{{ state.single ? 'Offen' : 'Meine' }}</span><span v-if="counts.mine" class="cnt" :class="{ new: counts.fresh }" :title="counts.fresh ? counts.fresh + ' neu' : ''">{{ counts.mine }}</span></div>
      <div v-if="!state.single" class="frow" :class="{ on: view === 'given' }" @click="setView('given')"><Icon name="send" /><span class="n">Vergeben</span><span v-if="counts.given" class="cnt">{{ counts.given }}</span></div>
      <div class="frow" :class="{ on: view === 'tpl' }" @click="setView('tpl')"><Icon name="copy" /><span class="n">Vorlagen</span><span v-if="counts.tpl" class="cnt">{{ counts.tpl }}</span></div>
      <div class="frow" :class="{ on: view === 'done' }" @click="setView('done')"><Icon name="check" /><span class="n">Erledigt</span></div>
      <template v-if="team.length">
        <div class="fhead"><span class="fh">Team</span></div>
        <div v-for="p in team" :key="p.m.id" class="frow" :class="{ on: view === p.m.id }" @click="setView(p.m.id)">
          <i class="tav" :style="avStyle(p.m)">{{ p.m.name[0] }}</i><span class="n">{{ p.m.name }}</span>
          <span v-if="p.late" class="cnt late">{{ p.late }} überfällig</span><span v-else-if="p.open" class="cnt">{{ p.open }}</span>
        </div>
      </template>
    </nav>

    <div class="clist tlist">
      <div class="cseg" :class="{ four: !state.single }"><span class="vseg">
        <button type="button" :class="{ on: view === 'mine' || typeof view === 'number' }" @click="setView('mine')">{{ state.single ? 'Offen' : 'Meine' }}<i v-if="counts.mine" class="vcount" :class="{ new: counts.fresh }">{{ counts.mine }}</i></button>
        <button v-if="!state.single" type="button" :class="{ on: view === 'given' }" @click="setView('given')">Vergeben<i v-if="counts.given" class="vcount">{{ counts.given }}</i></button>
        <button type="button" :class="{ on: view === 'tpl' }" @click="setView('tpl')">Vorlagen</button>
        <button type="button" :class="{ on: view === 'done' }" @click="setView('done')">Erledigt</button>
      </span></div>
      <template v-if="view === 'tpl'">
        <div class="ngroup">
          <div v-for="x in tk.templates" :key="x.id" class="trw tplr" :class="{ on: selTpl?.id === x.id }" @click="openTpl(x)">
            <span class="tplic"><Icon name="copy" /></span>
            <div class="w"><b>{{ x.title }}</b><small>{{ x.items.length ? x.items.length === 1 ? '1 Schritt' : x.items.length + ' Schritte' : 'Ohne Schritte' }}</small></div>
          </div>
        </div>
        <div v-if="!tk.templates.length" class="empty" style="height:240px"><Icon name="copy" /><b>Keine Vorlagen</b><span>Für Abläufe, die immer wieder gleich sind. Jede Aufgabe lässt sich über „Mehr“ als Vorlage speichern.</span></div>
      </template>
      <template v-for="g in groups" :key="g.key">
        <div class="ngh tgh2" :class="'g-' + g.key">{{ g.name }} <small>{{ g.list.length }}</small></div>
        <div class="ngroup">
          <div v-for="t in g.list" :key="t.id" class="trw" :class="{ on: t.id === selId, done: t.done }" @click="select(t)">
            <button type="button" class="cb" :class="{ on: t.done }" :title="t.done ? 'Wieder öffnen' : 'Erledigt'" :disabled="!mayCheck(t, 'all') || needsMe(t)" @click.stop="toggle(t)"><Icon name="check" /></button>
            <div class="w">
              <b><i v-if="t.unseen" class="tnew" :class="t.unseen.k"></i>{{ t.title }}</b>
              <small :class="{ latetxt: t.late }">{{ sub(t) }}</small>
            </div>
            <span v-if="faces(t).list.length" class="nfaces tfaces" :title="faces(t).label"><i v-for="m in faces(t).list" :key="m.id" :style="avStyle(m)">{{ m.name[0] }}</i><i v-if="faces(t).more" class="more">+{{ faces(t).more }}</i></span>
            <em v-if="t.items.length" class="tcount">{{ doneN(t) }}/{{ t.items.length }}</em>
          </div>
        </div>
      </template>
      <div v-if="tk.loaded && view !== 'tpl' && !groups.length" class="empty" style="height:220px"><Icon name="check" /><b>{{ empty }}</b></div>
    </div>

    <TemplateDetail v-if="selTpl || tplDraft" :key="tplDraft ? 'neu' : 'v' + selTpl?.id" :tpl="tplDraft ? null : selTpl" @close="closeTpl" @created="tplCreated" @used="tplUsed" />
    <TaskDetail v-else-if="sel || draft" :key="draft ? 'neu' : String(selId)" :task="draft ? null : sel" :back="viewName" :assignee="typeof view === 'number' ? view : state.me.id" @close="close" @created="created" />
    <div v-else class="tdidle"><div class="empty"><Icon :name="view === 'tpl' ? 'copy' : 'tasks'" /><b>{{ view === 'tpl' ? 'Keine Vorlage ausgewählt' : 'Keine Aufgabe ausgewählt' }}</b></div></div>
    <button type="button" class="fab cfab tfab" :title="newLabel" :aria-label="newLabel" @click="startNew"><Icon name="plus" /></button>
  </div>
</template>
