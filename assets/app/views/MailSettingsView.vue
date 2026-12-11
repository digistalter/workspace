<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import MailRules from './MailRules.vue'
import MailboxesView from './MailboxesView.vue'
import { api, avStyle, state } from '../api'
import { accFace, loadAccounts, mail, type Account } from '../mail/store'

// Postfächer und Signatur richtet der Admin ein; hier sieht man sie nur. Bei Single richtet man sie hier selbst ein.
const trusted = ref<{ id: number; address: string }[]>([])
const admin = state.me.role === 'admin'
onMounted(async () => { await loadAccounts(); trusted.value = await api('GET', '/api/mail/trust') })
async function untrust(id: number) { await api('DELETE', `/api/mail/trust/${id}`); trusted.value = trusted.value.filter((t) => t.id !== id) }
const teamText = (a: Account) => a.team.filter((m) => m.id !== state.me.id).map((m) => m.name.split(' ')[0]).join(' und ')
// Gemeinsames Postfach: die anderen als Gesichter, die Namen im Hinweis
const others = (a: Account) => a.team.filter((m) => m.id !== state.me.id)
const signature = () => mail.accounts[0]?.signature ?? ''
const router = useRouter()
function editSig() { sessionStorage.setItem('ws.boxes.tab', 'sig'); router.push('/einstellungen/postfaecher') }
</script>

<template>
  <h2>E-Mail-Konten</h2>
  <MailboxesView v-if="state.single" embedded />
  <template v-else>
  <div class="group">
    <div v-for="a in mail.accounts" :key="a.id" class="prow">
      <span class="avatar" :style="accFace(a)">{{ a.name[0] }}</span>
      <div class="w">{{ a.name }}<small>{{ a.address }}{{ a.shared ? ' · gemeinsam' : '' }}</small></div>
      <span v-if="a.shared && others(a).length" class="nfaces" :title="'Gemeinsam mit ' + teamText(a)"><i v-for="m in others(a).slice(0, others(a).length > 4 ? 3 : 4)" :key="m.id" :style="avStyle(m)">{{ m.name[0] }}</i><i v-if="others(a).length > 4" class="more">+{{ others(a).length - 3 }}</i></span>
      <span v-if="a.error" class="pill bad">Anmeldung fehlgeschlagen</span>
    </div>
    <div v-if="!mail.accounts.length" class="empty" style="height:150px"><Icon name="mail" /><b>Noch kein Postfach</b><span v-if="!admin">Dein Admin richtet deine Postfächer ein.</span></div>
    <div v-if="admin" class="prow"><div class="w"></div><RouterLink to="/einstellungen/postfaecher" class="btn">Postfächer verwalten</RouterLink></div>
  </div>
  <template v-if="mail.accounts.length">
    <div class="gt">Signatur</div>
    <div class="group">
      <div class="prow" :class="{ go: admin }" @click="admin && editSig()"><div class="w">Unter jeder Mail<small>{{ admin ? 'Gilt für alle deine Postfächer' : 'Festgelegt von deinem Admin, gilt für alle deine Postfächer' }}</small></div><template v-if="admin"><button type="button" class="btn">Ändern …</button><Icon name="next" class="chev" /></template></div>
      <div class="sigbody flat" :class="{ none: !signature() }">{{ signature() || 'Keine Signatur' }}</div>
    </div>
  </template>
  </template>
  <MailRules />
  <div class="gt">Bilder immer laden</div>
  <div class="group">
    <div v-for="t in trusted" :key="t.id" class="prow"><Icon name="image" /><div class="w">{{ t.address }}</div><button type="button" class="btn" @click="untrust(t.id)">Entfernen</button></div>
    <div v-if="!trusted.length" class="empty" style="height:150px"><Icon name="image" /><b>Keine Absender</b></div>
  </div>
</template>
