<script setup lang="ts">
import { onMounted, ref } from 'vue'
import Icon from '../components/Icon.vue'
import AppDialog from '../components/AppDialog.vue'
import { api, toast } from '../api'

interface S { showDetails: boolean; vacationDays: number | null; carryOver: number; workdays: number[]; workStart: string; workEnd: string; homeofficeDays: number[]; private: number; others: { name: string; color: string; details: boolean }[] }
const s = ref<S | null>(null)
const WD = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'], WDL = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag']
const notify = ref(typeof Notification !== 'undefined' ? Notification.permission : 'denied')
onMounted(async () => { s.value = await api<S>('GET', '/api/settings/calendar') })

async function save(patch: Partial<S>, msg?: string) {
  s.value = await api<S>('PUT', '/api/settings/calendar', patch)
  if (msg) toast(msg)
}
function toggleDay(list: 'workdays' | 'homeofficeDays', i: number) {
  const cur = s.value![list]
  save({ [list]: cur.includes(i) ? cur.filter((x) => x !== i) : [...cur, i] })
}
function saveHours(k: 'workStart' | 'workEnd', e: Event) {
  const v = (e.target as HTMLInputElement).value
  const start = k === 'workStart' ? v : s.value!.workStart, end = k === 'workEnd' ? v : s.value!.workEnd
  if (!v || start >= end) { (e.target as HTMLInputElement).value = s.value![k]; toast('Das Ende muss nach dem Beginn liegen'); return }
  save({ workStart: start, workEnd: end }, 'Gespeichert')
}
async function allow() { if (typeof Notification === 'undefined') return; notify.value = await Notification.requestPermission(); if (notify.value === 'granted') toast('Erinnerungen erscheinen jetzt als Meldung') }
const num = (v: string) => (v.trim() === '' ? null : Number(v.replace(',', '.')))

// Routinen verwalten
interface Routine { id: number; name: string; minutes: number; tasks: string[] }
const routines = ref<Routine[]>([])
const loadRoutines = async () => { routines.value = await api<Routine[]>('GET', '/api/routines') }
onMounted(loadRoutines)
const rt = ref<null | { id?: number; name: string; minutes: number; tasks: string[]; newTask: string; busy: boolean; del?: boolean }>(null)
const durText = (m: number) => (m % 60 === 0 ? (m === 60 ? '1 Stunde' : m / 60 + ' Stunden') : m > 60 ? `${Math.floor(m / 60)} Stunden ${m % 60} Minuten` : m + ' Minuten')
const DURS = [15, 30, 45, 60, 90, 120, 180, 240, 480]
function openRt(r?: Routine) { rt.value = r ? { id: r.id, name: r.name, minutes: r.minutes, tasks: [...r.tasks], newTask: '', busy: false } : { name: '', minutes: 60, tasks: [], newTask: '', busy: false } }
function addRtTask() { const x = rt.value!; if (x.newTask.trim()) { x.tasks.push(x.newTask.trim()); x.newTask = '' } }
async function saveRt() {
  const x = rt.value!; x.busy = true
  addRtTask()
  const body = { name: x.name, minutes: x.minutes, tasks: x.tasks }
  try { if (x.id) await api('PATCH', `/api/routines/${x.id}`, body); else await api('POST', '/api/routines', body); toast(x.id ? 'Gespeichert' : 'Vorlage angelegt'); rt.value = null; loadRoutines() } finally { if (rt.value) rt.value.busy = false }
}
async function delRt() { await api('DELETE', `/api/routines/${rt.value!.id}`); toast('Vorlage gelöscht'); rt.value = null; loadRoutines() }
</script>

<template>
  <h2>Kalender</h2>
  <template v-if="s">
    <div class="gt">Was der Workspace sieht</div>
    <div class="group">
      <div class="prow"><div class="w">Einzelheiten zeigen<small>{{ s.showDetails ? 'Die anderen sehen Titel, Ort und Notiz.' : 'Die anderen sehen nur, wann du belegt bist.' }}</small></div><button type="button" class="sw" :class="{ on: s.showDetails }" @click="save({ showDetails: !s.showDetails }, s.showDetails ? 'Der Workspace sieht nur noch, wann du belegt bist' : 'Der Workspace sieht jetzt Einzelheiten deiner Einträge')"></button></div>
      <div v-if="s.showDetails" class="prow"><div class="w">Private Einträge<small>Andere sehen dort nur „Belegt“.</small></div><span class="pill"><Icon name="lock" /> {{ s.private }} {{ s.private === 1 ? 'privater' : 'private' }}</span></div>
    </div>
    <template v-if="s.others.length">
      <div class="gt">Was du von anderen siehst</div>
      <div class="group"><div v-for="o in s.others" :key="o.name" class="prow"><span class="dot" :style="{ background: o.color }"></span><div class="w">{{ o.name }}<small>{{ o.details ? 'zeigt Einzelheiten' : 'zeigt nur, wann Zeit belegt ist' }}</small></div></div></div>
    </template>
    <div class="gt">Anzeige</div>
    <div class="group">
      <div class="prow"><div class="w">Urlaubstage pro Jahr<small>Leer lassen, um nur zu zählen.</small></div><input class="inp num" :value="s.vacationDays ?? ''" inputmode="numeric" placeholder="–" @change="save({ vacationDays: num(($event.target as HTMLInputElement).value) as any }, 'Gespeichert')"></div>
      <div v-if="s.vacationDays != null" class="prow"><div class="w">Resturlaub aus {{ new Date().getFullYear() - 1 }}</div><input class="inp num" :value="String(s.carryOver).replace('.', ',')" inputmode="decimal" @change="save({ carryOver: (num(($event.target as HTMLInputElement).value) ?? 0) as any }, 'Gespeichert')"></div>
      <div class="prow wrapm"><div class="w">Arbeitstage</div><span class="wdsel"><button v-for="(w, i) in WD" :key="i" type="button" :class="{ on: s.workdays.includes(i) }" :title="WDL[i]" @click="toggleDay('workdays', i)">{{ w }}</button></span></div>
      <div class="prow wrapm"><div class="w">Arbeitszeit</div><span class="whrs"><input type="time" class="inp" :value="s.workStart" step="900" @change="saveHours('workStart', $event)"><span>–</span><input type="time" class="inp" :value="s.workEnd" step="900" @change="saveHours('workEnd', $event)"></span></div>
      <div class="prow wrapm"><div class="w">Homeoffice-Tage</div><span class="wdsel"><button v-for="(w, i) in WD" :key="i" type="button" :class="{ on: s.homeofficeDays.includes(i) }" :disabled="!s.workdays.includes(i)" :title="WDL[i]" @click="toggleDay('homeofficeDays', i)">{{ w }}</button></span></div>
      <div class="prow"><div class="w">Erinnerungen als Meldung<small>Nur solange der Workspace in einem Tab offen ist.</small></div>
        <button v-if="notify === 'granted'" type="button" class="btn" disabled><Icon name="check" /> Erlaubt</button>
        <button v-else type="button" class="btn" :disabled="notify === 'denied'" @click="allow">{{ notify === 'denied' ? 'Im Browser gesperrt' : 'Erlauben' }}</button></div>
    </div>
    <div class="gt">Vorlagen für Arbeitsblöcke</div>
    <div class="group">
      <div v-for="r in routines" :key="r.id" class="prow go" @click="openRt(r)"><Icon name="copy" /><div class="w">{{ r.name }}<small>{{ durText(r.minutes) }}{{ r.tasks.length ? ' · ' + r.tasks.length + (r.tasks.length === 1 ? ' Unteraufgabe' : ' Unteraufgaben') : '' }}</small></div><button type="button" class="btn">Bearbeiten</button><Icon name="next" class="chev" /></div>
      <div v-if="!routines.length" class="empty" style="height:150px"><Icon name="copy" /><b>Keine Vorlagen</b></div>
      <div class="prow"><div class="w"></div><button type="button" class="btn sug" @click="openRt()"><Icon name="plus" /> Vorlage anlegen …</button></div>
    </div>
  </template>
  <AppDialog v-if="rt && !rt.del" :title="rt.id ? 'Vorlage bearbeiten' : 'Neue Vorlage'" :action="rt.id ? 'Speichern' : 'Anlegen'" :busy="rt.busy" :disabled="!rt.name.trim()" @close="rt = null" @act="saveRt">
    <label class="field"><span>Name</span><input v-model="rt.name" class="inp" maxlength="200" /></label>
    <label class="field"><span>Dauer</span><select v-model="rt.minutes" class="inp"><option v-for="m in DURS" :key="m" :value="m">{{ durText(m) }}</option><option v-if="!DURS.includes(rt.minutes)" :value="rt.minutes">{{ durText(rt.minutes) }}</option></select></label>
    <div class="field"><span>Unteraufgaben</span>
      <div class="subt">
        <div v-for="(t, i) in rt.tasks" :key="i" class="titem"><span class="cb"><Icon name="check" /></span><span style="flex:1">{{ t }}</span><button type="button" class="ib sm" title="Entfernen" @click="rt.tasks.splice(i, 1)"><Icon name="x" /></button></div>
        <input v-model="rt.newTask" class="inp" placeholder="Unteraufgabe hinzufügen" @keydown.enter.prevent="addRtTask">
      </div>
    </div>
    <div v-if="rt.id" class="group" style="margin:14px 0 0"><div class="prow"><div class="w">Vorlage löschen<small>Bereits angelegte Arbeitsblöcke bleiben.</small></div><button type="button" class="btn dest" @click="rt.del = true">Löschen …</button></div></div>
  </AppDialog>
  <AppDialog v-if="rt?.del" :title="`„${rt.name}“ löschen?`" confirm danger action="Löschen" @close="rt.del = false" @act="delRt">
    <p style="margin:0">Die Vorlage verschwindet aus der Auswahl. Bereits angelegte Arbeitsblöcke bleiben.</p>
  </AppDialog>
</template>
