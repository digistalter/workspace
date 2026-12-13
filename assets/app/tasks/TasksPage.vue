<!-- Aufgaben: links die Ansichten (Meine, Vergeben, Vorlagen, Erledigt, Team), rechts die Tabelle; eine geöffnete Aufgabe oder Vorlage schiebt sich als Leiste von rechts darüber -->
<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { spot } from '../search'
import IconButton from '../components/IconButton.vue'
import { avStyle, pref, state, toast } from '../api'
import { addDays, cal, load as loadCal, member, ymd } from '../cal/store'
import { checkTask, doneTasks, groupTasks, isGiven, isMine, loadTasks, loadTemplates, mayCheck, needsMe, seenTask, short, tk, type Task, type TaskGroup, type Template } from '../cal/tasks'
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
// Esc schließt die Leiste
function closeAll() { if (selTpl.value || tplDraft.value) closeTpl(); else close() }
function onKey(e: KeyboardEvent) { if (e.key === 'Escape' && (sel.value || draft.value || selTpl.value || tplDraft.value) && !(e.target as HTMLElement)?.closest?.('.menu, .dlg')) closeAll() }
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))

// Gruppen zu- und Schritte aufklappen
const shut = ref<string[]>([])
const open = ref<number[]>([])
const fold = (k: string) => { shut.value = shut.value.includes(k) ? shut.value.filter((x) => x !== k) : [...shut.value, k] }
const expand = (id: number) => { open.value = open.value.includes(id) ? open.value.filter((x) => x !== id) : [...open.value, id] }

const doneN = (t: Task) => t.items.filter((x) => x.done).length
async function toggle(t: Task) {
  const was = t.done
  const r = await checkTask(t, 'all')
  if (r) toast(was ? 'Wieder offen' : 'Erledigt', async () => { await checkTask(r, 'all') })
}
const fmtMin = (m: number) => `${Math.floor(m / 60)}:${String(m % 60).padStart(2, '0')}`
/** Status für die Tabelle: neu (wartet auf Antwort), überfällig, in Arbeit (schon Schritte erledigt oder Zeit erfasst), offen, erledigt */
function status(t: Task): { k: string; label: string } {
  if (t.done) return { k: 'ok', label: 'Erledigt' }
  if (needsMe(t) || (t.assignee !== state.me.id && !t.accepted)) return { k: 'new', label: needsMe(t) ? 'Neu' : 'Wartet' }
  if (t.late) return { k: 'late', label: 'Überfällig' }
  if (doneN(t) > 0 || (t.spent ?? 0) > 0) return { k: 'run', label: 'In Arbeit' }
  return { k: 'open', label: 'Offen' }
}
function dueText(t: Task) {
  if (t.done) return t.doneAt ? short(t.doneAt.slice(0, 10)) : '–'
  if (t.mode === 'open' || !t.due) return '–'
  if (t.due === ymd(new Date())) return 'Heute'
  if (t.due === ymd(addDays(new Date(), 1))) return 'Morgen'
  return short(t.due)
}
/** Personen: zuständig und an Schritten beteiligt, bei neuer Zuteilung von wem */
function people(t: Task) {
  if (state.single) return { list: [], more: 0, label: '' }
  const ids = needsMe(t) ? [t.owner] : [...new Set([t.assignee, ...t.items.map((x) => x.who).filter((x): x is number => x != null)])]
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

    <div class="tmain">
      <div class="cseg" :class="{ four: !state.single }"><span class="vseg">
        <button type="button" :class="{ on: view === 'mine' || typeof view === 'number' }" @click="setView('mine')">{{ state.single ? 'Offen' : 'Meine' }}<i v-if="counts.mine" class="vcount" :class="{ new: counts.fresh }">{{ counts.mine }}</i></button>
        <button v-if="!state.single" type="button" :class="{ on: view === 'given' }" @click="setView('given')">Vergeben<i v-if="counts.given" class="vcount">{{ counts.given }}</i></button>
        <button type="button" :class="{ on: view === 'tpl' }" @click="setView('tpl')">Vorlagen</button>
        <button type="button" :class="{ on: view === 'done' }" @click="setView('done')">Erledigt</button>
      </span></div>

      <div v-if="view === 'tpl'" class="ttable tpls">
        <div v-if="tk.templates.length" class="tth"><span></span><span>Vorlage</span><span>Schritte</span></div>
        <div v-for="x in tk.templates" :key="x.id" class="ttr" :class="{ on: selTpl?.id === x.id }" @click="openTpl(x)">
          <span class="tplic"><Icon name="copy" /></span>
          <div class="tn"><span class="tt">{{ x.title }}</span></div>
          <span class="tmut">{{ x.items.length || '–' }}</span>
        </div>
        <div v-if="!tk.templates.length" class="empty" style="height:240px"><Icon name="copy" /><b>Keine Vorlagen</b><span>Für Abläufe, die immer wieder gleich sind. Jede Aufgabe lässt sich über „Mehr“ als Vorlage speichern.</span></div>
      </div>

      <div v-else-if="groups.length" class="ttable">
        <div class="tth"><span></span><span>Aufgabe</span><span>Status</span><span>{{ state.single ? '' : 'Personen' }}</span><span>Fällig</span><span>Aufwand</span></div>
        <template v-for="g in groups" :key="g.key">
          <div class="ttg" :class="'g-' + g.key" @click="fold(g.key)">
            <Icon name="chev" :class="{ shut: shut.includes(g.key) }" /><i class="gbar"></i><b>{{ g.name }}</b><small>{{ g.list.length }}</small><span v-if="gsum(g)" class="gsum">{{ gsum(g) }}</span>
          </div>
          <template v-if="!shut.includes(g.key)">
            <template v-for="t in g.list" :key="t.id">
              <div class="ttr" :class="{ on: t.id === selId, done: t.done }" @click="select(t)">
                <button type="button" class="cb round" :class="{ on: t.done }" :title="t.done ? 'Wieder öffnen' : 'Erledigt'" :disabled="!mayCheck(t, 'all') || needsMe(t)" @click.stop="toggle(t)"><Icon name="check" /></button>
                <div class="tn">
                  <span v-if="!t.items.length" class="tx"></span>
                  <button v-else type="button" class="tx" :class="{ open: open.includes(t.id) }" :title="open.includes(t.id) ? 'Schritte ausblenden' : 'Schritte zeigen'" @click.stop="expand(t.id)"><Icon name="chev" /></button>
                  <span class="tt"><i v-if="t.unseen" class="tnew" :class="t.unseen.k"></i>{{ t.title }}</span>
                  <span v-if="t.items.length" class="tbadge" :title="doneN(t) + ' von ' + t.items.length + ' Schritten erledigt'"><Icon name="check" />{{ doneN(t) }}/{{ t.items.length }}</span>
                  <span v-if="t.notes.length" class="tbadge" :title="t.notes.length === 1 ? '1 Notiz' : t.notes.length + ' Notizen'"><Icon name="doc" />{{ t.notes.length }}</span>
                </div>
                <span class="tst" :class="status(t).k"><i></i>{{ status(t).label }}</span>
                <span class="tpp"><span v-if="people(t).list.length" class="nfaces" :title="people(t).label"><i v-for="m in people(t).list" :key="m.id" :style="avStyle(m)">{{ m.name[0] }}</i><i v-if="people(t).more" class="more">+{{ people(t).more }}</i></span></span>
                <span class="tdue" :class="{ late: t.late && !t.done, tmut: t.mode === 'open' }">{{ dueText(t) }}</span>
                <span class="tsp" :class="{ tmut: t.spent == null }">{{ t.spent == null ? '–' : fmtMin(t.spent) }}</span>
              </div>
              <template v-if="open.includes(t.id)">
                <div v-for="(x, i) in t.items" :key="t.id + '-' + x.id" class="ttr sub" :class="{ done: x.done }" @click="select(t)">
                  <span></span>
                  <div class="tn">
                    <button type="button" class="cb" :class="{ on: x.done }" :title="x.done ? 'Wieder öffnen' : 'Erledigt'" :disabled="!mayCheck(t, i) || !x.ok" @click.stop="checkTask(t, i)"><Icon name="check" /></button>
                    <span class="tt">{{ x.t }}</span>
                  </div>
                  <span class="tst" :class="x.done ? 'ok' : !x.ok ? 'new' : 'open'"><i></i>{{ x.done ? 'Erledigt' : !x.ok ? 'Neu' : 'Offen' }}</span>
                  <span class="tpp"><span v-if="x.who != null && member(x.who)" class="nfaces" :title="member(x.who)!.first"><i :style="avStyle(member(x.who)!)">{{ member(x.who)!.name[0] }}</i></span></span>
                  <span></span>
                  <span class="tsp tmut">{{ x.min == null ? '' : fmtMin(x.min) }}</span>
                </div>
              </template>
            </template>
          </template>
        </template>
      </div>
      <div v-else-if="tk.loaded" class="empty" style="height:240px"><Icon name="check" /><b>{{ empty }}</b></div>
    </div>

    <aside v-if="selTpl || tplDraft || sel || draft" class="tdrawer">
      <TemplateDetail v-if="selTpl || tplDraft" :key="tplDraft ? 'neu' : 'v' + selTpl?.id" :tpl="tplDraft ? null : selTpl" @close="closeTpl" @created="tplCreated" @used="tplUsed" />
      <TaskDetail v-else :key="draft ? 'neu' : String(selId)" :task="draft ? null : sel" :back="viewName" :assignee="typeof view === 'number' ? view : state.me.id" @close="close" @created="created" />
    </aside>
    <button type="button" class="fab cfab tfab" :title="newLabel" :aria-label="newLabel" @click="startNew"><Icon name="plus" /></button>
  </div>
</template>
