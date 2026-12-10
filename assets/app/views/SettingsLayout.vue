<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watchEffect } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { state } from '../api'

const route = useRoute(), router = useRouter()
const mine = [{ to: '/einstellungen/zugang', name: 'Mein Zugang', icon: 'user' }, { to: '/einstellungen/e-mail', name: 'E-Mail-Konten', icon: 'mail' }, { to: '/einstellungen/kalender', name: 'Kalender', icon: 'cal' }, { to: '/einstellungen/app', name: 'App', icon: 'phone' }]
const admin = [
  { to: '/einstellungen/workspace', name: 'Workspace', icon: 'people' },
  { to: '/einstellungen/postfaecher', name: 'Postfächer', icon: 'inbox' },
  { to: '/einstellungen/status', name: 'Status & Sicherung', icon: 'status' },
]
// Single: eine Liste ohne Überschrift, dazu „Workspace“; Postfächer richtet man unter „E-Mail-Konten“ selbst ein
const groups = computed(() => (state.single
  ? [{ name: '', items: mine }, { name: 'Workspace', items: admin.filter((n) => n.to !== '/einstellungen/postfaecher') }]
  : [{ name: 'Für mich', items: mine }, ...(state.me.role === 'admin' ? [{ name: 'Administration', items: admin }] : [])]))

// Handy: Übersicht als Liste, jede Seite mit Zurück-Pfeil. Am großen Bildschirm gibt es die Übersicht nicht.
const mq = window.matchMedia('(max-width: 760px)')
const narrow = ref(mq.matches)
const onMq = () => { narrow.value = mq.matches }
onMounted(() => mq.addEventListener('change', onMq))
onUnmounted(() => mq.removeEventListener('change', onMq))
const home = computed(() => route.path.replace(/\/$/, '') === '/einstellungen')
watchEffect(() => { if (home.value && !narrow.value) router.replace('/einstellungen/zugang') })
const title = computed(() => (home.value ? 'Einstellungen' : (route.meta.title as string) ?? ''))
</script>

<template>
  <div class="hb sethb">
    <RouterLink v-if="!home" to="/einstellungen" class="ib setback" title="Einstellungen" aria-label="Zurück zu den Einstellungen"><Icon name="prev" /></RouterLink>
    <span class="t sett">{{ title }}</span>
    <span class="spacer"></span><slot name="user" />
  </div>
  <div class="content set">
    <div class="side">
      <template v-for="g in groups" :key="g.name">
        <div v-if="g.name" class="sh"><span>{{ g.name }}</span></div>
        <RouterLink v-for="n in g.items" :key="n.to" :to="n.to" class="frow" :class="{ on: route.path === n.to }"><Icon :name="n.icon" /><span class="n">{{ n.name }}</span></RouterLink>
      </template>
    </div>
    <div class="page">
      <template v-if="home">
        <template v-for="(g, i) in groups" :key="g.name">
          <div v-if="g.name" class="gt" :style="i === 0 ? { marginTop: 0 } : undefined">{{ g.name }}</div>
          <div class="group">
            <RouterLink v-for="n in g.items" :key="n.to" :to="n.to" class="prow go setlink"><Icon :name="n.icon" /><div class="w">{{ n.name }}</div><Icon name="next" class="chev" /></RouterLink>
          </div>
        </template>
      </template>
      <RouterView v-else />
    </div>
  </div>
</template>
