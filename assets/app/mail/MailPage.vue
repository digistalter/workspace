<script setup lang="ts">
import { badge } from '../pwa'
import { computed, nextTick, onMounted, onUnmounted, ref, watch, watchEffect } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import AppDialog from '../components/AppDialog.vue'
import { api, avStyle, state, toast, when, pref } from '../api'
import { spot } from '../search'
import { faceFor, loadPeople } from '../people'
import { sampleMail, SAMPLE_ACCT, tourOn } from '../sample'
import ComposeDialog from './ComposeDialog.vue'
import MessageFrame from './MessageFrame.vue'
import { account, accFace, act, colorFor, curRole, EMPTY, FILTERS, folderName, folderOf, loadAccounts, loadFolders, loadList, longDate, mail, openThread, ORDER, selectAccount, shortDate, special, SPECIAL, ST_MAIL, threadsBy, type Thread } from './store'

const narrow = ref(window.matchMedia('(max-width: 760px)').matches)
// Bis 1180 px: Liste oder Unterhaltung, nicht beides nebeneinander
const mqCompact = window.matchMedia('(max-width: 760px)')
// Mittlere Breite: Ordnerleiste als ausklappbare Leiste
const mqMedium = window.matchMedia('(max-width: 1180px)')
const medium = ref(mqMedium.matches)
const compact = ref(mqCompact.matches)
const mqNarrow = window.matchMedia('(max-width: 760px)')
const onMq = () => { compact.value = mqCompact.matches; narrow.value = mqNarrow.matches; medium.value = mqMedium.matches }
const drawer = ref(false)
const acctMenu = ref(false)
const lmenu = ref(false)
const rmove = ref(false)
const ownOpen = ref(pref.get('ws.mail.own') !== '0')
const fmenu = ref<string | null>(null)
const renaming = ref<string | null>(null)
const renameVal = ref('')
const dlg = ref<null | 'newfolder' | 'delfolder' | 'purge' | 'empty'>(null)
const newFolder = ref({ name: '', parent: '' })
const delFolder = ref('')
const purge = ref<string[]>([])
const ctx = ref<null | { x: number; y: number; ids: string[] }>(null)
const openIdx = ref<number | null>(null)
const busy = ref(false)

const acc = computed(() => account())
const team = (id: number | null | undefined) => acc.value?.team.find((m) => m.id === id)
const memberName = (id: number | null | undefined) => (id === state.me.id ? 'Du' : team(id)?.name.split(' ')[0] ?? '')
const sysFolders = computed(() => ORDER.map((r) => mail.folders.find((f) => f.special === r)).filter(Boolean) as typeof mail.folders)
const ownFolders = computed(() => mail.folders.filter((f) => !f.special).sort((a, b) => a.path.localeCompare(b.path, 'de')))
const depth = (p: string) => { let d = 0, x = folderOf(p); while (x?.parent && folderOf(x.parent) && !folderOf(x.parent)!.special) { d++; x = folderOf(x.parent) } return d }
// Auf einer Seite zählen die Unterhaltungen, bei mehreren Seiten die Mails insgesamt
const shown = computed(() => (mail.total > mail.perPage ? mail.total : mail.threads.length))
const fUnread = computed(() => folderOf(mail.folder)?.unread ?? 0)
const sorted = computed(() => (mail.sort === 'old' ? [...mail.threads].reverse() : mail.threads))
const others = computed(() => mail.accounts.filter((a) => a.id !== mail.acct && a.unread).length)
const anyErr = computed(() => mail.accounts.some((a) => a.error))
const curThread = computed(() => mail.threads.find((t) => t.thread === mail.cur))
const role = computed(() => curRole())
const empty = computed(() => (mail.filter !== 'all' ? [FILTERS[mail.filter][1]!, FILTERS[mail.filter][2]!] : EMPTY[role.value] ?? ['move', `${folderName(folderOf(mail.folder))} ist leer`]))
const lockedByOther = computed(() => { const s = mail.open?.state; return !!s && s.status === 'work' && !!s.live && s.live !== state.me.id })
const draftOther = computed(() => { const s = mail.open?.state; return s?.draft && s.draft.by !== state.me.id ? s.draft : null })
const replyOthers = computed(() => {
  const ms = mail.open?.messages ?? []; if (!ms.length) return []
  const last = ms[ms.length - 1], mine = mail.accounts.map((a) => a.address)
  const seen = new Map<string, string>()
  ms.forEach((m) => [{ name: m.from, addr: m.fromAddr }, ...m.to, ...m.cc].forEach((x) => { if (x.addr && x.addr !== last.fromAddr && !mine.includes(x.addr)) seen.set(x.addr, x.name) }))
  return [...seen].map(([addr, name]) => (name ? `${name} <${addr}>` : addr))
})

// Fenstertitel: „(2) E-Mail“
watchEffect(() => {
  const n = mail.accounts.reduce((a, x) => a + (x.unread || 0), 0)
  document.title = `${n ? `(${n}) ` : ''}E-Mail`
  badge(n)
})
let poll = 0
// Eigene Mails und Mails aus dem Team mit Profilbild, sonst Buchstabe auf Farbe
function faceStyle(addr: string, sentBy: number | null, name: string) {
  const t = sentBy ? team(sentBy) : null
  if (t) return avStyle(t)
  const a = account()
  if (a && !a.shared && addr && addr.toLowerCase() === a.address.toLowerCase()) return avStyle(state.me)
  return faceFor(addr, colorFor(name))
}
async function refresh() { if (document.visibilityState !== 'visible' || mail.compose) return; await loadFolders(); await loadList(true) }
// Rundgang ohne eigenes Konto: Beispielpostfach zeigen, danach wieder leeren
const loaded = ref(false)
watch(() => [tourOn(), loaded.value], () => {
  if (!loaded.value) return
  if (tourOn() && !mail.accounts.length) { const s = sampleMail(); Object.assign(mail, { accounts: [s.account], acct: SAMPLE_ACCT, folders: s.folders, folder: 'INBOX', threads: s.threads, total: s.threads.length, cur: null, open: null, sel: [] }) }
  else if (!tourOn() && mail.acct === SAMPLE_ACCT) Object.assign(mail, { accounts: [], acct: 0, folders: [], threads: [], total: 0, cur: null, open: null, sel: [] })
})
onMounted(async () => {
  loadPeople()
  await loadAccounts()
  if (mail.acct) { await loadFolders(); await loadList() }
  loaded.value = true
  poll = window.setInterval(refresh, 30000)
  document.addEventListener('keydown', onKey)
  document.addEventListener('click', closeCtx)
  mqCompact.addEventListener('change', onMq); mqMedium.addEventListener('change', onMq); mqNarrow.addEventListener('change', onMq)
})
onUnmounted(() => { if (mail.acct === SAMPLE_ACCT) Object.assign(mail, { accounts: [], acct: 0, folders: [], threads: [], total: 0 }); window.clearInterval(poll); document.removeEventListener('keydown', onKey); document.removeEventListener('click', closeCtx); mqCompact.removeEventListener('change', onMq); mqMedium.removeEventListener('change', onMq); mqNarrow.removeEventListener('change', onMq) })
watch(ownOpen, (v) => pref.set('ws.mail.own', v ? '1' : '0'))
// Breite Ansicht: immer eine Unterhaltung geöffnet, sonst die erste der Liste. Sie bleibt ungelesen, bis man sie anklickt.
watch(() => [loaded.value, narrow.value, mail.loading, mail.cur, mail.sel.length, mail.threads[0]?.thread], () => {
  if (!loaded.value || narrow.value || mail.loading || mail.cur || mail.sel.length || !mail.threads.length || mail.acct === SAMPLE_ACCT) return
  openThread(mail.threads[0], false, true)
}, { flush: 'post' })

function closeCtx() { ctx.value = null }
// „Immer so einsortieren …“: Regel mit dem Absender vorausgefüllt. Bei Freemail-Adressen die Adresse, sonst die Domain.
const FREEMAIL = ['gmail.com', 'googlemail.com', 'gmx.de', 'gmx.net', 'web.de', 't-online.de', 'outlook.com', 'outlook.de', 'hotmail.com', 'hotmail.de', 'live.com', 'live.de', 'yahoo.com', 'yahoo.de', 'icloud.com', 'me.com', 'aol.com', 'posteo.de', 'mailbox.org', 'freenet.de', 'arcor.de']
const router = useRouter()
function ruleFor(addr: string) {
  closeMenus()
  const d = addr.split('@')[1] ?? ''
  const cond = !d || FREEMAIL.includes(d) ? { f: 'from', op: 'is', v: addr } : { f: 'from', op: 'ends', v: '@' + d }
  sessionStorage.setItem('ws.mail.rule', JSON.stringify({ acct: mail.acct, cond }))
  router.push('/einstellungen/e-mail')
}
const senderOf = (t?: Thread) => {
  const a = (t && mail.open?.thread === t.thread ? mail.open.messages.find((m) => m.fromAddr !== acc.value.address)?.fromAddr : undefined) ?? t?.fromAddr ?? ''
  return a === acc.value.address ? '' : a
}
function closeMenus() { acctMenu.value = false; lmenu.value = false; rmove.value = false; fmenu.value = null; ctx.value = null }
function onKey(e: KeyboardEvent) { if (e.key === 'Escape') closeMenus() }

async function pickFolder(path: string) {
  closeMenus(); drawer.value = false
  if (mail.folder === path && !mail.q) return
  mail.folder = path; mail.cur = null; mail.open = null; mail.sel = []; mail.page = 1; mail.reading = false
  if (mail.filter === 'open' && !acc.value.shared) mail.filter = 'all'
  await loadList()
}
async function pickAccount(id: number) { closeMenus(); drawer.value = false; await selectAccount(id) }
async function open(t: Thread) {
  if (mail.sel.length) { toggleSel(t.thread); return }
  openIdx.value = null
  await openThread(t)
  if (role.value === 'dr' && mail.open) { mail.compose = { mode: 'draft', src: mail.open, draftUid: t.uid } }
}
function toggleSel(id: string) { const i = mail.sel.indexOf(id); if (i >= 0) mail.sel.splice(i, 1); else mail.sel.push(id); if (mail.sel.length) { mail.cur = null; mail.open = null } }
async function setFilter(f: string) { mail.filter = f; lmenu.value = false; mail.page = 1; await loadList() }
async function page(n: number) { mail.page += n; await loadList(); document.querySelector('.list')?.scrollTo({ top: 0 }) }


// Aktionen
const ids = () => (mail.sel.length ? [...mail.sel] : mail.cur ? [mail.cur] : [])
async function doAct(kind: 'read' | 'unread' | 'archive' | 'spam' | 'inbox' | 'trash' | 'move', list = ids(), target?: string) {
  closeMenus()
  try { await act(kind, list, target) } catch (e: any) { toast(e.message) }
}
function doDelete(list = ids()) { closeMenus(); if (role.value === 'tr') { purge.value = list; dlg.value = 'purge' } else doAct('trash', list) }
async function purgeOk() { busy.value = true; try { await act('delete', purge.value) } finally { busy.value = false; dlg.value = null } }
async function emptyOk() {
  busy.value = true
  try { await api('POST', `/api/mail/${mail.acct}/action`, { folder: mail.folder, uids: (await allUids()), action: 'delete' }); await Promise.all([loadList(), loadFolders()]); toast(role.value === 'tr' ? 'Papierkorb geleert' : 'Spam geleert') } finally { busy.value = false; dlg.value = null }
}
async function allUids() { const r = await api<{ threads: Thread[] }>('GET', `/api/mail/${mail.acct}/list?folder=${encodeURIComponent(mail.folder)}&page=1`); return r.threads.flatMap((t) => t.uids) }
async function readAll() { lmenu.value = false; const list = mail.threads.filter((t) => t.unreadCount).map((t) => t.thread); if (list.length) await doAct('read', list) }
const moveTargets = computed(() => [...sysFolders.value, ...ownFolders.value].filter((f) => !['dr', 'se'].includes(f.special) && f.path !== mail.folder))
const ctxW = ref(innerWidth), ctxH = ref(innerHeight)
function onCtx(e: MouseEvent, t: Thread) {
  e.preventDefault()
  const list = mail.sel.includes(t.thread) ? [...mail.sel] : [t.thread]
  const h = list.length > 1 ? 300 : 420
  ctxW.value = innerWidth; ctxH.value = innerHeight
  ctx.value = { x: Math.max(8, Math.min(e.clientX, innerWidth - 256)), y: Math.max(8, Math.min(e.clientY, innerHeight - h)), ids: list }
}
// Antworten aus dem Rechtsklick-Menü: erst die Unterhaltung laden
async function ctxCompose(mode: 'reply' | 'replyall' | 'forward') {
  const t = mail.threads.find((x) => x.thread === ctx.value?.ids[0]); closeMenus()
  if (!t) return
  await openThread(t)
  if (mode !== 'forward' && lockedByOther.value) { toast(memberName(mail.open?.state?.live) + ' antwortet gerade.'); return }
  compose(mode)
}
const ctxUnread = computed(() => (ctx.value ? threadsBy(ctx.value.ids).some((t) => t.unreadCount) : false))

// Ziehen auf einen Ordner
const drag = ref<string[] | null>(null)
const dropOn = ref<string | null>(null)
function dragStart(e: DragEvent, t: Thread) { drag.value = mail.sel.includes(t.thread) ? [...mail.sel] : [t.thread]; e.dataTransfer?.setData('text/plain', 'mail') }
async function drop(path: string) { const list = drag.value; drag.value = null; dropOn.value = null; if (list && path !== mail.folder) await doAct(path === special('tr') ? 'trash' : 'move', list, path) }

// Ordner
function startNewFolder(parent = '') { closeMenus(); newFolder.value = { name: '', parent }; dlg.value = 'newfolder' }
async function folderOk() {
  const n = newFolder.value.name.trim(); if (!n) return
  const sep = mail.folders.find((f) => f.path.includes('/')) ? '/' : mail.folders.find((f) => f.path.includes('.')) ? '.' : '/'
  try { mail.folders = await api('POST', `/api/mail/${mail.acct}/folders`, { action: 'create', path: newFolder.value.parent ? newFolder.value.parent + sep + n : n }); dlg.value = null; ownOpen.value = true; toast(`Ordner „${n}“ angelegt`) } catch (e: any) { toast(e.message) }
}
async function startRename(path: string) { closeMenus(); renaming.value = path; renameVal.value = folderOf(path)?.name ?? ''; await nextTick(); (document.getElementById('renameInp') as HTMLInputElement)?.select() }
async function finishRename(save: boolean) {
  const path = renaming.value; renaming.value = null
  const f = path ? folderOf(path) : null; const n = renameVal.value.trim()
  if (!save || !f || !n || n === f.name) return
  const newPath = path!.slice(0, path!.length - f.name.length) + n
  try { mail.folders = await api('POST', `/api/mail/${mail.acct}/folders`, { action: 'rename', path, newPath }); if (mail.folder === path) mail.folder = newPath; toast('Umbenannt') } catch (e: any) { toast(e.message) }
}
const delInfo = computed(() => { const f = folderOf(delFolder.value); const subs = mail.folders.filter((x) => x.path !== delFolder.value && (x.path.startsWith(delFolder.value + '/') || x.path.startsWith(delFolder.value + '.'))); return { f, subs, n: [f, ...subs].reduce((a, x) => a + (x?.total ?? 0), 0) } })
function askDelFolder(path: string) { closeMenus(); delFolder.value = path; dlg.value = 'delfolder' }
async function delFolderOk() {
  busy.value = true
  try { mail.folders = await api('POST', `/api/mail/${mail.acct}/folders`, { action: 'delete', path: delFolder.value }); if (mail.folder === delFolder.value || !folderOf(mail.folder)) await pickFolder('INBOX'); toast('Ordner gelöscht') } catch (e: any) { toast(e.message) } finally { busy.value = false; dlg.value = null }
}

// Lesen
function msgOpen(i: number) { const n = mail.open?.messages.length ?? 0; return openIdx.value == null ? i === n - 1 : i === openIdx.value }
async function loadImages() { if (curThread.value) { mail.images = true; await openThread(curThread.value, true) } }
async function trust() { const m = mail.open?.messages[0]; if (!m) return; await api('POST', '/api/mail/trust', { address: m.fromAddr }); toast(`Bilder von ${m.from} werden immer geladen`); await loadImages() }
function compose(mode: 'new' | 'reply' | 'replyall' | 'forward') { closeMenus(); drawer.value = false; mail.compose = mode === 'new' ? { mode } : { mode, src: mail.open! } }
async function takeover() {
  if (!mail.open) return
  await api('POST', `/api/mail/${mail.acct}/lock`, { thread: mail.open.thread, takeover: true })
  compose('reply')
}
const lastSent = computed(() => [...(mail.open?.messages ?? [])].reverse().find((m) => m.sentBy))
const stOf = (t: Thread) => t.state ?? { status: 'open', by: null, live: null, draft: null }
function back() { mail.reading = false; mail.cur = null; mail.open = null }
function download(a: { index: number }, m: { folder: string; uid: number }, view = false) {
  const url = `/api/mail/${mail.acct}/attachment?folder=${encodeURIComponent(m.folder)}&uid=${m.uid}&index=${a.index}${view ? '&view=1' : ''}`
  if (view) window.open(url, '_blank', 'noopener'); else { const l = document.createElement('a'); l.href = url; l.download = ''; l.click() }
}
function downloadAll() { (mail.open?.messages ?? []).forEach((m) => m.attachments.filter((a) => !a.inline).forEach((a, i) => setTimeout(() => download(a, m), i * 300))) }
const files = computed(() => (mail.open?.messages ?? []).flatMap((m) => m.attachments.filter((a) => !a.inline).map((a) => ({ a, m }))))
const kb = (n: number) => (n > 1e6 ? (n / 1e6).toFixed(1).replace('.', ',') + ' MB' : Math.max(1, Math.round(n / 1e3)) + ' KB')
function print() { closeMenus(); (document.querySelector('.reader iframe') as HTMLIFrameElement | null)?.contentWindow?.print() }
/** Kam das Schreiben von woanders (Kontakt, Terminlink), geht es danach dorthin zurück */
function closeCompose() { const b = mail.compose?.back; mail.compose = null; if (b) router.push(b) }
async function onSent() { await Promise.all([loadList(true), loadFolders()]); if (curThread.value) await openThread(curThread.value, mail.images) }
</script>

<template>
  <div class="hb">
    <IconButton v-if="medium" icon="burger" title="Ordner und Konten" @click="drawer = true" /><button v-if="!narrow && mail.accounts.length" type="button" class="btn sug hcompose" data-tour="compose" @click="compose('new')"><Icon name="plus" /> Neue E-Mail</button><span v-if="narrow" class="t">{{ acc ? folderName(folderOf(mail.folder)) : '' }}</span>
    <span class="spacer"></span>
    <IconButton icon="search" title="Suchen (Strg+K)" @click="spot.open = true" />
    <slot name="user" />
  </div>

  <div v-if="!mail.accounts.length" class="content mail">
    <div class="reader" style="grid-column:1 / -1">
      <div class="empty"><Icon name="mail" /><b>Noch kein Postfach</b><RouterLink v-if="state.me.role === 'admin'" to="/einstellungen/postfaecher" class="btn sug" style="margin-top:6px"><Icon name="plus" /> Postfach einrichten</RouterLink><span v-else>Dein Admin richtet deine Postfächer ein.</span></div>
    </div>
  </div>

  <div v-else class="content mail" :class="{ reading: mail.reading && (mail.open || mail.cur) }" @click="closeMenus">
    <div v-if="drawer" class="drawerscrim" @click="drawer = false"></div>
    <div class="side mailside" :class="{ open: drawer }" data-tour="folders">
      <div class="folders">
        <div v-for="f in sysFolders" :key="f.path" class="frow" :class="{ on: mail.folder === f.path, drop: dropOn === f.path }" @click="pickFolder(f.path)"
          @dragover.prevent="drag && f.special !== 'dr' && f.special !== 'se' && (dropOn = f.path)" @dragleave="dropOn = null" @drop.prevent="drop(f.path)">
          <Icon :name="SPECIAL[f.special][1]" /><span class="n">{{ SPECIAL[f.special][0] }}</span>
          <span v-if="f.special === 'in' && f.unread" class="badge acc">{{ f.unread }}</span>
          <span v-else-if="f.special === 'dr' && f.total" class="badge">{{ f.total }}</span>
        </div>
        <div class="fhead"><button type="button" class="fh" @click.stop="ownOpen = !ownOpen"><Icon :name="ownOpen ? 'chev' : 'next'" /> Eigene Ordner</button><IconButton v-if="acc.manage" icon="plus" title="Neuer Ordner" class="sm" @click.stop="startNewFolder()" /></div>
        <template v-if="ownOpen">
          <template v-for="f in ownFolders" :key="f.path">
            <div v-if="renaming === f.path" class="frow edit" :style="{ paddingLeft: 10 + depth(f.path) * 22 + 'px' }"><Icon name="move" /><input id="renameInp" v-model="renameVal" class="inp rn" @keydown.enter="finishRename(true)" @keydown.esc="finishRename(false)" @blur="finishRename(true)" @click.stop /></div>
            <div v-else class="frow" :class="{ on: mail.folder === f.path, hasmenu: fmenu === f.path, drop: dropOn === f.path }" :style="{ paddingLeft: 10 + depth(f.path) * 22 + 'px' }" @click="pickFolder(f.path)"
              @dragover.prevent="drag && (dropOn = f.path)" @dragleave="dropOn = null" @drop.prevent="drop(f.path)">
              <Icon name="move" /><span class="n">{{ f.name }}</span><span v-if="f.unread" class="badge">{{ f.unread }}</span>
              <IconButton v-if="acc.manage" icon="dots" title="Ordner bearbeiten" class="sm fmore" @click.stop="fmenu = fmenu === f.path ? null : f.path" />
              <div v-if="fmenu === f.path" class="menu" style="right:0;top:calc(100% + 2px);min-width:200px" @click.stop>
                <button type="button" @click="startRename(f.path)"><Icon name="pen" /> Umbenennen</button>
                <button v-if="depth(f.path) === 0" type="button" @click="startNewFolder(f.path)"><Icon name="plus" /> Unterordner anlegen …</button>
                <hr><button type="button" style="color:var(--danger)" @click="askDelFolder(f.path)"><Icon name="trash" /> Löschen …</button>
              </div>
            </div>
          </template>
        </template>
      </div>
      <div class="switcher" title="Konto wechseln" data-tour="accounts" @click.stop="acctMenu = !acctMenu">
        <span class="avatar" :style="accFace(acc)">{{ acc.name[0] }}<i v-if="anyErr" class="swdot err"></i><i v-else-if="others" class="swdot"></i></span>
        <div class="a"><b>{{ acc.name }} <span v-if="acc.shared" class="lockic" title="Gemeinsames Postfach"><Icon name="people" /></span></b><small>{{ acc.address }}</small></div>
        <Icon name="up" />
        <div v-if="acctMenu" class="menu" style="left:0;right:0;bottom:calc(100% + 6px)" @click.stop>
          <template v-for="(a, i) in mail.accounts" :key="a.id">
            <template v-if="a.shared && !mail.accounts[i - 1]?.shared"><hr v-if="i > 0"><div class="msh">Gemeinsam</div></template>
            <button type="button" @click="pickAccount(a.id)"><span class="avatar sm" :style="accFace(a)">{{ a.name[0] }}</span><span style="flex:1;min-width:0"><b>{{ a.name }}</b> <span v-if="a.shared" class="lockic"><Icon name="people" /></span><br><span class="small" :class="a.error ? 'errtxt' : 'muted'">{{ a.error ? 'Anmeldung fehlgeschlagen' : a.address }}</span></span><Icon v-if="a.id === mail.acct" name="check" /><span v-else-if="a.unread" class="badge acc">{{ a.unread }}</span></button>
          </template>
          <template v-if="state.me.role === 'admin'"><hr><button type="button" @click="acctMenu = false; $router.push('/einstellungen/postfaecher')"><Icon name="gear" /> Postfächer verwalten</button></template>
        </div>
      </div>
    </div>

    <div class="list">
      <div v-if="mail.error" class="errbar"><Icon name="spam" /><div class="w"><b>Anmeldung bei {{ acc.address.split('@')[1] }} fehlgeschlagen</b><small>{{ state.me.role === 'admin' ? 'Neue Mails kommen gerade nicht an. Prüf das Passwort unter Postfächer.' : 'Neue Mails kommen gerade nicht an. Bitte sag deinem Admin Bescheid.' }}</small></div><RouterLink v-if="state.me.role === 'admin'" to="/einstellungen/postfaecher" class="btn">Beheben</RouterLink></div>
      <template v-else>
        <div v-if="compact && mail.sel.length" class="lhead selbar" @click.stop>
          <IconButton icon="x" title="Auswahl aufheben" @click="mail.sel = []" />
          <span>{{ mail.sel.length }} ausgewählt</span>
          <IconButton icon="mail" :title="threadsBy(mail.sel).some((t) => t.unreadCount) ? 'Als gelesen markieren' : 'Als ungelesen markieren'" @click="doAct(threadsBy(mail.sel).some((t) => t.unreadCount) ? 'read' : 'unread')" />
          <span class="tbwrap"><IconButton icon="move" title="Verschieben nach" @click="rmove = !rmove" /><div v-if="rmove" class="menu sub" style="right:0;left:auto"><button v-for="f in moveTargets" :key="f.path" type="button" @click="doAct('move', mail.sel, f.path)"><Icon :name="f.special ? SPECIAL[f.special][1] : 'move'" :style="{ marginLeft: depth(f.path) * 16 + 'px' }" />{{ folderName(f) }}</button></div></span>
          <IconButton icon="archive" title="Archivieren" @click="doAct('archive')" />
          <IconButton v-if="role === 'sp'" icon="inbox" title="Kein Spam" @click="doAct('inbox')" /><IconButton v-else icon="spam" title="Als Spam markieren" @click="doAct('spam')" />
          <IconButton icon="trash" :title="role === 'tr' ? 'Endgültig löschen' : 'Löschen'" @click="doDelete()" />
        </div>
        <div v-else class="lhead">
          <span>{{ mail.q ? `${shown} Treffer` : mail.filter === 'all' ? `${shown} ${shown === 1 ? 'Unterhaltung' : 'Unterhaltungen'}${fUnread ? ` · ${fUnread} ungelesen` : ''}` : `${FILTERS[mail.filter][0]} · ${mail.threads.length}` }}</span>
          <IconButton v-if="mail.filter !== 'all'" icon="x" title="Filter aufheben" @click.stop="setFilter('all')" />
          <span style="position:relative"><IconButton icon="dots" title="Anzeigen und sortieren" @click.stop="lmenu = !lmenu" />
            <div v-if="lmenu" class="menu" style="right:0;top:38px;min-width:240px" @click.stop>
              <div class="msh">Anzeigen</div>
              <button v-for="(v, k) in FILTERS" v-show="k !== 'open' || acc.shared" :key="k" type="button" @click="setFilter(k as string)"><span class="mchk"><Icon v-if="mail.filter === k" name="check" /></span>{{ v[0] }}</button>
              <hr><div class="msh">Sortieren</div>
              <button type="button" @click="mail.sort = 'new'; lmenu = false"><span class="mchk"><Icon v-if="mail.sort === 'new'" name="check" /></span>Neueste zuerst</button>
              <button type="button" @click="mail.sort = 'old'; lmenu = false"><span class="mchk"><Icon v-if="mail.sort === 'old'" name="check" /></span>Älteste zuerst</button>
              <hr><button type="button" :disabled="!mail.threads.some((t) => t.unreadCount)" @click="readAll"><span class="mchk act"><Icon name="mail" /></span>Alle als gelesen markieren</button>
              <button v-if="role === 'tr' || role === 'sp'" type="button" class="danger" :disabled="!mail.total" @click="lmenu = false; dlg = 'empty'"><span class="mchk act"><Icon name="trash" /></span>{{ role === 'tr' ? 'Papierkorb leeren …' : 'Spam leeren …' }}</button>
            </div>
          </span>
        </div>
        <div v-if="!mail.threads.length && !mail.loading" class="empty"><Icon :name="mail.q ? 'search' : empty[0]" /><b>{{ mail.q ? 'Keine Treffer' : empty[1] }}</b></div>
        <div v-for="t in sorted" :key="t.thread" class="mrow" :class="{ unread: t.unreadCount, sel: mail.sel.includes(t.thread), on: !mail.sel.length && (t.thread === mail.cur || ctx?.ids.includes(t.thread)), dragging: drag?.includes(t.thread) }"
          draggable="true" @click="open(t)" @contextmenu="onCtx($event, t)" @dragstart="dragStart($event, t)" @dragend="drag = null; dropOn = null">
          <span class="avatar sm" :class="{ picked: mail.sel.includes(t.thread) }" :style="mail.sel.includes(t.thread) ? {} : (role === 'se' || role === 'dr' ? { background: colorFor(t.to[0]?.name || t.to[0]?.addr || '?') } : faceStyle(t.fromAddr, null, t.from))" title="Auswählen" @click.stop="toggleSel(t.thread)"><Icon v-if="mail.sel.includes(t.thread)" name="check" /><template v-else>{{ (role === 'se' || role === 'dr' ? (t.to[0]?.name || t.to[0]?.addr || '?') : t.from)[0]?.toUpperCase() }}</template></span>
          <div class="mc">
            <div class="l1"><span class="from">{{ role === 'se' || role === 'dr' ? 'An: ' + (t.to.map((x) => x.name || x.addr).join(', ') || '—') : t.from }} <span v-if="t.count > 1" class="badge">{{ t.count }}</span></span><Icon v-if="t.att" name="clip" /><time>{{ shortDate(t.date) }}</time><span v-if="t.unreadCount" class="ud"></span></div>
            <div class="subj">{{ t.subject || '(Ohne Betreff)' }}</div>
            <div v-if="acc.shared" class="mstl"><span class="mst" :class="stOf(t).status"><i v-if="team(stOf(t).by ?? stOf(t).live)" :style="avStyle(team(stOf(t).by ?? stOf(t).live))">{{ team(stOf(t).by ?? stOf(t).live)!.name[0] }}</i><Icon v-if="stOf(t).status === 'answered'" name="check" />{{ ST_MAIL[stOf(t).status] }}{{ team(stOf(t).by ?? stOf(t).live) ? ' · ' + (stOf(t).by === state.me.id ? 'du' : memberName(stOf(t).by ?? stOf(t).live)) : '' }}</span></div>
          </div>
        </div>
        <div v-if="mail.total > mail.perPage" class="pager">
          <IconButton icon="prev" title="Neuere" :disabled="mail.page <= 1" @click.stop="page(-1)" />
          <span class="small muted">{{ (mail.page - 1) * mail.perPage + 1 }}–{{ Math.min(mail.total, mail.page * mail.perPage) }} von {{ mail.total }}</span>
          <IconButton icon="next" title="Ältere" :disabled="mail.page * mail.perPage >= mail.total" @click.stop="page(1)" />
        </div>
      </template>
    </div>

    <div v-if="mail.sel.length > 1 && !compact" class="reader"><div class="multi">
      <div class="stack"><span></span><span></span><span><Icon name="mail" /></span></div>
      <b>{{ mail.sel.length }} Unterhaltungen ausgewählt</b>
      <div class="mgrid">
        <button type="button" class="btn" @click="doAct(threadsBy(mail.sel).some((t) => t.unreadCount) ? 'read' : 'unread')"><Icon name="mail" /> {{ threadsBy(mail.sel).some((t) => t.unreadCount) ? 'Als gelesen markieren' : 'Als ungelesen markieren' }}</button>
        <span class="hassub up"><button type="button" class="btn"><Icon name="move" /> Verschieben nach</button><div class="menu sub"><button v-for="f in moveTargets" :key="f.path" type="button" @click="doAct('move', mail.sel, f.path)"><Icon :name="f.special ? SPECIAL[f.special][1] : 'move'" :style="{ marginLeft: depth(f.path) * 16 + 'px' }" />{{ folderName(f) }}</button></div></span>
        <button type="button" class="btn" @click="doAct('archive')"><Icon name="archive" /> Archivieren</button>
        <button v-if="role === 'sp'" type="button" class="btn" @click="doAct('inbox')"><Icon name="inbox" /> Kein Spam</button><button v-else type="button" class="btn" @click="doAct('spam')"><Icon name="spam" /> Als Spam markieren</button>
        <button type="button" class="btn dest" @click="doDelete()"><Icon name="trash" /> {{ role === 'tr' ? 'Endgültig löschen …' : 'Löschen' }}</button>
      </div>
      <button type="button" class="btn flat" @click="mail.sel = []">Auswahl aufheben</button>
    </div></div>

    <div v-else-if="mail.open && curThread" class="reader">
      <div class="rtool" @click.stop>
        <IconButton v-if="compact" icon="back" title="Zurück" @click="back" />
        <IconButton icon="reply" title="Antworten" :disabled="lockedByOther" @click="compose('reply')" />
        <IconButton v-if="replyOthers.length" icon="replyall" title="Allen antworten" :disabled="lockedByOther" @click="compose('replyall')" />
        <IconButton icon="forward" title="Weiterleiten" @click="compose('forward')" />
        <IconButton v-if="acc.shared" icon="check" title="Erledigt" @click="doAct('archive')" /><IconButton v-else icon="archive" title="Archivieren" @click="doAct('archive')" />
        <span class="tbwrap"><IconButton icon="move" title="Verschieben nach" @click="rmove = !rmove" /><div v-if="rmove" class="menu sub"><button v-for="f in moveTargets" :key="f.path" type="button" @click="doAct('move', ids(), f.path)"><Icon :name="f.special ? SPECIAL[f.special][1] : 'move'" :style="{ marginLeft: depth(f.path) * 16 + 'px' }" />{{ folderName(f) }}</button><template v-if="acc.manage && senderOf(curThread)"><hr><button type="button" @click="ruleFor(senderOf(curThread))"><Icon name="repeat" />Immer so einsortieren …</button></template></div></span>
        <IconButton v-if="role === 'sp'" icon="inbox" title="Kein Spam" @click="doAct('inbox')" /><IconButton v-else icon="spam" title="Als Spam markieren" @click="doAct('spam')" />
        <IconButton icon="trash" :title="role === 'tr' ? 'Endgültig löschen' : 'Löschen'" @click="doDelete()" />
        <span style="flex:1"></span>
        <IconButton icon="print" title="Drucken" @click="print" />
      </div>
      <div class="rhead"><h2>{{ curThread.subject || '(Ohne Betreff)' }}</h2><span class="small muted">{{ mail.open.messages.length > 1 ? mail.open.messages.length + ' Nachrichten · ' : '' }}{{ acc.shared ? 'Gemeinsames Postfach ' : 'Konto ' }}{{ acc.name }}</span></div>
      <template v-if="acc.shared && mail.open.state">
        <div v-if="mail.open.state.takenFrom === state.me.id && mail.open.state.lockedBy && mail.open.state.lockedBy !== state.me.id && mail.open.state.status !== 'answered'" class="lockbar"><span class="avatar sm" :style="avStyle(team(mail.open.state.lockedBy))">{{ team(mail.open.state.lockedBy)?.name[0] }}</span><div class="w"><b>{{ memberName(mail.open.state.lockedBy) }} hat deine Antwort übernommen</b><small>Dein Entwurf liegt weiter unter Entwürfe.</small></div></div>
        <div v-else-if="lockedByOther" class="lockbar live"><span class="avatar sm" :style="avStyle(team(mail.open.state.live))">{{ team(mail.open.state.live)?.name[0] }}</span><div class="w"><b>{{ memberName(mail.open.state.live) }} antwortet gerade</b><small>Du kannst antworten, sobald {{ memberName(mail.open.state.live) }} fertig ist.</small></div><span class="pulse"></span></div>
        <div v-else-if="draftOther" class="lockbar"><span class="avatar sm" :style="avStyle(team(draftOther.by))">{{ team(draftOther.by)?.name[0] }}</span><div class="w"><b>{{ memberName(draftOther.by) }} hat eine Antwort angefangen</b><small>Entwurf von {{ when(draftOther.since) }}. Übernimmst du, bekommt {{ memberName(draftOther.by) }} einen Hinweis.</small></div><button type="button" class="btn" @click="takeover">Übernehmen</button></div>
        <div v-else-if="mail.open.state.status === 'answered'" class="lockbar ok"><span class="avatar sm" :style="avStyle(team(mail.open.state.by))">{{ team(mail.open.state.by)?.name[0] }}</span><div class="w"><b>{{ mail.open.state.by === state.me.id ? 'Du hast' : memberName(mail.open.state.by) + ' hat' }} geantwortet</b><small>{{ lastSent ? longDate(lastSent.date) : '' }}</small></div></div>
        <div v-else-if="mail.open.state.status === 'done'" class="lockbar ok"><span class="avatar sm" :style="avStyle(team(mail.open.state.by))">{{ team(mail.open.state.by)?.name[0] }}</span><div class="w"><b>Erledigt</b><small>{{ mail.open.state.by ? 'von ' + memberName(mail.open.state.by) : '' }}</small></div></div>
        <div v-else class="lockbar open"><span class="avatar sm" style="background:var(--fill-2);color:var(--muted)"><Icon name="inbox" /></span><div class="w"><b>Offen</b><small>Noch niemand hat geantwortet.</small></div></div>
      </template>
      <div v-if="mail.open.blocked && !mail.images && !mail.open.trusted" class="imgblock"><Icon name="image" /> <span style="flex:1">Externe Bilder wurden blockiert.</span><button type="button" class="btn" @click="loadImages">Bilder laden</button><button type="button" class="btn" @click="trust">Bei diesem Absender immer</button></div>
      <div v-for="(m, i) in mail.open.messages" :key="m.folder + m.uid" class="msg" :class="{ closed: !msgOpen(i) }">
        <div class="mh" @click="openIdx = i">
          <span class="avatar" :style="faceStyle(m.fromAddr, m.sentBy, m.from)">{{ m.from[0]?.toUpperCase() }}</span>
          <div class="w"><div class="mhl"><b>{{ m.from }}</b><span v-if="m.sentBy" class="sentby"><Icon name="people" /> über {{ acc.name }}</span><span class="small muted">{{ longDate(m.date) }}</span></div>
            <small>{{ msgOpen(i) ? m.fromAddr + ' · an ' + (m.to.map((x) => x.addr).join(', ') || acc.address) : '' }}</small></div>
        </div>
        <div v-if="msgOpen(i)" class="mb"><MessageFrame :acct="mail.acct" :folder="m.folder" :uid="m.uid" :images="mail.images" /></div>
      </div>
      <div v-if="files.length" class="atts">
        <div v-for="x in files" :key="x.m.uid + '-' + x.a.index" class="att"><Icon :name="x.a.mime.startsWith('image/') ? 'image' : 'doc'" /><div class="w" :title="x.a.name"><b>{{ x.a.name }}</b><small>{{ kb(x.a.size) }}</small></div><IconButton icon="eye" title="Ansehen" @click="download(x.a, x.m, true)" /><IconButton icon="download" title="Herunterladen" @click="download(x.a, x.m)" /></div>
        <button v-if="files.length > 1" type="button" class="btn flat attall" @click="downloadAll"><Icon name="download" /> Alle herunterladen</button>
      </div>
    </div>
    <div v-else class="reader"><div class="empty"><Icon name="mail" /><b>Keine Unterhaltung ausgewählt</b></div></div>

    <button v-if="narrow && !mail.reading" type="button" class="fab" title="Neue E-Mail" aria-label="Neue E-Mail" @click="compose('new')"><Icon name="plus" /></button>
  </div>

  <Teleport to="body"><div v-if="ctx" class="menu ctx" :class="{ flip: ctx.x > ctxW - 480, low: ctx.y > ctxH / 2 }" :style="{ left: ctx.x + 'px', top: ctx.y + 'px' }" @click.stop>
    <div v-if="ctx.ids.length > 1" class="msh">{{ ctx.ids.length }} Unterhaltungen</div>
    <template v-else>
      <button type="button" @click="ctxCompose('reply')"><Icon name="reply" /><span>Antworten</span></button>
      <button type="button" @click="ctxCompose('replyall')"><Icon name="replyall" /><span>Allen antworten</span></button>
      <button type="button" @click="ctxCompose('forward')"><Icon name="forward" /><span>Weiterleiten</span></button>
      <hr>
    </template>
    <button type="button" @click="doAct(ctxUnread ? 'read' : 'unread', ctx.ids)"><Icon name="mail" /><span>{{ ctxUnread ? 'Als gelesen markieren' : 'Als ungelesen markieren' }}</span></button>
    <hr>
    <div class="hassub"><button type="button"><Icon name="move" /><span>Verschieben nach</span><Icon name="next" /></button><div class="menu sub"><button v-for="f in moveTargets" :key="f.path" type="button" @click="doAct('move', ctx.ids, f.path)"><Icon :name="f.special ? SPECIAL[f.special][1] : 'move'" :style="{ marginLeft: depth(f.path) * 16 + 'px' }" />{{ folderName(f) }}</button><template v-if="acc.manage && ctx.ids.length === 1 && senderOf(threadsBy(ctx.ids)[0])"><hr><button type="button" @click="ruleFor(senderOf(threadsBy(ctx.ids)[0]))"><Icon name="repeat" />Immer so einsortieren …</button></template></div></div>
    <button type="button" @click="doAct('archive', ctx.ids)"><Icon name="archive" /><span>Archivieren</span></button>
    <button v-if="role === 'sp'" type="button" @click="doAct('inbox', ctx.ids)"><Icon name="inbox" /><span>Kein Spam</span></button><button v-else type="button" @click="doAct('spam', ctx.ids)"><Icon name="spam" /><span>Als Spam markieren</span></button>
    <hr><button type="button" class="danger" @click="doDelete(ctx.ids)"><Icon name="trash" /><span>{{ role === 'tr' ? 'Endgültig löschen …' : 'Löschen' }}</span></button>
  </div></Teleport>

  <ComposeDialog v-if="mail.compose && acc" @close="closeCompose" @sent="onSent" />

  <AppDialog v-if="dlg === 'newfolder'" title="Neuer Ordner" action="Anlegen" :disabled="!newFolder.name.trim()" @close="dlg = null" @act="folderOk">
    <label class="field"><span>Name</span><input v-model="newFolder.name" class="inp" autofocus @keydown.enter="folderOk" /></label>
    <label class="field"><span>Ablegen in</span><select v-model="newFolder.parent" class="inp"><option value="">Eigene Ordner</option><option v-for="f in ownFolders.filter((x) => depth(x.path) === 0)" :key="f.path" :value="f.path">{{ f.name }}</option></select></label>
  </AppDialog>
  <AppDialog v-if="dlg === 'delfolder' && delInfo.f" :title="`„${delInfo.f.name}“ löschen?`" confirm danger action="Löschen" :busy="busy" @close="dlg = null" @act="delFolderOk">
    <p style="margin-top:0">Der Ordner{{ delInfo.subs.length ? ` und ${delInfo.subs.length === 1 ? 'sein Unterordner „' + delInfo.subs[0].name + '“ werden' : 'seine ' + delInfo.subs.length + ' Unterordner werden'}` : ' wird' }} gelöscht, auch in deinen anderen Mail-Apps.</p>
    <p class="small muted" style="margin:0">{{ delInfo.n ? `${delInfo.n === 1 ? 'Die Mail darin wandert' : `Die ${delInfo.n} Mails darin wandern`} vorher in den Papierkorb. Von dort lassen sie sich zurückholen, bis der Papierkorb geleert wird.` : 'Der Ordner ist leer.' }}</p>
  </AppDialog>
  <AppDialog v-if="dlg === 'purge'" title="Endgültig löschen?" confirm danger action="Endgültig löschen" :busy="busy" @close="dlg = null" @act="purgeOk">
    <p style="margin:0">{{ purge.length === 1 ? 'Die Mail wird' : `${purge.length} Mails werden` }} endgültig gelöscht, auch in deinen anderen Mail-Apps. Das lässt sich nicht rückgängig machen.</p>
  </AppDialog>
  <AppDialog v-if="dlg === 'empty'" :title="role === 'tr' ? 'Papierkorb leeren?' : 'Spam leeren?'" confirm danger :action="role === 'tr' ? 'Papierkorb leeren' : 'Spam leeren'" :busy="busy" @close="dlg = null" @act="emptyOk">
    <p style="margin:0">{{ mail.total === 1 ? 'Die Mail darin wird' : `Alle ${mail.total} Mails darin werden` }} endgültig gelöscht, auch in deinen anderen Mail-Apps. Das lässt sich nicht rückgängig machen.</p>
  </AppDialog>
</template>
