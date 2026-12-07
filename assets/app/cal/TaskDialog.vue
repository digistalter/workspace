<!-- Aufgabe anlegen oder bearbeiten: Art (fällig, ohne Datum, Routine), verantwortliche Person, Unteraufgaben mit eigener Person -->
<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import AppDialog from '../components/AppDialog.vue'
import Icon from '../components/Icon.vue'
import { api, avStyle, state, toast } from '../api'
import { addDays, cal, load, member, parse, WD, ymd, type CalEvent } from './store'
import { loadTasks, planTask, tk, type Task } from './tasks'

const src = tk.edit!
const isNew = !!src.isNew
const f = reactive({
  title: src.title ?? '',
  note: src.note ?? '',
  mode: (src.mode ?? 'due') as Task['mode'],
  due: src.due ?? ymd(addDays(new Date(), 1)),
  rhythm: (src.rhythm || 'weekly') as 'daily' | 'weekly' | 'monthly',
  rday: src.rday ?? null as number | null,
  assignee: src.assignee ?? state.me.id,
  items: (src.items ?? []).map((x) => ({ t: x.t, who: x.who, done: x.done })),
  newItem: '',
})
const busy = ref(false)
const error = ref('')
const del = ref(false)
const pick = ref<number | null>(null)
const canEdit = isNew || !!src.canEdit
// Titel, Termin und Zuteilung legt fest, wer vergeben hat
const canSchedule = isNew || !!src.canSchedule

// Urlaub am Fälligkeitstag: Hinweis beim Vergeben
const away = ref<number[]>([])
const involved = computed(() => [...new Set([f.assignee, ...f.items.map((x) => x.who).filter((x): x is number => x != null)])].filter((id) => id !== state.me.id))
watch(() => [f.mode, f.due, involved.value.join(',')], async () => {
  away.value = []
  if (f.mode !== 'due' || !f.due || !involved.value.length) return
  try {
    const r = await api<{ events: CalEvent[] }>('GET', `/api/calendar?from=${f.due}&to=${ymd(addDays(parse(f.due), 1))}`)
    away.value = involved.value.filter((id) => r.events.some((e) => e.kind === 'vac' && e.owner === id))
  } catch { /* ohne Hinweis */ }
}, { immediate: true })
const awayText = computed(() => {
  const names = away.value.map((id) => member(id)?.first ?? '')
  const d = parse(f.due)
  return `${names.length > 1 ? names.slice(0, -1).join(', ') + ' und ' + names.at(-1) + ' sind' : names[0] + ' ist'} am ${d.getDate()}.${d.getMonth() + 1}. im Urlaub.`
})
// Ich zuerst, dann die anderen
const people = computed(() => [...cal.members].sort((a, b) => Number(b.id === state.me.id) - Number(a.id === state.me.id)))
const modes = [
  { k: 'due', name: 'Fällig am', icon: 'flag' },
  { k: 'open', name: 'Ohne Datum', icon: 'inbox' },
  { k: 'routine', name: 'Routine', icon: 'repeat' },
] as const

function addItem() { const t = f.newItem.trim(); if (t) { f.items.push({ t, who: null, done: false }); f.newItem = '' } }
function setWho(i: number, id: number | null) { f.items[i].who = id === f.assignee ? null : id; pick.value = null }

async function save() {
  addItem()
  error.value = ''
  if (!f.title.trim()) { error.value = 'Gib der Aufgabe einen Titel.'; return }
  if (f.mode === 'routine') f.assignee = state.me.id
  const body = { title: f.title, note: f.note, mode: f.mode, due: f.mode === 'due' ? f.due : null, rhythm: f.rhythm, rday: f.mode === 'routine' && f.rhythm !== 'daily' ? f.rday : null, assignee: f.assignee, items: f.items }
  busy.value = true
  try {
    await api(isNew ? 'POST' : 'PATCH', isNew ? '/api/tasks' : `/api/tasks/${src.id}`, body)
    toast(isNew ? (f.assignee === state.me.id ? 'Aufgabe angelegt' : `An ${member(f.assignee)?.first} vergeben`) : 'Gespeichert')
    tk.edit = null
    await loadTasks(); load()
  } catch (e) { error.value = (e as Error).message; busy.value = false }
}
async function remove() {
  await api('DELETE', `/api/tasks/${src.id}`)
  toast('Aufgabe gelöscht'); del.value = false; tk.edit = null
  await loadTasks(); load()
}
const current = computed(() => tk.list.find((t) => t.id === src.id))
</script>

<template>
  <AppDialog :title="isNew ? 'Neue Aufgabe' : 'Aufgabe'" :action="canEdit ? (isNew ? 'Anlegen' : 'Speichern') : undefined" :busy="busy" @close="tk.edit = null" @act="save">
    <div v-if="error" class="err">{{ error }}</div>
    <label class="field"><span>Titel</span><input v-model="f.title" class="inp" maxlength="200" :readonly="!canSchedule" autofocus></label>
    <div class="kinds tmodes">
      <button v-for="m in modes" :key="m.k" type="button" :class="{ on: f.mode === m.k }" :disabled="!canSchedule" @click="f.mode = m.k"><Icon :name="m.icon" /><span>{{ m.name }}</span></button>
    </div>
    <label v-if="f.mode === 'due'" class="field"><span>Erledigt bis</span><input v-model="f.due" class="inp" type="date" :readonly="!canSchedule"><small v-if="away.length" class="help warntxt"><Icon name="sun" />{{ awayText }}</small></label>
    <div v-else-if="f.mode === 'routine'" class="row2">
      <label class="field"><span>Rhythmus</span><select v-model="f.rhythm" class="inp" :disabled="!canSchedule" @change="f.rday = null"><option value="daily">Jeden Arbeitstag</option><option value="weekly">Jede Woche</option><option value="monthly">Jeden Monat</option></select></label>
      <label v-if="f.rhythm === 'weekly'" class="field"><span>Am</span><select v-model="f.rday" class="inp" :disabled="!canSchedule"><option :value="null">Ersten Arbeitstag</option><option v-for="(w, i) in WD" :key="w" :value="i">{{ ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'][i] }}</option></select></label>
      <label v-else-if="f.rhythm === 'monthly'" class="field"><span>Am</span><select v-model="f.rday" class="inp" :disabled="!canSchedule"><option :value="null">Ersten Arbeitstag</option><option v-for="d in 31" :key="d" :value="d">{{ d }}.</option></select></label>
      <div v-else class="field"><span>&nbsp;</span><small class="help" style="margin-top:10px">Steht an jedem deiner Arbeitstage im Kalender</small></div>
    </div>
    <p v-else class="small muted" style="margin:-4px 0 14px">Bleibt in der Liste, bis sie erledigt ist.</p>

    <div class="field"><span>Verantwortlich</span>
      <div class="tpeople">
        <button v-for="m in people" :key="m.id" type="button" :class="{ on: f.assignee === m.id }" :disabled="!canSchedule || f.mode === 'routine' && m.id !== state.me.id" :title="m.name" @click="f.assignee = m.id">
          <i class="av" :style="avStyle(m)">{{ m.name[0] }}</i>{{ m.id === state.me.id ? 'Ich' : m.first }}
        </button>
      </div>
      <small v-if="f.mode === 'routine'" class="help">Routinen sind persönlich.</small>
      <small v-else-if="!canSchedule && current" class="help">Titel, Termin und Zuteilung legt {{ member(current.owner)?.first }} fest.</small>
    </div>

    <div class="field"><span>Unteraufgaben</span>
      <div class="subt">
        <template v-for="(x, i) in f.items" :key="i">
          <div class="titem">
            <span class="cb" :class="{ on: x.done, round: f.mode === 'routine' }"><Icon name="check" /></span>
            <input v-model="x.t" class="tin" :readonly="!canEdit" maxlength="200">
            <button v-if="f.mode !== 'routine'" type="button" class="twho" :title="x.who ? member(x.who)?.name : 'Person zuteilen'" :disabled="!canEdit" @click="pick = pick === i ? null : i">
              <i v-if="x.who" class="av" :style="avStyle(member(x.who))">{{ member(x.who)?.name[0] }}</i><Icon v-else name="user" />
            </button>
            <button v-if="canEdit" type="button" class="ib sm" title="Entfernen" @click="f.items.splice(i, 1); pick = null"><Icon name="x" /></button>
          </div>
          <div v-if="pick === i" class="tpeople tpick">
            <button v-for="m in people" :key="m.id" type="button" :class="{ on: (x.who ?? f.assignee) === m.id }" @click="setWho(i, m.id)"><i class="av" :style="avStyle(m)">{{ m.name[0] }}</i>{{ m.id === state.me.id ? 'Ich' : m.first }}</button>
          </div>
        </template>
        <input v-if="canEdit" v-model="f.newItem" class="inp" placeholder="Unteraufgabe hinzufügen" @keydown.enter.prevent="addItem">
      </div>
    </div>
    <label class="field"><span>Notiz</span><textarea v-model="f.note" class="inp" rows="2" :readonly="!canEdit"></textarea></label>

    <div v-if="!isNew && current" class="group" style="margin:6px 0 0">
      <div v-if="current.mode !== 'routine' && (current.assignee === state.me.id || current.items.some((x) => x.who === state.me.id))" class="prow">
        <Icon name="cal" /><div class="w">Zeit einplanen<small>{{ current.next ? 'Nächster Block ' + current.next.slice(8, 10) + '.' + current.next.slice(5, 7) + '.' + (current.next.length > 10 ? ' um ' + current.next.slice(11) : ' ganztags') : 'Noch kein Arbeitsblock' }}</small></div>
        <button type="button" class="btn" @click="planTask(current)">Einplanen</button>
      </div>
      <div v-if="current.owner !== state.me.id" class="prow"><i class="av lg" :style="avStyle(member(current.owner))">{{ member(current.owner)?.name[0] }}</i><div class="w">Vergeben von {{ member(current.owner)?.first }}</div></div>
      <div v-if="current.canDelete" class="prow"><Icon name="trash" /><div class="w">Aufgabe löschen<small>Mit allen Arbeitsblöcken</small></div><button type="button" class="btn dest" @click="del = true">Löschen …</button></div>
    </div>
  </AppDialog>
  <AppDialog v-if="del" :title="`„${f.title}“ löschen?`" confirm danger action="Löschen" @close="del = false" @act="remove">
    <p style="margin:0">Die Aufgabe und ihre Arbeitsblöcke im Kalender werden gelöscht.</p>
  </AppDialog>
</template>
