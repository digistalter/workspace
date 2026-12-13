<!-- Geöffnete Aufgabe: links Titel, Schritte, Beschreibung und Notizen; rechts Fällig, Zuständig, Eingeplant und Verlauf.
     task = null: neue Aufgabe, angelegt beim ersten Titel. Änderungen werden sofort gespeichert. -->
<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import AppDialog from '../components/AppDialog.vue'
import { api, avStyle, state, toast } from '../api'
import { cal, member, parse, ymd } from '../cal/store'
import { spot } from '../search'
import { checkTask, loadTasks, loadTemplates, mayCheck, putTask, short, tk, type Task, type TaskLog, type Template } from '../cal/tasks'

const props = defineProps<{ task: Task | null; back: string; assignee: number }>()
const emit = defineEmits<{ close: []; created: [id: number] }>()
const router = useRouter()
const t = computed(() => props.task)

// ---- Titel (neu: anlegen beim ersten Enter oder Verlassen des Felds) ----
const title = ref(props.task?.title ?? '')
const titleEl = ref<HTMLTextAreaElement>()
const canSchedule = computed(() => !t.value || t.value.canSchedule)
const canEdit = computed(() => !t.value || t.value.canEdit)
let creating = false
async function saveTitle() {
  const v = title.value.trim()
  if (!t.value) {
    if (!v || creating) return
    creating = true
    try {
      const r = await api<Task>('POST', '/api/tasks', { title: v, mode: 'open', assignee: props.assignee })
      putTask(r); emit('created', r.id)
    } catch (e) { toast((e as Error).message) } finally { creating = false }
    return
  }
  if (!v) { title.value = t.value.title; return }
  if (v !== t.value.title) await patch({ title: v })
}
function fit() { const el = titleEl.value; if (el) { el.style.height = 'auto'; el.style.height = el.scrollHeight + 'px' } }
function fitEl(el: HTMLTextAreaElement) { el.style.height = 'auto'; el.style.height = el.scrollHeight + 'px' }
function fitSteps() { document.querySelectorAll<HTMLTextAreaElement>('.tdet textarea.tsin').forEach(fitEl) }
watch(() => t.value?.items.map((x) => x.t).join('\n'), () => nextTick(fitSteps))
onMounted(() => { nextTick(fit); nextTick(fitSteps); if (!t.value) nextTick(() => titleEl.value?.focus()) })

async function patch(body: Record<string, unknown>) {
  if (!t.value) return
  try { putTask(await api<Task>('PATCH', `/api/tasks/${t.value.id}`, body)) } catch (e) { toast((e as Error).message) }
}

// ---- Schritte ----
const newStep = ref('')
const items = () => t.value!.items.map((x) => ({ id: x.id, t: x.t, who: x.who, min: x.min ?? null }))
// Aufwand: Eingabe als 1:30, 90 (Minuten) oder 1,5 h; nur von der zugewiesenen Person
const fmtMin = (m: number | null | undefined) => (m == null ? '' : `${Math.floor(m / 60)}:${String(m % 60).padStart(2, '0')}`)
function parseMin(v: string): number | null | undefined {
  const s = v.trim().toLowerCase().replace(/\s+/g, '')
  if (!s) return null
  let m = /^(\d{1,3}):([0-5]?\d)$/.exec(s)
  if (m) return Number(m[1]) * 60 + Number(m[2])
  m = /^(\d{1,3}(?:[.,]\d+)?)(h|std\.?|stunden?)$/.exec(s)
  if (m || /^\d+[.,]\d+$/.test(s)) return Math.round(parseFloat((m ? m[1] : s).replace(',', '.')) * 60)
  m = /^(\d{1,4})(m|min\.?|minuten?)?$/.exec(s)
  return m ? Number(m[1]) : undefined
}
const spentLabel = computed(() => (t.value?.spent == null ? 'Keine Angabe' : `${fmtMin(t.value.spent)} Std.`))
const mayLog = computed(() => !!t.value && t.value.assignee === state.me.id)
const mayLogStep = (x: { who: number | null }) => !!t.value && (x.who ?? t.value.assignee) === state.me.id
const minEdit = ref<number | null>(null)
async function editMin(i: number) { minEdit.value = i; await nextTick(); (document.querySelector('.tstep .tmin input') as HTMLInputElement | null)?.select() }
async function setSpent(ev: Event) {
  const el = ev.target as HTMLInputElement; const m = parseMin(el.value)
  if (m === undefined) { toast('Bitte als Stunden:Minuten eingeben, z. B. 1:30'); el.value = fmtMin(t.value?.spent); return }
  el.value = fmtMin(m); if (m !== t.value?.spent) await patch({ spent: m })
}
async function setMin(i: number, ev: Event) {
  const el = ev.target as HTMLInputElement; const m = parseMin(el.value); const list = items()
  if (m === undefined) { toast('Bitte als Stunden:Minuten eingeben, z. B. 1:30'); el.value = fmtMin(list[i].min); return }
  minEdit.value = null; if (m === list[i].min) return
  list[i].min = m; await patch({ items: list })
}
async function addStep() {
  const v = newStep.value.trim()
  if (!v || !t.value) return
  newStep.value = ''
  await patch({ items: [...items(), { t: v, who: null }] })
}
async function renameStep(i: number, ev: Event) {
  const v = (ev.target as HTMLInputElement).value.trim()
  const list = items()
  if (v === list[i].t) return
  if (!v) list.splice(i, 1); else list[i].t = v
  await patch({ items: list })
}
async function removeStep(i: number) { const list = items(); list.splice(i, 1); await patch({ items: list }) }
// ---- Annehmen, Ablehnen (mit Begründung) ----
const mePending = computed(() => !!t.value && t.value.assignee === state.me.id && !t.value.accepted)
const stepPending = (x: { who: number | null; ok: boolean }) => x.who === state.me.id && !x.ok
/** Ablehnen: 'task' oder die Kennung eines Schritts */
const declining = ref<'task' | number | null>(null)
const reason = ref('')
async function accept(step?: number) {
  if (!t.value) return
  try { putTask(await api<Task>('POST', `/api/tasks/${t.value.id}/accept`, step ? { step } : {})); toast('Angenommen') } catch (e) { toast((e as Error).message) }
}
function startDecline(what: 'task' | number) {
  declining.value = what; reason.value = ''
  nextTick(() => document.querySelector<HTMLTextAreaElement>('.tdwhy textarea')?.focus())
}
async function decline() {
  if (!t.value || declining.value == null) return
  if (!reason.value.trim()) { toast('Bitte schreib kurz, warum du ablehnst.'); return }
  try {
    const r = await api<Task & { gone?: boolean }>('POST', `/api/tasks/${t.value.id}/decline`, { reason: reason.value.trim(), ...(declining.value === 'task' ? {} : { step: declining.value }) })
    declining.value = null
    toast('Abgelehnt')
    if (r.gone) { emit('close'); await loadTasks() } else putTask(r)
  } catch (e) { toast((e as Error).message) }
}

// ---- Als Vorlage speichern ----
async function saveTemplate() {
  if (!t.value) return
  menu.value = null
  try { const x = await api<Template>('POST', '/api/templates', { fromTask: t.value.id }); tk.templates.push(x); toast(`Als Vorlage „${x.title}“ gespeichert`) } catch (e) { toast((e as Error).message) }
}
// ---- Neue Aufgabe aus einer Vorlage ----
if (!props.task) loadTemplates()
async function fromTemplate(x: Template) {
  if (creating) return
  creating = true
  try { const r = await api<Task>('POST', `/api/templates/${x.id}/use`, {}); putTask(r); emit('created', r.id) } catch (e) { toast((e as Error).message) } finally { creating = false }
}

async function setWho(i: number, id: number) { const list = items(); list[i].who = id === t.value!.assignee ? null : id; menu.value = null; await patch({ items: list }) }
const doneN = computed(() => t.value?.items.filter((x) => x.done).length ?? 0)
/** Wann ein Schritt eingeplant ist: erster kommender Block, der ihn enthält */
function stepWhen(id: number): string {
  const b = t.value?.blocks.find((x) => x.steps?.includes(id))
  return b ? short(b.start) + (b.allDay ? '' : ' ' + b.start.slice(11)) : ''
}
async function toggleStep(i: number) { if (t.value) await checkTask(t.value, i) }
async function toggleAll() {
  if (!t.value) return
  const was = t.value.done
  const r = await checkTask(t.value, 'all')
  if (r) toast(was ? 'Wieder offen' : 'Erledigt', async () => { await checkTask(r, 'all') })
}

// ---- Beschreibung ----
const desc = ref(props.task?.note ?? '')
const descEl = ref<HTMLTextAreaElement>()
function fitDesc() { const el = descEl.value; if (el) { el.style.height = 'auto'; el.style.height = el.scrollHeight + 'px' } }
onMounted(() => nextTick(fitDesc))
async function saveDesc() { if (t.value && desc.value !== t.value.note) await patch({ note: desc.value }) }

// ---- Notizen ----
interface NoteHit { id: number; title: string; updatedAt: string }
const picking = ref(false)
const nq = ref('')
const allNotes = ref<NoteHit[]>([])
const nqEl = ref<HTMLInputElement>()
async function startPick() {
  picking.value = true; nq.value = ''
  nextTick(() => { nqEl.value?.focus({ preventScroll: true }); nqEl.value?.closest('.npick')?.scrollIntoView({ block: 'nearest', behavior: 'smooth' }) })
  try { allNotes.value = await api<NoteHit[]>('GET', '/api/notes') } catch { allNotes.value = [] }
}
const hits = computed(() => {
  const have = new Set(t.value?.notes.map((n) => n.id))
  const s = nq.value.trim().toLowerCase()
  return allNotes.value.filter((n) => !have.has(n.id) && (!s || (n.title || '').toLowerCase().includes(s))).slice(0, 5)
})
const hi = ref(0)
async function attach(body: { note?: number; title?: string }) {
  if (!t.value) return
  try { putTask(await api<Task>('POST', `/api/tasks/${t.value.id}/notes`, body)); picking.value = false } catch (e) { toast((e as Error).message) }
}
function pickKey(ev: KeyboardEvent) {
  const n = hits.value.length + (nq.value.trim() ? 1 : 0)
  if (ev.key === 'ArrowDown') { hi.value = (hi.value + 1) % Math.max(n, 1); ev.preventDefault() }
  else if (ev.key === 'ArrowUp') { hi.value = (hi.value - 1 + n) % Math.max(n, 1); ev.preventDefault() }
  else if (ev.key === 'Escape') picking.value = false
  else if (ev.key === 'Enter') { ev.preventDefault(); if (hi.value < hits.value.length) attach({ note: hits.value[hi.value].id }); else if (nq.value.trim()) attach({ title: nq.value.trim() }) }
}
async function detach(id: number) { if (t.value) try { putTask(await api<Task>('DELETE', `/api/tasks/${t.value.id}/notes/${id}`)) } catch (e) { toast((e as Error).message) } }
function openNote(id: number) { spot.note = id; router.push('/notizen') }
const dmy = (s: string) => { const d = parse(s); return `${d.getDate()}.${d.getMonth() + 1}.` }

// ---- Fällig, Zuständig ----
const menu = ref<null | 'due' | 'who' | 'more' | number>(null)
function closeMenus() { menu.value = null }
onMounted(() => document.addEventListener('click', closeMenus))
onUnmounted(() => document.removeEventListener('click', closeMenus))
const people = computed(() => [...cal.members].sort((a, b) => Number(b.id === state.me.id) - Number(a.id === state.me.id)))
async function setDue(ev: Event) { const v = (ev.target as HTMLInputElement).value; if (v) { menu.value = null; await patch({ mode: 'due', due: v }) } }
async function setOpen() { menu.value = null; await patch({ mode: 'open' }) }
/** Person am Schritt: eingetragen oder, wenn jemand anderes zuständig ist, die zuständige Person */
const stepWho = (x: { who: number | null }) => x.who ?? (t.value && t.value.assignee !== state.me.id ? t.value.assignee : null)
async function setAssignee(id: number) { menu.value = null; await patch({ assignee: id }) }
const dueLabel = computed(() => (!t.value || t.value.mode === 'open' ? 'Ohne Datum' : short(t.value.due!)))

// ---- Eingeplant ----
function showBlock(start: string) { cal.anchor = parse(start.slice(0, 10)); cal.view = 'week'; router.push('/kalender') }
const blockLabel = (b: Task['blocks'][number]) => `${short(b.start)}${b.allDay ? ' · ganztags' : ' · ' + b.start.slice(11)}`
const blockSteps = (b: Task['blocks'][number]) => (b.steps === null || b.steps.length === t.value?.items.length ? '' : b.steps.map((id) => t.value?.items.find((x) => x.id === id)?.t).filter(Boolean).join(', '))

// ---- Verlauf ----
const who = (id: number | null | undefined) => (id === state.me.id ? 'dich' : member(id ?? 0)?.first ?? 'jemanden')
function logText(e: TaskLog): string {
  switch (e.k) {
    case 'new': return e.to && e.to !== e.by ? `an ${who(e.to)} vergeben` : 'angelegt'
    case 'assign': return `an ${who(e.to)} vergeben`
    case 'accept': return e.t ? `„${e.t}“ angenommen` : 'angenommen'
    case 'decline': return e.t ? `„${e.t}“ abgelehnt` : 'abgelehnt'
    case 'step': return `„${e.t}“ erledigt`
    case 'done': return 'erledigt'
    case 'reopen': return 'wieder geöffnet'
    case 'plan': return 'Zeit eingeplant'
    case 'note': return 'Notiz angehängt'
  }
}
const cap = (x: string) => x.charAt(0).toUpperCase() + x.slice(1)
function logWhen(at: string): string {
  const d = new Date(at), today = ymd(new Date()), day = ymd(d)
  const y = new Date(); y.setDate(y.getDate() - 1)
  return day === today ? 'heute' : day === ymd(y) ? 'gestern' : `${d.getDate()}.${d.getMonth() + 1}.`
}

// ---- Löschen ----
const del = ref(false)
async function remove() {
  if (!t.value) return
  await api('DELETE', `/api/tasks/${t.value.id}`)
  toast('Aufgabe gelöscht'); del.value = false
  emit('close'); await loadTasks()
}
</script>

<template>
  <div class="cdetail tdet">
    <div class="rtool"><IconButton class="cback" icon="back" title="Zurück" @click="emit('close')" /><span class="rtt">{{ back }}</span><span style="flex:1"></span><IconButton class="cclose" icon="x" title="Schließen (Esc)" @click="emit('close')" /></div>
    <div class="tdgrid">
      <div class="tdtitle">
        <button type="button" class="cb" :class="{ on: t?.done }" :disabled="!t || !mayCheck(t, 'all') || mePending" :title="t?.done ? 'Wieder öffnen' : 'Erledigt'" @click="toggleAll"><Icon name="check" /></button>
        <textarea ref="titleEl" v-model="title" class="tdt" rows="1" maxlength="200" placeholder="Titel" :readonly="!canSchedule" @input="fit" @keydown.enter.prevent="($event.target as HTMLTextAreaElement).blur()" @blur="saveTitle"></textarea>
        <span v-if="t" class="tdmore" @click.stop>
          <IconButton icon="dots" title="Mehr" @click="menu = menu === 'more' ? null : 'more'" />
          <div v-if="menu === 'more'" class="menu" style="right:0;top:38px;min-width:200px">
            <button type="button" @click="saveTemplate"><Icon name="copy" /> Als Vorlage speichern</button>
            <button type="button" :disabled="!t.canDelete" class="danger" @click="menu = null; del = true"><Icon name="trash" /> Löschen …</button>
          </div>
        </span>
      </div>

      <aside class="tdprops">
        <div class="pg">
          <div class="pl">Fällig</div>
          <span class="pvw" @click.stop>
            <button type="button" class="pv" :class="{ muted: !t || t.mode === 'open', late: t?.late }" :disabled="!t || !canSchedule" @click="menu = menu === 'due' ? null : 'due'"><Icon name="flag" />{{ dueLabel }}</button>
            <div v-if="menu === 'due'" class="menu tdmenu">
              <div class="tdd"><input class="inp" type="date" :value="t?.due ?? ''" @change="setDue"></div>
              <button type="button" @click="setOpen"><Icon name="inbox" /> Ohne Datum</button>
            </div>
          </span>
        </div>
        <div v-if="!state.single" class="pg">
          <div class="pl">Zuständig</div>
          <span class="pvw" @click.stop>
            <button type="button" class="pv" :disabled="!t || !canSchedule" @click="menu = menu === 'who' ? null : 'who'"><i class="tav" :style="avStyle(member(t?.assignee ?? assignee))">{{ member(t?.assignee ?? assignee)?.name[0] }}</i>{{ (t?.assignee ?? assignee) === state.me.id ? member(state.me.id)?.first + ' (du)' : member(t?.assignee ?? assignee)?.first }}</button>
            <div v-if="menu === 'who'" class="menu tdmenu">
              <button v-for="m in people" :key="m.id" type="button" :class="{ on: m.id === t?.assignee }" @click="setAssignee(m.id)"><i class="tav" :style="avStyle(m)">{{ m.name[0] }}</i>{{ m.id === state.me.id ? m.first + ' (du)' : m.name }}</button>
            </div>
          </span>
        </div>
        <div v-if="t && t.owner !== state.me.id" class="pg">
          <div class="pl">Von</div>
          <div class="pv ro"><i class="tav" :style="avStyle(member(t.owner))">{{ member(t.owner)?.name[0] }}</i>{{ member(t.owner)?.first }}</div>
        </div>
        <div v-if="t" class="pg">
          <div class="pl">Aufwand</div>
          <label v-if="!t.items.length && mayLog" class="pv pmin"><Icon name="clock" /><input :value="fmtMin(t.spent)" placeholder="0:00" inputmode="numeric" aria-label="Aufwand in Stunden und Minuten" @keydown.enter.prevent="($event.target as HTMLInputElement).blur()" @change="setSpent"><span>Std.</span></label>
          <div v-else class="pv ro"><Icon name="clock" />{{ spentLabel }}<small v-if="t.items.length && t.spent != null" class="pvs">aus den Schritten</small></div>
        </div>
        <div v-if="t && t.blocks.length" class="pg">
          <div class="pl">Eingeplant</div>
          <div class="pblocks">
            <button v-for="b in t.blocks" :key="b.id" type="button" class="blkc" @click="showBlock(b.start)"><span class="bl"></span><span class="w"><b>{{ blockLabel(b) }}<template v-if="!b.mine"> · {{ member(b.who)?.first }}</template></b><small v-if="blockSteps(b)">{{ blockSteps(b) }}</small></span></button>
          </div>
        </div>
      </aside>

      <div class="tdbody">
        <div v-if="mePending" class="tdask">
          <div class="w"><b>{{ member(t!.owner)?.first }} hat dir die Aufgabe zugeteilt.</b><small>Erst nach dem Annehmen kannst du sie in Arbeitsblöcken einplanen.</small></div>
          <template v-if="declining !== 'task'">
            <button type="button" class="btn" @click="startDecline('task')">Ablehnen …</button>
            <button type="button" class="btn pri" @click="accept()">Annehmen</button>
          </template>
          <div v-else class="tdwhy">
            <textarea v-model="reason" class="inp" rows="2" maxlength="500" placeholder="Warum lehnst du ab?"></textarea>
            <span class="acts"><button type="button" class="btn" @click="declining = null">Abbrechen</button><button type="button" class="btn dest" @click="decline">Ablehnen</button></span>
          </div>
        </div>
        <div v-if="!t && tk.templates.length" class="tdtpl"><span>Aus Vorlage:</span><button v-for="x in tk.templates" :key="x.id" type="button" class="chip" @click="fromTemplate(x)"><Icon name="copy" />{{ x.title }}</button></div>

        <div class="sect">Schritte <span v-if="t?.items.length" class="r">{{ doneN }}/{{ t.items.length }}</span></div>
        <div v-if="t?.items.length" class="tdbar"><i :style="{ width: Math.round((doneN / t.items.length) * 100) + '%' }"></i></div>
        <template v-if="t">
          <template v-for="(x, i) in t.items" :key="x.id">
          <div class="tstep" :class="{ done: x.done, ask: stepPending(x) }">
            <button type="button" class="cb" :class="{ on: x.done }" :disabled="!mayCheck(t, i) || stepPending(x)" @click="toggleStep(i)"><Icon name="check" /></button>
            <textarea v-if="canEdit" class="tsin" rows="1" :value="x.t" maxlength="200" @keydown.enter.prevent="($event.target as HTMLTextAreaElement).blur()" @input="fitEl($event.target as HTMLTextAreaElement)" @change="renameStep(i, $event)"></textarea>
            <span v-else class="tsin">{{ x.t }}</span>
            <span v-if="!x.done && stepWhen(x.id)" class="swhen"><Icon name="cal" />{{ stepWhen(x.id) }}</span>
            <span v-if="stepPending(x)" class="sask">
              <button type="button" class="btn sm" @click="startDecline(x.id)">Ablehnen …</button>
              <button type="button" class="btn sm pri" @click="accept(x.id)">Annehmen</button>
            </span>
            <template v-else-if="x.min != null || mayLogStep(x)">
              <span v-if="minEdit === i" class="tmin on"><Icon name="clock" /><input :value="fmtMin(x.min)" placeholder="0:00" inputmode="numeric" aria-label="Aufwand in Stunden und Minuten" @keydown.enter.prevent="($event.target as HTMLInputElement).blur()" @keydown.esc="minEdit = null" @blur="setMin(i, $event)"></span>
              <button v-else type="button" class="tmin" :class="{ set: x.min != null }" :disabled="!mayLogStep(x)" :title="x.min != null ? 'Aufwand' : 'Aufwand eintragen'" @click="editMin(i)"><Icon name="clock" /><span v-if="x.min != null">{{ fmtMin(x.min) }}</span></button>
            </template>
            <span v-if="!state.single" class="pvw" @click.stop>
              <button type="button" class="twho2" :class="{ set: !!stepWho(x) }" :disabled="!canEdit" :title="stepWho(x) ? member(stepWho(x)!)?.first : 'Person'" @click="menu = menu === i ? null : i">
                <i v-if="stepWho(x)" class="tav" :style="avStyle(member(stepWho(x)!))">{{ member(stepWho(x)!)?.name[0] }}</i><Icon v-else name="user" />
              </button>
              <div v-if="menu === i" class="menu tdmenu" style="right:0;left:auto">
                <button v-for="m in people" :key="m.id" type="button" :class="{ on: (x.who ?? t.assignee) === m.id }" @click="setWho(i, m.id)"><i class="tav" :style="avStyle(m)">{{ m.name[0] }}</i>{{ m.id === state.me.id ? m.first + ' (du)' : m.name }}</button>
              </div>
            </span>
            <button v-if="canEdit" type="button" class="tsx" title="Entfernen" @click="removeStep(i)"><Icon name="x" /></button>
          </div>
          <div v-if="declining === x.id" class="tdwhy step">
            <textarea v-model="reason" class="inp" rows="2" maxlength="500" placeholder="Warum lehnst du den Schritt ab?"></textarea>
            <span class="acts"><button type="button" class="btn" @click="declining = null">Abbrechen</button><button type="button" class="btn dest" @click="decline">Ablehnen</button></span>
          </div>
          </template>
        </template>
        <div v-if="canEdit" class="tstep add" :class="{ off: !t }"><Icon name="plus" /><input v-model="newStep" class="tsin" placeholder="Schritt hinzufügen" :disabled="!t" @keydown.enter="addStep" @blur="addStep"></div>

        <div class="sect">Beschreibung</div>
        <textarea ref="descEl" v-model="desc" class="tdesc" rows="1" :placeholder="canEdit && t ? 'Text hinzufügen' : ''" :readonly="!canEdit || !t" @input="fitDesc" @blur="saveDesc"></textarea>

        <template v-if="t">
          <div class="sect">Notizen <span v-if="t.notes.length" class="r">{{ t.notes.length }}</span></div>
          <div v-for="n in t.notes" :key="n.id" class="lnote" :class="{ priv: !n.visible }" @click="n.visible && openNote(n.id)">
            <span class="nic"><Icon :name="n.visible ? 'note' : 'lock'" /></span>
            <span class="w"><b>{{ n.visible ? n.title || 'Ohne Titel' : 'Private Notiz' }}</b><small v-if="n.updatedAt">{{ dmy(n.updatedAt) }}</small></span>
            <button v-if="canEdit" type="button" class="tsx" title="Lösen" @click.stop="detach(n.id)"><Icon name="x" /></button>
          </div>
          <div v-if="picking" class="npick">
            <div class="ps"><Icon name="search" /><input ref="nqEl" v-model="nq" placeholder="Notiz suchen" @input="hi = 0" @keydown="pickKey" @blur="nq.trim() || hits.length ? null : (picking = false)"></div>
            <button v-for="(n, k) in hits" :key="n.id" type="button" class="po" :class="{ on: k === hi }" @mousedown.prevent="attach({ note: n.id })" @mouseenter="hi = k"><span class="nic"><Icon name="note" /></span><span class="n">{{ n.title || 'Ohne Titel' }}</span><small>{{ dmy(n.updatedAt.slice(0, 10)) }}</small></button>
            <button v-if="nq.trim()" type="button" class="po pnew" :class="{ on: hi === hits.length }" @mousedown.prevent="attach({ title: nq.trim() })" @mouseenter="hi = hits.length"><Icon name="plus" /><span class="n">„{{ nq.trim() }}“ als neue Notiz</span></button>
          </div>
          <button v-else-if="canEdit" type="button" class="addl" @click="startPick"><Icon name="link" />Notiz anhängen</button>
        </template>
      </div>

      <div v-if="t && t.log.length" class="tdlog">
        <div class="pl">Verlauf</div>
        <p v-for="(e, k) in t.log.slice(0, 8)" :key="k"><i v-if="!state.single" class="tav" :style="avStyle(member(e.by ?? 0))">{{ member(e.by ?? 0)?.name[0] }}</i><span>{{ state.single ? cap(logText(e)) : logText(e) }} · {{ logWhen(e.at) }}<q v-if="e.r">{{ e.r }}</q></span></p>
      </div>
    </div>
  </div>
  <AppDialog v-if="del && t" :title="`„${t.title}“ löschen?`" confirm danger action="Löschen" @close="del = false" @act="remove">
    <p style="margin:0">Die Aufgabe verschwindet auch aus den Arbeitsblöcken im Kalender. Die Blöcke selbst bleiben.</p>
  </AppDialog>
</template>
