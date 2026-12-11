<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import AppDialog from '../components/AppDialog.vue'
import { api, avStyle, state, toast } from '../api'
import { ARTEN, cal, color, dayLabel, dez, dur, icon, load, member, parse, type BlockPick } from './store'
import { loadTasks, taskLink } from './tasks'

const e = computed(() => cal.ev!)
const del = ref(false)
// Videolink statt Adresse: eigenes Symbol und anklickbar (nur http und https)
const locLink = computed(() => { const l = (e.value?.location ?? '').trim(); return /^https?:\/\/\S+$/i.test(l) ? l : /^www\.\S+$/i.test(l) ? 'https://' + l : null })
const ST: Record<string, string> = { yes: 'Zugesagt', maybe: 'Vielleicht', no: 'Abgesagt', open: 'Keine Antwort' }
const REP: Record<string, string> = { daily: 'Täglich', weekly: 'Jede Woche', biweekly: 'Alle 2 Wochen', monthly: 'Jeden Monat', yearly: 'Jedes Jahr' }
const REM: Record<number, string> = { 0: 'Zur Startzeit', 15: '15 Minuten vorher', 60: '1 Stunde vorher', 1440: '1 Tag vorher' }

// Geöffnet = gesehen (Punkt verschwindet)
watch(() => cal.ev, async (v) => { if (v?.unseen) { await api('POST', `/api/events/${v.id}/seen`); v.unseen = false } }, { immediate: true })

const when = computed(() => {
  const s = parse(e.value.start), en = parse(e.value.end)
  if (e.value.allDay) return e.value.start.slice(0, 10) === e.value.end.slice(0, 10) ? `${dayLabel(s)} · ganztägig` : `${dayLabel(s)} – ${dayLabel(en)}`
  return `${dayLabel(s)} · ${e.value.start.slice(11)}–${e.value.end.slice(11)}`
})
const party = computed(() => [{ id: e.value.owner, status: 'host' }, ...(e.value.with ?? [])])
const done = computed(() => (e.value.tasks ?? []).filter((t) => t.done).length)
const pc = computed(() => (e.value.tasks?.length ? Math.round((done.value / e.value.tasks.length) * 100) : 0))
const vacDays = computed(() => Object.values(e.value.vacationDays ?? {}).reduce((a, b) => a + Number(b), 0))

async function rsvp(s: string) { await api('POST', `/api/events/${e.value.id}/rsvp`, { status: s }); load() }
async function task(i: number) { const r = await api<{ tasks: any[] }>('POST', `/api/events/${e.value.id}/task`, { index: i, occ: e.value.occ }); e.value.tasks = r.tasks; load() }
/** Arbeitsblock: Aufgabe oder Schritt abhaken */
async function pick(p: BlockPick, step?: number) {
  try {
    const r = await api<{ tasks: any[]; picks: BlockPick[] }>('POST', `/api/events/${e.value.id}/task`, { task: p.task, ...(step ? { step } : {}), occ: e.value.occ })
    e.value.tasks = r.tasks; e.value.picks = r.picks; load(); loadTasks()
  } catch (err) { toast((err as Error).message) }
}
const blockPicks = (x: { picks?: BlockPick[] }) => (x.picks ?? []).map((p) => ({ task: p.task, steps: p.steps.length ? p.steps.map((s) => s.id) : null }))
async function dismiss() { await api('POST', `/api/events/${e.value.id}/dismiss`); cal.ev = null; toast('Entfernt'); load() }
function edit() { cal.edit = { ...e.value }; cal.ev = null }
async function remove(scope = 'all') {
  const x = e.value
  await api('DELETE', `/api/events/${x.id}?scope=${scope}&occ=${x.occ}`)
  del.value = false; cal.ev = null
  toast(x.with?.length && scope === 'all' ? 'Abgesagt' : 'Gelöscht')
  load()
}
function askDelete() { if (e.value.repeat) del.value = true; else remove() }
async function copySub() {
  const x = e.value
  await api('POST', '/api/events', { kind: 'event', title: x.title, start: x.allDay ? x.start.slice(0, 10) : x.start, end: x.allDay ? x.end.slice(0, 10) : x.end, allDay: x.allDay, location: x.location })
  toast('In deinen Kalender kopiert'); cal.ev = null; load()
}
const router = useRouter()
function showTask(id: number) { cal.ev = null; router.push(taskLink(id)) }
async function duplicate() {
  const x = e.value
  await api('POST', '/api/events', { kind: x.kind, title: x.title, start: x.start, end: x.end, allDay: x.allDay, location: x.location, note: x.note, private: x.private, free: x.free, reminder: x.reminder, travel: x.travel, buffer: x.buffer, ...(x.picks?.length ? { picks: blockPicks(x) } : { tasks: (x.tasks ?? []).map((t) => ({ t: t.t, done: false })) }) })
  toast('Dupliziert'); cal.ev = null; load()
}
</script>

<template>
  <div class="catch" @click="cal.ev = null"></div>
  <div class="pop" role="dialog" :aria-label="e.title">
    <div class="ph">
      <template v-if="e.host && !e.cancelled">
        <IconButton icon="pen" title="Bearbeiten" @click="edit" />
        <IconButton v-if="e.kind !== 'vac'" icon="copy" title="Duplizieren" @click="duplicate" />
        <IconButton icon="trash" :title="e.with?.length ? 'Absagen' : 'Löschen'" @click="askDelete" />
      </template>
      <span class="spacer"></span>
      <IconButton icon="x" title="Schließen" @click="cal.ev = null" />
    </div>
    <div class="pb">
      <h3><span class="dot" :style="{ background: color(e) }"></span>{{ e.title }}</h3>
      <div v-if="e.kind === 'sub'" class="line"><Icon name="globe" /><span>{{ e.subName }}</span></div>
      <div v-else-if="!e.busy && e.kind !== 'busy'" class="line"><Icon :name="icon(e)" /><span>{{ (ARTEN as any)[e.kind]?.name?.replace('Geburtstage', 'Geburtstag') }}</span></div>
      <div class="line"><Icon name="clock" /><span>{{ when }}</span></div>
      <div v-if="e.free" class="line"><Icon name="eye" /><span>Als frei angezeigt</span></div>
      <div v-if="e.kind === 'vac' && e.host && e.vacationDays" class="line"><Icon name="sun" /><span>{{ vacDays === 0 ? 'Zählt nicht als Urlaubstag' : `Zählt als ${vacDays === 0.5 ? '½' : dez(vacDays)} ${vacDays > 1 ? 'Urlaubstage' : 'Urlaubstag'}` }}</span></div>
      <div v-if="e.repeat && e.repeatRule" class="line"><Icon name="repeat" /><span>{{ REP[e.repeatRule] }}</span></div>
      <div v-if="e.travel || e.buffer" class="line"><Icon name="car" /><span>Reisezeit/Puffer {{ [e.travel ? dur(e.travel) + ' davor' : '', e.buffer ? dur(e.buffer) + ' danach' : ''].filter(Boolean).join(' · ') }}</span></div>
      <div v-if="e.location" class="line"><Icon :name="locLink ? 'video' : 'pin'" /><a v-if="locLink" :href="locLink" target="_blank" rel="noopener noreferrer" class="loclink">{{ e.location }}</a><span v-else>{{ e.location }}</span></div>
      <div v-if="e.changeNote && !e.cancelled" class="ro-note"><Icon name="repeat" /> Geändert von {{ member(e.owner)?.first }}: {{ e.changeNote }}</div>
      <div v-if="e.cancelled" class="ro-note"><Icon name="x" /> Abgesagt von {{ member(e.owner)?.first }}</div>
      <div v-if="e.with?.length" class="line"><Icon name="people" /><span class="ppl">
        <span v-for="p in party" :key="p.id" class="pp"><i class="av" :style="avStyle(member(p.id))">{{ member(p.id)?.name[0] }}</i>{{ p.id === state.me.id ? 'Du' : member(p.id)?.first }} <small>{{ p.status === 'host' ? (p.id === state.me.id ? 'hast eingeladen' : 'hat eingeladen') : ST[p.status] }}</small></span>
      </span></div>
      <div v-if="e.guests?.length" class="line"><Icon name="mail" /><span class="ppl">
        <span v-for="g in e.guests" :key="g.email" class="pp" :title="g.email"><i class="gst" :class="g.status"></i>{{ g.name || g.email }} <small>{{ ST[g.status] }}</small></span>
      </span></div>
      <div v-if="e.with?.length && !e.host && !e.cancelled" class="rsvp">
        <button v-for="[k, l] in [['yes', 'Zusagen'], ['maybe', 'Vielleicht'], ['no', 'Absagen']]" :key="k" type="button" class="btn" :class="{ on: e.myStatus === k }" @click="rsvp(k)">{{ l }}</button>
      </div>
      <div v-if="e.tasks?.length" class="tasks">
        <div class="tprog" :style="{ '--c': color(e), '--p': pc + '%' }"><span class="tring"><b>{{ pc }}%</b></span><div class="w"><span>{{ done === e.tasks.length ? 'Alles erledigt' : `${done} von ${e.tasks.length} erledigt` }}<small v-if="done < e.tasks.length"> · {{ e.tasks.length - done === 1 ? 'noch eine' : 'noch ' + (e.tasks.length - done) }}</small></span></div></div>
        <template v-if="e.picks?.length">
          <template v-for="p in e.picks" :key="p.task">
            <div v-if="p.steps.length" class="tgrp"><button type="button" class="link" :disabled="!e.host" @click="showTask(p.task)">{{ p.title }}</button></div>
            <button v-if="!p.steps.length" type="button" class="titem" :class="{ done: p.done }" :disabled="!e.host" @click="pick(p)"><span class="cb" :class="{ on: p.done }"><Icon v-if="p.done" name="check" /></span>{{ p.title }}</button>
            <button v-for="x in p.steps" :key="x.id" type="button" class="titem sub" :class="{ done: x.done }" :disabled="!e.host || (x.who != null && x.who !== state.me.id)" @click="pick(p, x.id)"><span class="cb" :class="{ on: x.done }"><Icon v-if="x.done" name="check" /></span>{{ x.t }}</button>
          </template>
        </template>
        <button v-for="(t, i) in e.picks?.length ? [] : e.tasks" :key="i" type="button" class="titem" :class="{ done: t.done }" :disabled="!e.host" @click="task(i)"><span class="cb" :class="{ on: t.done }"><Icon v-if="t.done" name="check" /></span>{{ t.t }}</button>
      </div>
      <div v-if="e.note" class="line"><Icon name="note" /><span style="white-space:pre-line">{{ e.note }}</span></div>
      <div v-if="e.kind !== 'sub'" class="line"><Icon name="cal" /><span>{{ e.owner === state.me.id ? 'Mein Kalender' : member(e.owner)?.name }}</span></div>
      <div v-if="e.mine && e.reminder != null && !e.allDay" class="line"><Icon name="bell" /><span>{{ REM[e.reminder] ?? e.reminder + ' Minuten vorher' }}</span></div>
      <div v-if="e.kind === 'sub'" class="pfoot"><button type="button" class="btn" @click="copySub"><Icon name="copy" /> In meinen Kalender kopieren</button></div>
      <div v-if="e.cancelled" class="pfoot"><button type="button" class="btn" @click="dismiss">Entfernen</button></div>
    </div>
  </div>
  <AppDialog v-if="del" title="Wiederkehrenden Eintrag löschen?" @close="del = false">
    <p style="margin:0 0 16px">„{{ e.title }}“ wiederholt sich. Was soll gelöscht werden?</p>
    <div class="aactions"><button type="button" class="btn wide" @click="remove('one')">Nur diesen</button><button type="button" class="btn dest wide" @click="remove('following')">Alle folgenden</button></div>
  </AppDialog>
</template>
