<!-- Aufgaben: links die Ansichten (Meine, Vergeben, Routinen, Erledigt, Team), in der Mitte die Liste, rechts die geöffnete Aufgabe -->
<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { spot } from '../search'
import IconButton from '../components/IconButton.vue'
import { avStyle, pref, state, toast } from '../api'
import { cal, load as loadCal, member } from '../cal/store'
import { checkTask, doneTasks, groupTasks, isGiven, isMine, loadTasks, mayCheck, seenTask, tk, when, type Task, type TaskGroup } from '../cal/tasks'
import TaskDetail from './TaskDetail.vue'

const route = useRoute()
const router = useRouter()
onMounted(async () => {
  if (!cal.members.length) loadCal()
  await loadTasks()
  fromRoute()
})

// Ansicht: eigene Liste, vergebene, Routinen, erledigte oder die einer Person
type View = 'mine' | 'given' | 'routine' | 'done' | number
const saved = pref.get('ws.tasks.view')
// Single: Offen, Routinen, Erledigt (nichts zu vergeben, kein Team)
const view = ref<View>(state.single ? (saved === 'routine' || saved === 'done' ? saved : 'mine') : saved && /^\d+$/.test(saved) ? Number(saved) : ((saved as View) || 'mine'))
function setView(v: View) { view.value = v; pref.set('ws.tasks.view', String(v)) }


const mine = computed(() => tk.list.filter(isMine))
const given = computed(() => tk.list.filter(isGiven))
const team = computed(() => cal.members.filter((m) => m.id !== state.me.id).map((m) => {
  const open = tk.list.filter((t) => t.assignee === m.id && !t.done && t.mode !== 'routine')
  return { m, open: open.length, late: open.filter((t) => t.late).length }
}))
const counts = computed(() => ({
  mine: mine.value.filter((t) => !t.done && t.mode !== 'routine').length,
  given: given.value.filter((t) => !t.done).length,
  routine: mine.value.filter((t) => t.mode === 'routine').length,
}))

const groups = computed<TaskGroup[]>(() => {
  const v = view.value
  let g: TaskGroup[]
  if (v === 'mine') g = groupTasks(mine.value)
  else if (v === 'given') g = groupTasks(given.value, false)
  else if (v === 'routine') g = [{ key: 'routine', name: 'Routinen', list: mine.value.filter((t) => t.mode === 'routine') }]
  else if (v === 'done') g = [{ key: 'done', name: 'Erledigt', list: doneTasks(tk.list) }]
  else g = groupTasks(tk.list.filter((t) => t.assignee === v && t.mode !== 'routine'))
  return g.filter((x) => x.list.length)
})
const viewName = computed(() => (typeof view.value === 'number' ? member(view.value)?.first ?? '' : { mine: state.single ? 'Offen' : 'Meine', given: 'Vergeben', routine: 'Routinen', done: 'Erledigt' }[view.value]))
const empty = computed(() => (view.value === 'done' ? 'Noch nichts erledigt' : view.value === 'given' ? 'Nichts vergeben' : view.value === 'routine' ? 'Keine Routinen' : 'Nichts zu tun'))

// Geöffnete Aufgabe oder neue (Entwurf)
const selId = ref<number | null>(null)
const draft = ref(false)
const sel = computed(() => tk.list.find((t) => t.id === selId.value) ?? null)
function select(t: Task) { draft.value = false; selId.value = t.id; seenTask(t); router.replace({ query: { id: t.id } }) }
function startNew() { selId.value = null; draft.value = true; router.replace({ query: { neu: '1' } }) }
function close() { selId.value = null; draft.value = false; router.replace({ query: {} }) }
function created(id: number) { draft.value = false; selId.value = id; router.replace({ query: { id } }) }
function fromRoute() {
  if (route.query.neu) { startNew(); return }
  const id = Number(route.query.id)
  const t = tk.list.find((x) => x.id === id)
  if (!t) return
  // Ansicht passend wählen, damit die Aufgabe in der Liste steht
  if (!isMine(t) && isGiven(t) && view.value === 'mine') setView('given')
  if (t.done && t.mode !== 'routine') setView('done')
  select(t)
}
watch(() => route.query, () => { if (tk.loaded && (route.query.neu || (route.query.id && Number(route.query.id) !== selId.value))) fromRoute() })

const doneN = (t: Task) => t.items.filter((x) => x.done).length
const showAssignee = (t: Task) => !state.single && view.value === 'given' || view.value === 'done' || (t.assignee !== state.me.id && typeof view.value !== 'number')
const unplanned = (t: Task) => view.value === 'mine' && !t.done && t.mode !== 'routine' && !t.planned && t.assignee === state.me.id
async function toggle(t: Task) {
  const was = t.done
  const r = await checkTask(t, 'all')
  if (r && t.mode !== 'routine') toast(was ? 'Wieder offen' : 'Erledigt', async () => { await checkTask(r, 'all') })
}
const sub = (t: Task) => {
  if (t.stale && t.mode === 'open') return `seit ${t.stale} Wochen offen`
  return when(t) + (t.mode === 'due' && t.planned ? ' · eingeplant' : '')
}
</script>

<template>
  <div class="hb thb">
    <button type="button" class="btn sug cnew" title="Neue Aufgabe" @click="startNew"><Icon name="plus" /><span class="lbl"> Neue Aufgabe</span></button>
    <span class="t hlabel">Aufgaben</span>
    <span class="spacer"></span>
    <IconButton icon="search" title="Suchen (Strg+K)" @click="spot.open = true" />
    <slot name="user" />
  </div>
  <div class="content taskpage" :class="{ reading: !!sel || draft }">
    <nav class="side tside2">
      <div class="frow" :class="{ on: view === 'mine' }" @click="setView('mine')"><Icon :name="state.single ? 'tasks' : 'user'" /><span class="n">{{ state.single ? 'Offen' : 'Meine' }}</span><span v-if="counts.mine" class="cnt">{{ counts.mine }}</span></div>
      <div v-if="!state.single" class="frow" :class="{ on: view === 'given' }" @click="setView('given')"><Icon name="send" /><span class="n">Vergeben</span><span v-if="counts.given" class="cnt">{{ counts.given }}</span></div>
      <div class="frow" :class="{ on: view === 'routine' }" @click="setView('routine')"><Icon name="repeat" /><span class="n">Routinen</span><span v-if="counts.routine" class="cnt">{{ counts.routine }}</span></div>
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
      <div class="cseg"><span class="vseg">
        <button type="button" :class="{ on: view === 'mine' || typeof view === 'number' || (view === 'routine' && !state.single) }" @click="setView('mine')">{{ state.single ? 'Offen' : 'Meine' }}<i v-if="counts.mine" class="vcount">{{ counts.mine }}</i></button>
        <button v-if="state.single" type="button" :class="{ on: view === 'routine' }" @click="setView('routine')">Routinen<i v-if="counts.routine" class="vcount">{{ counts.routine }}</i></button>
        <button v-else type="button" :class="{ on: view === 'given' }" @click="setView('given')">Vergeben<i v-if="counts.given" class="vcount">{{ counts.given }}</i></button>
        <button type="button" :class="{ on: view === 'done' }" @click="setView('done')">Erledigt</button>
      </span></div>
      <template v-for="g in groups" :key="g.key">
        <div class="ngh tgh2" :class="'g-' + g.key"><Icon v-if="g.key === 'routine'" name="repeat" />{{ g.name }} <small>{{ g.list.length }}</small></div>
        <div class="ngroup">
          <div v-for="t in g.list" :key="t.id" class="trw" :class="{ on: t.id === selId, done: t.done }" @click="select(t)">
            <button type="button" class="cb" :class="{ on: t.done, round: t.mode === 'routine' }" :title="t.done ? 'Wieder öffnen' : 'Erledigt'" :disabled="!mayCheck(t, 'all')" @click.stop="toggle(t)"><Icon name="check" /></button>
            <div class="w">
              <b><i v-if="t.unseen" class="tnew" :class="t.unseen.k"></i>{{ t.title }}</b>
              <small :class="{ latetxt: t.late }">{{ sub(t) }}<span v-if="unplanned(t)" class="unpl"> · nicht eingeplant</span></small>
            </div>
            <span v-if="unplanned(t)" class="ttag warn">nicht eingeplant</span>
            <i v-if="showAssignee(t)" class="tav" :style="avStyle(member(t.assignee))" :title="member(t.assignee)?.first">{{ member(t.assignee)?.name[0] }}</i>
            <em v-if="t.items.length" class="tcount">{{ doneN(t) }}/{{ t.items.length }}</em>
          </div>
        </div>
      </template>
      <div v-if="tk.loaded && !groups.length" class="empty" style="height:220px"><Icon name="check" /><b>{{ empty }}</b></div>
    </div>

    <TaskDetail v-if="sel || draft" :key="draft ? 'neu' : String(selId)" :task="draft ? null : sel" :back="viewName" :assignee="typeof view === 'number' ? view : state.me.id" @close="close" @created="created" />
    <div v-else class="tdidle"><div class="empty"><Icon name="tasks" /><b>Keine Aufgabe ausgewählt</b></div></div>
    <button type="button" class="fab cfab tfab" title="Neue Aufgabe" aria-label="Neue Aufgabe" @click="startNew"><Icon name="plus" /></button>
  </div>
</template>
