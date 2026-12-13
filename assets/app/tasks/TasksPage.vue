<!-- Aufgaben: links die Ansichten (Meine, Vergeben, Erledigt, Team), rechts die Tabelle; eine geöffnete Aufgabe schiebt sich als Leiste von rechts darüber -->
<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { spot } from '../search'
import IconButton from '../components/IconButton.vue'
import { avStyle, pref, state, toast } from '../api'
import { addDays, cal, load as loadCal, member, ymd } from '../cal/store'
import { checkTask, doneTasks, groupTasks, isGiven, isMine, loadTasks, mayCheck, needsMe, seenTask, short, tk, type Task, type TaskGroup } from '../cal/tasks'
import TaskDetail from './TaskDetail.vue'

const route = useRoute()
const router = useRouter()
onMounted(async () => {
  if (!cal.members.length) loadCal()
  await loadTasks()
  fromRoute()
})

// Ansicht: eigene Liste, vergebene, erledigte oder die einer Person
type View = 'mine' | 'given' | 'done' | number
const saved = pref.get('ws.tasks.view')
// Single: Offen, Erledigt (nichts zu vergeben, kein Team)
const view = ref<View>(saved === 'done' ? saved : state.single ? 'mine' : saved && /^\d+$/.test(saved) ? Number(saved) : saved === 'given' ? 'given' : 'mine')
function setView(v: View) { view.value = v; pref.set('ws.tasks.view', String(v)) }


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
}))

const groups = computed<TaskGroup[]>(() => {
  const v = view.value
  let g: TaskGroup[]
  if (v === 'mine') g = groupTasks(mine.value)
  else if (v === 'given') g = groupTasks(given.value, false)
  else if (v === 'done') g = [{ key: 'done', name: 'Erledigt', list: doneTasks(tk.list) }]
  else g = groupTasks(tk.list.filter((t) => t.assignee === v), false)
  return g.filter((x) => x.list.length)
})
const viewName = computed(() => (typeof view.value === 'number' ? member(view.value)?.first ?? '' : { mine: state.single ? 'Offen' : 'Meine', given: 'Vergeben', done: 'Erledigt' }[view.value]))
const empty = computed(() => (view.value === 'done' ? 'Noch nichts erledigt' : view.value === 'given' ? 'Nichts vergeben' : 'Nichts zu tun'))

// Geöffnete Aufgabe oder neue (Entwurf)
const selId = ref<number | null>(null)
const draft = ref(false)
const sel = computed(() => tk.list.find((t) => t.id === selId.value) ?? null)
function select(t: Task) { draft.value = false; selId.value = t.id; seenTask(t); router.replace({ query: { id: t.id } }) }
function startNew() {
  selId.value = null; draft.value = true; router.replace({ query: { neu: '1' } })
}
const newLabel = 'Neue Aufgabe'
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
// Esc schließt die Leiste
function onKey(e: KeyboardEvent) { if (e.key === 'Escape' && (sel.value || draft.value) && !(e.target as HTMLElement)?.closest?.('.menu, .dlg')) close() }
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))

// Gruppen zuklappen
const shut = ref<string[]>([])
const fold = (k: string) => { shut.value = shut.value.includes(k) ? shut.value.filter((x) => x !== k) : [...shut.value, k] }
async function toggle(t: Task) {
  const was = t.done
  const r = await checkTask(t)
  if (r) toast(was ? 'Wieder offen' : 'Erledigt', async () => { await checkTask(r) })
}
const fmtMin = (m: number) => `${Math.floor(m / 60)}:${String(m % 60).padStart(2, '0')}`
/** Status für die Tabelle: neu (wartet auf Antwort), überfällig, in Arbeit (Zeit erfasst), offen, erledigt */
function status(t: Task): { k: string; label: string } {
  if (t.done) return { k: 'ok', label: 'Erledigt' }
  if (needsMe(t) || (t.assignee !== state.me.id && !t.accepted)) return { k: 'new', label: needsMe(t) ? 'Neu' : 'Wartet' }
  if (t.late) return { k: 'late', label: 'Überfällig' }
  if ((t.spent ?? 0) > 0) return { k: 'run', label: 'In Arbeit' }
  return { k: 'open', label: 'Offen' }
}
function dueText(t: Task) {
  if (t.done) return t.doneAt ? short(t.doneAt.slice(0, 10)) : '–'
  if (t.mode === 'open' || !t.due) return '–'
  if (t.due === ymd(new Date())) return 'Heute'
  if (t.due === ymd(addDays(new Date(), 1))) return 'Morgen'
  return short(t.due)
}
/** Person: zuständig, bei neuer Zuteilung von wem */
function people(t: Task) {
  if (state.single) return { list: [], more: 0, label: '' }
  const ids = needsMe(t) ? [t.owner] : [t.assignee]
  const ms = ids.map((id) => member(id)).filter((m): m is NonNullable<typeof m> => !!m)
  const label = (needsMe(t) ? 'Von ' : '') + ms.map((m) => (m.id === state.me.id ? 'dir' : m.first)).join(', ')
  return { list: ms.slice(0, ms.length > 4 ? 3 : 4), more: ms.length > 4 ? ms.length - 3 : 0, label }
}
/** Kurzinfo der Gruppe: Summe der erfassten Zeit */
function gsum(g: TaskGroup) {
  const m = g.list.reduce((a, t) => a + (t.spent ?? 0), 0)
  return m ? fmtMin(m) + ' Std. erfasst' : ''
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
  <div class="content taskpage" :class="{ reading: !!sel || draft }">
    <nav class="side tside2">
      <div class="frow" :class="{ on: view === 'mine' }" @click="setView('mine')"><Icon :name="state.single ? 'tasks' : 'user'" /><span class="n">{{ state.single ? 'Offen' : 'Meine' }}</span><span v-if="counts.mine" class="cnt" :class="{ new: counts.fresh }" :title="counts.fresh ? counts.fresh + ' neu' : ''">{{ counts.mine }}</span></div>
      <div v-if="!state.single" class="frow" :class="{ on: view === 'given' }" @click="setView('given')"><Icon name="send" /><span class="n">Vergeben</span><span v-if="counts.given" class="cnt">{{ counts.given }}</span></div>
      <div class="frow" :class="{ on: view === 'done' }" @click="setView('done')"><Icon name="check" /><span class="n">Erledigt</span></div>
      <template v-if="team.length">
        <div class="fhead"><span class="fh">Team</span></div>
        <div v-for="p in team" :key="p.m.id" class="frow" :class="{ on: view === p.m.id }" @click="setView(p.m.id)">
          <i class="tav" :style="avStyle(p.m)">{{ p.m.name[0] }}</i><span class="n">{{ p.m.name }}</span>
          <span v-if="p.late" class="cnt late">{{ p.late }} überfällig</span><span v-else-if="p.open" class="cnt">{{ p.open }}</span>
        </div>
      </template>
    </nav>

    <div class="tmain">
      <div class="cseg" :class="{ two: state.single }"><span class="vseg">
        <button type="button" :class="{ on: view === 'mine' || typeof view === 'number' }" @click="setView('mine')">{{ state.single ? 'Offen' : 'Meine' }}<i v-if="counts.mine" class="vcount" :class="{ new: counts.fresh }">{{ counts.mine }}</i></button>
        <button v-if="!state.single" type="button" :class="{ on: view === 'given' }" @click="setView('given')">Vergeben<i v-if="counts.given" class="vcount">{{ counts.given }}</i></button>
        <button type="button" :class="{ on: view === 'done' }" @click="setView('done')">Erledigt</button>
      </span></div>

      <div v-if="groups.length" class="ttable">
        <div class="tth"><span></span><span>Aufgabe</span><span>Status</span><span>{{ state.single ? '' : 'Person' }}</span><span>Fällig</span><span>Aufwand</span></div>
        <template v-for="g in groups" :key="g.key">
          <div class="ttg" :class="'g-' + g.key" @click="fold(g.key)">
            <Icon name="chev" :class="{ shut: shut.includes(g.key) }" /><i class="gbar"></i><b>{{ g.name }}</b><small>{{ g.list.length }}</small><span v-if="gsum(g)" class="gsum">{{ gsum(g) }}</span>
          </div>
          <template v-if="!shut.includes(g.key)">
            <div v-for="t in g.list" :key="t.id" class="ttr" :class="{ on: t.id === selId, done: t.done }" @click="select(t)">
              <button type="button" class="cb round" :class="{ on: t.done }" :title="t.done ? 'Wieder öffnen' : 'Erledigt'" :disabled="!mayCheck(t) || needsMe(t)" @click.stop="toggle(t)"><Icon name="check" /></button>
              <div class="tn">
                <span class="tt"><i v-if="t.unseen" class="tnew" :class="t.unseen.k"></i>{{ t.title }}</span>
                <span v-if="t.notes.length" class="tbadge" :title="t.notes.length === 1 ? '1 Notiz' : t.notes.length + ' Notizen'"><Icon name="doc" />{{ t.notes.length }}</span>
              </div>
              <span class="tst" :class="status(t).k"><i></i>{{ status(t).label }}</span>
              <span class="tpp"><span v-if="people(t).list.length" class="nfaces" :title="people(t).label"><i v-for="m in people(t).list" :key="m.id" :style="avStyle(m)">{{ m.name[0] }}</i></span></span>
              <span class="tdue" :class="{ late: t.late && !t.done, tmut: t.mode === 'open' }">{{ dueText(t) }}</span>
              <span class="tsp" :class="{ tmut: t.spent == null }">{{ t.spent == null ? '–' : fmtMin(t.spent) }}</span>
            </div>
          </template>
        </template>
      </div>
      <div v-else-if="tk.loaded" class="empty" style="height:240px"><Icon name="check" /><b>{{ empty }}</b></div>
    </div>

    <aside v-if="sel || draft" class="tdrawer">
      <TaskDetail :key="draft ? 'neu' : String(selId)" :task="draft ? null : sel" :back="viewName" :assignee="typeof view === 'number' ? view : state.me.id" @close="close" @created="created" />
    </aside>
    <button type="button" class="fab cfab tfab" :title="newLabel" :aria-label="newLabel" @click="startNew"><Icon name="plus" /></button>
  </div>
</template>
