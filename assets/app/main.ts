import { createApp } from 'vue'
import { createRouter, createWebHistory } from 'vue-router'
import '../styles/app.css'
import '../styles/app-extra.css'
import App from './App.vue'
import { state } from './api'
import { setupPwa } from './pwa'

// Dunkles Design folgt dem System
const dark = window.matchMedia('(prefers-color-scheme: dark)')
const theme = () => (dark.matches ? document.documentElement.setAttribute('data-theme', 'dark') : document.documentElement.removeAttribute('data-theme'))
theme()
dark.addEventListener('change', theme)

const admin = () => state.me.role === 'admin'
const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/', redirect: '/kalender' },
    { path: '/aufgaben', component: () => import('./tasks/TasksPage.vue'), meta: { title: 'Aufgaben' } },
    { path: '/mail', component: () => import('./mail/MailPage.vue'), meta: { title: 'E-Mail' } },
    { path: '/kontakte', component: () => import('./contacts/ContactsPage.vue'), meta: { title: 'Kontakte' } },
    { path: '/kalender', component: () => import('./cal/CalendarPage.vue'), meta: { title: 'Kalender' } },
    { path: '/notizen', component: () => import('./notes/NotesPage.vue'), meta: { title: 'Notizen' } },
    {
      path: '/einstellungen',
      component: () => import('./views/SettingsLayout.vue'),
      children: [
        { path: '', component: { render: () => null } },
        { path: 'zugang', component: () => import('./views/AccountView.vue'), meta: { title: 'Mein Zugang' } },
        { path: 'e-mail', component: () => import('./views/MailSettingsView.vue'), meta: { title: 'E-Mail-Konten' } },
        { path: 'kalender', component: () => import('./views/CalendarSettingsView.vue'), meta: { title: 'Kalender' } },
        { path: 'app', component: () => import('./views/AppView.vue'), meta: { title: 'App' } },
        { path: 'workspace', component: () => import('./views/WorkspaceView.vue'), meta: { title: 'Workspace', admin: true } },
        { path: 'postfaecher', component: () => import('./views/MailboxesView.vue'), meta: { title: 'Postfächer', admin: true } },
        { path: 'status', component: () => import('./views/StatusView.vue'), meta: { title: 'Status & Sicherung', admin: true } },
      ],
    },
    { path: '/:rest(.*)*', redirect: '/kalender' },
  ],
})
router.beforeEach((to) => (to.meta.admin && !admin() ? '/einstellungen/zugang' : true))
// Fenstertitel: nur der Bereich (die E-Mail setzt die Zahl der Ungelesenen selbst)
router.afterEach((to) => {
  if (to.path.startsWith('/mail')) return
  const parts = [to.meta.title as string | undefined, to.path.startsWith('/einstellungen') ? 'Einstellungen' : undefined].filter(Boolean)
  document.title = parts.join(' · ') || 'Workspace'
})
// Nach einem Update fehlen die alten Programmteile: dann die Zielseite einmal neu laden statt still nichts zu tun
router.onError((err, to) => {
  const msg = String((err as Error)?.message ?? err)
  if (/dynamically imported module|Importing a module script failed|Failed to fetch|error loading dynamically/i.test(msg)) {
    if (sessionStorage.getItem('ws.reload') !== to.fullPath) { sessionStorage.setItem('ws.reload', to.fullPath); window.location.assign(to.fullPath) }
  }
})
router.afterEach(() => sessionStorage.removeItem('ws.reload'))

setupPwa()
createApp(App).use(router).mount('#app')
