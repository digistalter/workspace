<script setup lang="ts">
import { useRoute } from 'vue-router'
import Icon from './components/Icon.vue'
import UserMenu from './components/UserMenu.vue'
import TourOverlay from './components/TourOverlay.vue'
import SpotSearch from './components/SpotSearch.vue'
import { state } from './api'
import { startTour } from './tour'
import { news, reminders, startReminders } from './reminders'
import { cal } from './cal/store'
import { useRouter } from 'vue-router'
import { onMounted } from 'vue'

const router = useRouter()
onMounted(startReminders)
function openReminder() {
  const r = reminders.card!
  reminders.card = null
  cal.anchor = new Date(r.start)
  router.push('/kalender')
  cal.pendingOpen = { id: r.id, occ: r.occ }
}

const route = useRoute()
</script>

<template>
  <div class="app">
    <nav class="rail" aria-label="Bereiche">
      <RouterLink to="/mail" class="ib" :class="{ on: route.path.startsWith('/mail') }" title="E-Mail"><Icon name="mail" /><span>E-Mail</span></RouterLink>
      <RouterLink to="/kalender" class="ib" :class="{ on: route.path.startsWith('/kalender') }" title="Kalender"><Icon name="cal" /><span>Kalender</span></RouterLink>
      <RouterLink to="/kontakte" class="ib" :class="{ on: route.path.startsWith('/kontakte') }" title="Kontakte"><Icon name="book" /><span>Kontakte</span></RouterLink>
      <RouterLink to="/aufgaben" class="ib" :class="{ on: route.path.startsWith('/aufgaben') }" :title="news.tasks.length ? 'Aufgaben · Neues' : 'Aufgaben'"><Icon name="tasks" /><span>Aufgaben</span><i v-if="news.tasks.length" class="raildot"></i></RouterLink>
      <RouterLink to="/notizen" class="ib" :class="{ on: route.path.startsWith('/notizen') }" title="Notizen"><Icon name="note" /><span>Notizen</span></RouterLink>
      <span class="spacer"></span>
      <RouterLink to="/einstellungen" class="ib railset" :class="{ on: route.path.startsWith('/einstellungen') }" title="Einstellungen"><Icon name="gear" /><span>Einstellungen</span></RouterLink>
    </nav>
    <div class="body">
      <RouterView v-slot="{ Component }">
        <component :is="Component">
          <template #user><UserMenu @tour="startTour" /></template>
        </component>
      </RouterView>
    </div>
    <TourOverlay />
    <SpotSearch />
    <div v-if="reminders.card" class="remind">
      <Icon name="bell" />
      <div class="w"><small>{{ reminders.card.minutes === 0 ? 'Jetzt' : reminders.card.minutes >= 60 ? 'In ' + Math.round(reminders.card.minutes / 60) + (reminders.card.minutes >= 120 ? ' Stunden' : ' Stunde') : 'In ' + reminders.card.minutes + ' Minuten' }}</small><b>{{ reminders.card.title }}</b><small>{{ reminders.card.start.slice(11) }}{{ reminders.card.location ? ' · ' + reminders.card.location : '' }}</small></div>
      <div class="rbtns"><button type="button" class="btn" @click="reminders.card = null">Schließen</button><button type="button" class="btn sug" @click="openReminder">Öffnen</button></div>
    </div>
    <div v-if="state.offline" class="toast">Keine Verbindung, wird erneut versucht …</div>
    <div v-else-if="state.toast" class="toast">{{ state.toast.text }}<u v-if="state.toast.undo" @click="state.toast.undo!(); state.toast = null">Rückgängig</u></div>
  </div>
</template>
