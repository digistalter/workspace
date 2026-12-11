<script setup lang="ts">
import { onMounted, ref } from 'vue'
import Icon from '../components/Icon.vue'
import { api, state, toast } from '../api'

interface S { showDetails: boolean; vacationDays: number | null; vacYear: number; vacLast: number; homeLast: number; homeLastFull: boolean; workdays: number[]; workStart: string; workEnd: string; homeofficeDays: number[]; private: number; homeYear: number; others: { name: string; color: string; details: boolean }[] }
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
const Y = new Date().getFullYear()
const dez = (n: number) => String(Math.round(n * 10) / 10).replace('.', ',')
const days = (n: number) => `${dez(n)} ${n === 1 ? 'Tag' : 'Tage'}`
const num = (v: string) => (v.trim() === '' ? null : Number(v.replace(',', '.')))

</script>

<template>
  <h2>Kalender</h2>
  <template v-if="s">
    <template v-if="!state.single">
    <div class="gt">Was der Workspace sieht</div>
    <div class="group">
      <div class="prow"><div class="w">Einzelheiten zeigen<small>{{ s.showDetails ? 'Die anderen sehen Titel, Ort und Notiz.' : 'Die anderen sehen nur, wann du belegt bist.' }}</small></div><button type="button" class="sw" :class="{ on: s.showDetails }" @click="save({ showDetails: !s.showDetails }, s.showDetails ? 'Der Workspace sieht nur noch, wann du belegt bist' : 'Der Workspace sieht jetzt Einzelheiten deiner Einträge')"></button></div>
      <div v-if="s.showDetails" class="prow"><div class="w">Private Einträge<small>Andere sehen dort nur „Belegt“.</small></div><span class="pill"><Icon name="lock" /> {{ s.private }} {{ s.private === 1 ? 'privater' : 'private' }}</span></div>
    </div>
    <template v-if="s.others.length">
      <div class="gt">Was du von anderen siehst</div>
      <div class="group"><div v-for="o in s.others" :key="o.name" class="prow"><span class="dot" :style="{ background: o.color }"></span><div class="w">{{ o.name }}<small>{{ o.details ? 'zeigt Einzelheiten' : 'zeigt nur, wann Zeit belegt ist' }}</small></div></div></div>
    </template>
    </template>
    <div class="gt">Arbeitszeit</div>
    <div class="group">
      <div class="prow wrapm"><div class="w">Arbeitstage</div><span class="wdsel"><button v-for="(w, i) in WD" :key="i" type="button" :class="{ on: s.workdays.includes(i) }" :title="WDL[i]" @click="toggleDay('workdays', i)">{{ w }}</button></span></div>
      <div class="prow wrapm"><div class="w">Arbeitszeit</div><span class="whrs"><input type="time" class="inp" :value="s.workStart" step="900" @change="saveHours('workStart', $event)"><span>–</span><input type="time" class="inp" :value="s.workEnd" step="900" @change="saveHours('workEnd', $event)"></span></div>
      <div class="prow wrapm"><div class="w">Homeoffice-Tage</div><span class="wdsel"><button v-for="(w, i) in WD" :key="i" type="button" :class="{ on: s.homeofficeDays.includes(i) }" :disabled="!s.workdays.includes(i)" :title="WDL[i]" @click="toggleDay('homeofficeDays', i)">{{ w }}</button></span></div>
    </div>
    <div class="gt">Urlaub</div>
    <div class="group">
      <div class="prow"><div class="w">Urlaubstage pro Jahr<small>{{ s.vacationDays == null ? 'Leer lassen, um nur zu zählen.' : 'Jedes Jahr beginnt neu, Resturlaub verfällt.' }}</small></div><input class="inp num" :value="s.vacationDays ?? ''" inputmode="numeric" placeholder="–" @change="save({ vacationDays: num(($event.target as HTMLInputElement).value) as any }, 'Gespeichert')"></div>
      <div class="prow"><div class="w">{{ Y }}<small>{{ s.vacationDays == null ? 'Eingetragen' : `Eingetragen, ${dez(Math.max(0, s.vacationDays - s.vacYear))} von ${s.vacationDays} übrig` }}</small></div><span class="pill">{{ days(s.vacYear) }}</span></div>
      <div class="prow"><div class="w">{{ Y - 1 }}<small>{{ s.vacationDays == null ? 'Genommen' : `Genommen von ${s.vacationDays}` }}</small></div><span class="pill">{{ days(s.vacLast) }}</span></div>
    </div>
    <div class="gt">Homeoffice</div>
    <div class="group">
      <div class="prow"><div class="w">{{ Y }}<small>Bis heute</small></div><span class="pill">{{ days(s.homeYear) }}</span></div>
      <div class="prow"><div class="w">{{ Y - 1 }}<small>{{ s.homeLastFull ? 'Ganzes Jahr' : 'Nur nachgetragene Tage' }}</small></div><span class="pill">{{ days(s.homeLast) }}</span></div>
    </div>
    <div class="gt">Erinnerungen</div>
    <div class="group">
      <div class="prow"><div class="w">Erinnerungen als Meldung<small>Nur solange der Workspace in einem Tab offen ist.</small></div>
        <button v-if="notify === 'granted'" type="button" class="btn" disabled><Icon name="check" /> Erlaubt</button>
        <button v-else type="button" class="btn" :disabled="notify === 'denied'" @click="allow">{{ notify === 'denied' ? 'Im Browser gesperrt' : 'Erlauben' }}</button></div>
    </div>
  </template>
</template>
