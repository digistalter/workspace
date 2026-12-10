<!-- Terminlinks: anlegen, teilen, löschen; am Handy auch die Liste -->
<script setup lang="ts">
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import AppDialog from '../components/AppDialog.vue'
import { api, toast } from '../api'
import { mail } from '../mail/store'
import { bk, durLabel, kindOf, KINDS, leadLabel, leftText, loadLinks, newLink, startText, untilText, type BookingLink } from './bookings'
import { cal, parse } from './store'

const router = useRouter()
const DURS = [15, 30, 45, 60, 90, 120]
const LEADS = [0, 60, 120, 240, 1440, 2880]
const BUFS = [0, 5, 10, 15, 30, 60]
const canShare = typeof navigator.share === 'function'

async function create() {
  const f = bk.edit!; f.busy = true; f.error = ''
  try {
    const l = await api<BookingLink>('POST', '/api/booking-links', { title: f.title, kind: f.kind, location: f.location, days: f.days, duration: f.duration, bufferBefore: f.bufferBefore, bufferAfter: f.bufferAfter, lead: f.lead })
    bk.edit = null; bk.show = { ...l, fresh: true }; loadLinks()
  } catch (e: any) { f.error = e.message } finally { if (bk.edit) bk.edit.busy = false }
}
const meta = (l: BookingLink) => `${kindOf(l.kind).name} · ${durLabel(l.duration)} · ${untilText(l)}`
const name = (l: BookingLink) => l.title || 'Termin'
async function share(l: BookingLink) { try { await navigator.share({ title: name(l), url: l.url }) } catch { /* abgebrochen */ } }
function copy(l: BookingLink) { navigator.clipboard?.writeText(l.url); toast('Link kopiert') }
function byMail(l: BookingLink) {
  const esc = (s: string) => s.replace(/[&<>"]/g, (x) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[x]!)
  mail.compose = { mode: 'new', subject: name(l), html: `Hallo,<br><br>hier kannst du dir einen Termin aussuchen:<br><a href="${esc(l.url)}">${esc(l.url)}</a>`, back: '/kalender' }
  bk.show = null; bk.list = false; router.push('/mail')
}
async function remove() { await api('DELETE', `/api/booking-links/${bk.show!.id}`); toast('Terminlink gelöscht'); bk.show = null; loadLinks() }
function openBooked(l: BookingLink) { if (l.start) cal.anchor = parse(l.start.slice(0, 10)); bk.list = false }
const empty = computed(() => !bk.open.length && !bk.booked.length)
</script>

<template>
  <!-- Liste (Handy) -->
  <AppDialog v-if="bk.list && !bk.edit && !bk.show" title="Terminlinks" action="Neu" @close="bk.list = false" @act="newLink()">
    <div v-if="empty" class="empty" style="height:180px"><Icon name="link" /><b>Keine Terminlinks</b></div>
    <template v-if="bk.open.length">
      <div class="gt" style="margin-top:0">Offen</div>
      <div class="group"><div v-for="l in bk.open" :key="l.id" class="prow go" @click="bk.show = l"><Icon :name="kindOf(l.kind).icon" /><div class="w">{{ name(l) }}<small>{{ leftText(l) }} · {{ durLabel(l.duration) }}</small></div><Icon name="next" class="chev" /></div></div>
    </template>
    <template v-if="bk.booked.length">
      <div class="gt">Gebucht</div>
      <div class="group"><div v-for="l in bk.booked" :key="l.id" class="prow go" @click="openBooked(l)"><Icon :name="kindOf(l.kind).icon" /><div class="w">{{ name(l) }}<small>{{ l.guest }} · {{ startText(l) }}</small></div><Icon name="next" class="chev" /></div></div>
    </template>
  </AppDialog>

  <!-- Anlegen -->
  <AppDialog v-if="bk.edit" title="Terminlink" action="Erstellen" :busy="bk.edit.busy" @close="bk.edit = null" @act="create">
    <div v-if="bk.edit.error" class="err">{{ bk.edit.error }}</div>
    <label class="field"><span>Worum geht es?</span><input v-model="bk.edit.title" class="inp" maxlength="120" placeholder="z. B. Erstberatung"></label>
    <div class="kinds" style="grid-template-columns:repeat(3, minmax(0, 1fr))">
      <button v-for="k in KINDS" :key="k.k" type="button" :class="{ on: bk.edit.kind === k.k }" @click="bk.edit.kind = k.k"><Icon :name="k.icon" /><span>{{ k.name }}</span></button>
    </div>
    <label v-if="bk.edit.kind === 'video'" class="field"><span>Videolink</span><input v-model="bk.edit.location" class="inp" inputmode="url" placeholder="https://"><small class="help">Leer lassen, wenn du ihn später schickst.</small></label>
    <label v-if="bk.edit.kind === 'place'" class="field"><span>Adresse</span><textarea v-model="bk.edit.location" class="inp" rows="2" maxlength="300"></textarea></label>
    <div class="field"><span>Buchbar</span>
      <div class="kinds bkdays2"><button v-for="d in [7, 14]" :key="d" type="button" :class="{ on: bk.edit.days === d }" @click="bk.edit.days = d">Nächste {{ d }} Tage</button></div>
    </div>
    <div class="row2">
      <label class="field"><span>Dauer</span><select v-model="bk.edit.duration" class="inp"><option v-for="m in DURS" :key="m" :value="m">{{ durLabel(m) }}</option></select></label>
      <label class="field"><span>Vorlauf</span><select v-model="bk.edit.lead" class="inp"><option v-for="m in LEADS" :key="m" :value="m">{{ leadLabel(m) }}</option></select></label>
    </div>
    <div class="row2">
      <label class="field"><span>Puffer davor</span><select v-model="bk.edit.bufferBefore" class="inp"><option v-for="m in BUFS" :key="m" :value="m">{{ m ? m + ' Minuten' : 'Keiner' }}</option></select></label>
      <label class="field"><span>Puffer danach</span><select v-model="bk.edit.bufferAfter" class="inp"><option v-for="m in BUFS" :key="m" :value="m">{{ m ? m + ' Minuten' : 'Keiner' }}</option></select></label>
    </div>
    <small class="help" style="margin-top:0">Buchbar sind freie Zeiten an deinen Arbeitstagen{{ bk.hours ? ', ' + bk.hours : '' }}.</small>
    <small v-if="!bk.mailbox" class="help errtxt">Für die Bestätigung per E-Mail brauchst du ein eigenes E-Mail-Konto im Workspace.</small>
  </AppDialog>

  <!-- Teilen -->
  <AppDialog v-if="bk.show && !bk.show.del" title="Terminlink" @close="bk.show = null">
    <div v-if="bk.show.fresh" class="bkok"><Icon name="check" /></div>
    <div class="bkhead"><b>{{ name(bk.show) }}</b><small>{{ meta(bk.show) }}</small></div>
    <div class="inp mono small bklink">{{ bk.show.url }}</div>
    <div class="bkacts" :class="{ two: !canShare }">
      <button v-if="canShare" type="button" class="btn sug" @click="share(bk.show)"><Icon name="share" /> Teilen</button>
      <button type="button" class="btn" :class="{ sug: !canShare }" @click="copy(bk.show)"><Icon name="copy" /> Kopieren</button>
      <button type="button" class="btn" @click="byMail(bk.show)"><Icon name="mail" /> Per Mail</button>
    </div>
    <small class="help bkc">Gilt für eine Buchung. Danach oder nach {{ bk.show.days }} Tagen ist der Link ungültig.</small>
    <div v-if="!bk.show.fresh" class="group" style="margin:18px 0 0"><div class="prow"><div class="w">Terminlink löschen</div><button type="button" class="btn dest" @click="bk.show.del = true">Löschen …</button></div></div>
  </AppDialog>
  <AppDialog v-if="bk.show?.del" :title="`„${name(bk.show)}“ löschen?`" confirm danger action="Löschen" @close="bk.show.del = false" @act="remove">
    <p style="margin:0">Der Link funktioniert dann nicht mehr.</p>
  </AppDialog>
</template>
