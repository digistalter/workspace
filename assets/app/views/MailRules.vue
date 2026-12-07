<!-- Regeln je Postfach: neue Mails im Posteingang automatisch einsortieren -->
<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import AppDialog from '../components/AppDialog.vue'
import Icon from '../components/Icon.vue'
import { api, toast } from '../api'
import { accFace, mail, SPECIAL, type Folder } from '../mail/store'

type Cond = { f: 'from' | 'to' | 'subject'; op: 'contains' | 'is' | 'ends'; v: string }
interface Rule { id: number; conditions: Cond[]; target: string; markRead: boolean; enabled: boolean; hits: number; lastHit: string | null }
interface Box { id: number; name: string; address: string; shared: boolean; rules: Rule[] }

const FIELDS = { from: 'Absender', to: 'Empfänger', subject: 'Betreff' } as const
const OPS = { contains: 'enthält', is: 'ist', ends: 'endet auf' } as const

const boxes = ref<Box[]>([])
const folders = reactive<Record<number, Folder[]>>({})
const ed = ref<null | { box: number; id?: number; conditions: Cond[]; target: string; markRead: boolean; applyExisting: boolean; busy: boolean; error: string; hits: { count: number; latest: string | null } | null }>(null)
const del = ref<null | { box: number; rule: Rule }>(null)

async function load() { boxes.value = await api<Box[]>('GET', '/api/mail/rules') }
async function loadFolders(id: number) { if (!folders[id]) try { folders[id] = await api<Folder[]>('GET', `/api/mail/${id}/folders`) } catch { folders[id] = [] } }

// Ziele: Archiv, Spam, Papierkorb, dann eigene Ordner
const targets = (id: number) => {
  const all = folders[id] ?? []
  return [...['ar', 'sp', 'tr'].map((r) => all.find((f) => f.special === r)).filter((f): f is Folder => !!f), ...all.filter((f) => !f.special)]
}
const depth = (f: Folder) => (f.parent ? f.parent.split(/[/.]/).length : 0)
const fname = (id: number, path: string) => { const f = folders[id]?.find((x) => x.path === path); return f ? (f.special ? SPECIAL[f.special][0] : f.name) : path.split(/[/.]/).pop() }
const condText = (c: Cond) => `${FIELDS[c.f]} ${OPS[c.op]} „${c.v}“`
const sub = (b: Box, r: Rule) => [`Nach „${fname(b.id, r.target)}“`, r.markRead ? 'als gelesen' : '', r.hits ? `${r.hits} ${r.hits === 1 ? 'Mail' : 'Mails'} einsortiert` : ''].filter(Boolean).join(' · ')

async function open(b: Box, r?: Rule, cond?: Cond) {
  await loadFolders(b.id)
  ed.value = { box: b.id, id: r?.id, conditions: r ? r.conditions.map((c) => ({ ...c })) : [cond ?? { f: 'from', op: 'ends', v: '' }], target: r?.target ?? '', markRead: r?.markRead ?? false, applyExisting: false, busy: false, error: '', hits: null }
}

// Wie viele Mails im Posteingang passen schon?
let timer = 0
watch(() => ed.value && JSON.stringify(ed.value.conditions), () => {
  window.clearTimeout(timer)
  const e = ed.value
  if (!e) return
  timer = window.setTimeout(async () => {
    if (!e.conditions.some((c) => c.v.trim())) { e.hits = null; return }
    try { e.hits = await api('POST', `/api/mail/${e.box}/rules/preview`, { conditions: e.conditions }) } catch { e.hits = null }
  }, 400)
})

async function save() {
  const e = ed.value!
  e.error = ''
  if (!e.conditions.some((c) => c.v.trim())) { e.error = 'Gib mindestens eine Bedingung an.'; return }
  if (!e.target) { e.error = 'Wähle einen Ordner.'; return }
  e.busy = true
  try {
    const body = { conditions: e.conditions, target: e.target, markRead: e.markRead, applyExisting: e.applyExisting }
    const r = await api<{ rule: Rule; moved: number }>(e.id ? 'PATCH' : 'POST', e.id ? `/api/mail/${e.box}/rules/${e.id}` : `/api/mail/${e.box}/rules`, body)
    toast(r.moved ? `${r.moved} ${r.moved === 1 ? 'Mail' : 'Mails'} nach „${fname(e.box, e.target)}“ verschoben` : e.id ? 'Gespeichert' : 'Regel angelegt')
    ed.value = null
    await load()
  } catch (x) { e.error = (x as Error).message; e.busy = false }
}
async function toggle(b: Box, r: Rule) {
  r.enabled = !r.enabled
  try { await api('PATCH', `/api/mail/${b.id}/rules/${r.id}`, { enabled: r.enabled }); toast(r.enabled ? 'Regel ist wieder aktiv' : 'Regel pausiert') } catch (x) { r.enabled = !r.enabled; toast((x as Error).message) }
}
async function remove() {
  const d = del.value!
  await api('DELETE', `/api/mail/${d.box}/rules/${d.rule.id}`)
  del.value = null; ed.value = null; toast('Regel gelöscht'); await load()
}

// Reihenfolge: die erste passende Regel gewinnt
const drag = ref<null | { box: number; id: number }>(null)
async function drop(b: Box, onto: Rule) {
  const d = drag.value; drag.value = null
  if (!d || d.box !== b.id || d.id === onto.id) return
  const ids = b.rules.map((r) => r.id).filter((id) => id !== d.id)
  ids.splice(ids.indexOf(onto.id) + (b.rules.findIndex((r) => r.id === d.id) < b.rules.findIndex((r) => r.id === onto.id) ? 1 : 0), 0, d.id)
  b.rules.sort((x, y) => ids.indexOf(x.id) - ids.indexOf(y.id))
  await api('POST', `/api/mail/${b.id}/rules/order`, { ids })
}

const face = (b: Box) => { const a = mail.accounts.find((x) => x.id === b.id); return a ? accFace(a) : {} }
const many = computed(() => boxes.value.length > 1)

onMounted(async () => {
  await load()
  // Aus einer Mail: „Immer so einsortieren …“
  const pre = sessionStorage.getItem('ws.mail.rule')
  if (pre) {
    sessionStorage.removeItem('ws.mail.rule')
    const p = JSON.parse(pre) as { acct: number; cond: Cond }
    const b = boxes.value.find((x) => x.id === p.acct)
    if (b) open(b, undefined, p.cond)
  }
})
</script>

<template>
  <template v-for="b in boxes" :key="b.id">
    <div class="gt" :class="{ gtp: many }"><template v-if="many"><span class="avatar sm" :style="face(b)">{{ b.name[0] }}</span>Regeln für {{ b.name }}</template><template v-else>Regeln</template></div>
    <div class="group rules">
      <div v-for="r in b.rules" :key="r.id" class="prow go rrow" :class="{ off: !r.enabled }" draggable="true"
        @click="open(b, r)" @dragstart="drag = { box: b.id, id: r.id }" @dragend="drag = null" @dragover.prevent @drop.prevent="drop(b, r)">
        <Icon name="move" />
        <div class="w">{{ r.conditions.map(condText).join(' und ') }}<small>{{ r.enabled ? sub(b, r) : 'Pausiert' }}</small></div>
        <button type="button" class="sw" :class="{ on: r.enabled }" :title="r.enabled ? 'Pausieren' : 'Aktivieren'" :aria-label="r.enabled ? 'Pausieren' : 'Aktivieren'" @click.stop="toggle(b, r)"></button>
        <button type="button" class="btn">Bearbeiten</button><Icon name="next" class="chev" />
      </div>
      <div v-if="!b.rules.length" class="empty" style="height:150px"><Icon name="move" /><b>Keine Regeln</b></div>
      <div class="prow"><div class="w"></div><button type="button" class="btn sug" @click="open(b)"><Icon name="plus" /> Regel anlegen …</button></div>
    </div>
  </template>

  <AppDialog v-if="ed && !del" :title="ed.id ? 'Regel bearbeiten' : 'Neue Regel'" :action="ed.id ? 'Speichern' : 'Anlegen'" :busy="ed.busy" @close="ed = null" @act="save">
    <div v-if="ed.error" class="err">{{ ed.error }}</div>
    <div class="field"><span>{{ ed.conditions.length > 1 ? 'Wenn alles zutrifft' : 'Wenn' }}</span>
      <div v-for="(c, i) in ed.conditions" :key="i" class="rcond">
        <select v-model="c.f" class="inp"><option v-for="(v, k) in FIELDS" :key="k" :value="k">{{ v }}</option></select>
        <select v-model="c.op" class="inp"><option v-for="(v, k) in OPS" :key="k" :value="k">{{ v }}</option></select>
        <input v-model="c.v" class="inp rv" maxlength="200" :placeholder="c.f === 'subject' ? 'z. B. Rechnung' : 'z. B. @firma.de'" @keydown.enter.prevent="save">
        <button type="button" class="ib sm" title="Entfernen" :disabled="ed.conditions.length < 2" @click="ed.conditions.splice(i, 1)"><Icon name="x" /></button>
      </div>
      <button v-if="ed.conditions.length < 10" type="button" class="btn flat radd" @click="ed.conditions.push({ f: 'subject', op: 'contains', v: '' })"><Icon name="plus" /> Bedingung</button>
    </div>
    <label class="field"><span>Verschieben nach</span>
      <select v-model="ed.target" class="inp"><option value="" disabled>Ordner wählen</option><option v-for="f in targets(ed.box)" :key="f.path" :value="f.path">{{ '\u2003'.repeat(depth(f)) }}{{ f.special ? SPECIAL[f.special][0] : f.name }}</option></select>
    </label>
    <label class="cbox rchk"><input v-model="ed.markRead" type="checkbox"> <span>Als gelesen markieren</span></label>
    <label v-if="ed.hits?.count" class="cbox rchk"><input v-model="ed.applyExisting" type="checkbox"> <span>Auch {{ ed.hits.count === 1 ? 'die passende Mail' : `die ${ed.hits.count}${ed.hits.count >= 500 ? '+' : ''} passenden Mails` }} im Posteingang einsortieren<small v-if="ed.hits.latest">zuletzt „{{ ed.hits.latest }}“</small></span></label>
    <div v-if="ed.id" class="group" style="margin:14px 0 0"><div class="prow"><div class="w">Regel löschen</div><button type="button" class="btn dest" @click="del = { box: ed.box, rule: boxes.find((x) => x.id === ed!.box)!.rules.find((x) => x.id === ed!.id)! }">Löschen …</button></div></div>
  </AppDialog>
  <AppDialog v-if="del" title="Regel löschen?" confirm danger action="Löschen" @close="del = null" @act="remove">
    <p style="margin:0">Neue Mails bleiben dann im Posteingang. Bereits einsortierte Mails bleiben, wo sie sind.</p>
  </AppDialog>
</template>
