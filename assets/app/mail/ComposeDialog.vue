<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import { api, state, toast } from '../api'
import { account, addrLine, mail, type Msg } from './store'
import { suggest, type Suggestion } from './suggest'

// Ein Fenster für neue Mail, Antworten, Allen antworten, Weiterleiten und Entwürfe
const emit = defineEmits<{ close: []; sent: [] }>()
const c = mail.compose!
const acc = account()
const src = c.src
const msgs = src?.messages ?? []
const last: Msg | undefined = msgs[msgs.length - 1]
const re = c.mode === 'reply' || c.mode === 'replyall'
const title = { new: 'Neue E-Mail', reply: 'Antworten', replyall: 'Allen antworten', forward: 'Weiterleiten', draft: 'Entwurf' }[c.mode]
const esc = (s: string) => s.replace(/[&<>"]/g, (x) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[x]!)
const mine = mail.accounts.map((a) => a.address)

const to = ref(c.to ? c.to + ', ' : ''), cc = ref(''), bcc = ref('')
const showCc = ref(false), showBcc = ref(false)
const subject = ref(c.subject ?? '')
const files = ref<{ id: string; name: string; size: number; up?: boolean; fwd?: number }[]>(c.mode === 'forward' && last ? msgs.flatMap((m) => (m === last ? m.attachments.filter((a) => !a.inline) : [])).map((a) => ({ id: '', name: a.name, size: a.size, fwd: a.index })) : [])
const editor = ref<HTMLDivElement>()
const busy = ref(false)
const saved = ref<string | null>(null)
const draftUid = ref<number | undefined>(c.draftUid)
const dirty = ref(false)
const err = ref('')

if (last) {
  const base = last.subject.replace(/^((re|aw|wg|fw|fwd)\s*:\s*)+/i, '')
  if (re) {
    // Antwort auf eine eigene gesendete Mail geht an deren Empfänger
    const fromMe = mine.includes(last.fromAddr)
    to.value = fromMe ? last.to.map(addrLine).join(', ') : addrLine({ name: last.from, addr: last.fromAddr })
    subject.value = 'Re: ' + base
  }
  if (c.mode === 'replyall') {
    const seen = new Map<string, string>()
    msgs.forEach((m) => [{ name: m.from, addr: m.fromAddr }, ...m.to, ...m.cc].forEach((x) => { if (x.addr && x.addr !== last.fromAddr && !mine.includes(x.addr)) seen.set(x.addr, x.name) }))
    if (seen.size) { showCc.value = true; cc.value = [...seen].map(([addr, name]) => addrLine({ name, addr })).join(', ') }
  }
  if (c.mode === 'forward') subject.value = 'WG: ' + base
  if (c.mode === 'draft') { subject.value = last.subject; to.value = last.to.map(addrLine).join(', '); if (last.cc.length) { showCc.value = true; cc.value = last.cc.map(addrLine).join(', ') } }
}

// Inhalt: Signatur, darunter das Zitat
async function quoteHtml(): Promise<string> {
  if (!last || c.mode === 'new') return ''
  const body = await fetch(`/api/mail/${acc.id}/body?folder=${encodeURIComponent(last.folder)}&uid=${last.uid}`, { credentials: 'same-origin' }).then((r) => r.text())
  const inner = new DOMParser().parseFromString(body, 'text/html').body.innerHTML
  if (c.mode === 'draft') return inner
  // Abstand und Linie stehen direkt am Zitat, damit sie auch beim Empfänger ankommen
  const head = `<br><br>${sig() ? sig() + '<br><br>' : ''}`
  if (re) return `${head}<div>Am ${esc(quoteDate(last.date))} schrieb ${esc(last.from)}:</div><blockquote class="quote" style="${QUOTE}">${inner}</blockquote>`
  return `${head}<div>———— Weitergeleitete Nachricht ————<br>Von: ${esc(last.from)} &lt;${esc(last.fromAddr)}&gt;<br>Betreff: ${esc(last.subject)}</div><blockquote class="quote" style="${QUOTE}">${inner}</blockquote>`
}
const QUOTE = 'margin:8px 0 0;padding:0 0 0 12px;border-left:3px solid #d6d4cf;color:#76746e'
const quoteDate = (iso: string) => { const d = new Date(iso); return `${d.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' })} um ${d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })}` }
const sig = () => (acc.signature.trim() ? `--<br>${esc(acc.signature).replace(/\n/g, '<br>')}` : '')

let beat = 0, autosave = 0
onMounted(async () => {
  const q = await quoteHtml()
  editor.value!.innerHTML = c.mode === 'new' ? (c.html ?? '') + (sig() ? `<br><br>${sig()}` : '') : q
  await nextTick()
  if (re || c.mode === 'draft' || c.to) { if (c.to) document.getElementById('subjInp')?.focus(); else focusStart() } else document.getElementById('toInp')?.focus()
  if (acc.shared && src && re) {
    try { await api('POST', `/api/mail/${acc.id}/lock`, { thread: src.thread }) } catch (e: any) { toast(e.message); emit('close'); return }
    beat = window.setInterval(() => api('POST', `/api/mail/${acc.id}/lock`, { thread: src.thread, mode: 'beat' }).catch(() => {}), 30000)
  }
  autosave = window.setInterval(() => { if (dirty.value && !busy.value) saveDraft() }, 8000)
})
onUnmounted(() => { window.clearInterval(beat); window.clearInterval(autosave) })
function focusStart() { const el = editor.value!; el.focus(); const r = document.createRange(); r.setStart(el, 0); r.collapse(true); const s = getSelection(); s?.removeAllRanges(); s?.addRange(r) }

const list = (s: string) => s.split(/,(?=(?:[^"]*"[^"]*")*[^"]*$)/).map((x) => x.trim()).filter(Boolean)
const payload = () => ({ to: list(to.value), cc: showCc.value ? list(cc.value) : [], bcc: showBcc.value ? list(bcc.value) : [], subject: subject.value, html: editor.value?.innerHTML ?? '', attachments: files.value.filter((f) => !f.up && f.fwd == null).map((f) => f.id) })

async function saveDraft() {
  dirty.value = false
  try {
    const r = await api<{ uid: number | null }>('POST', `/api/mail/${acc.id}/draft`, { ...payload(), uid: draftUid.value, thread: acc.shared && src ? src.thread : undefined })
    draftUid.value = r.uid ?? undefined
    saved.value = new Date().toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })
  } catch { dirty.value = true }
}

async function send() {
  err.value = ''
  if (!list(to.value).length) { err.value = 'Bitte gib mindestens einen Empfänger an.'; return }
  if (files.value.some((f) => f.up)) { err.value = 'Bitte warte, bis alle Anhänge hochgeladen sind.'; return }
  if (!subject.value.trim() && !confirm('Ohne Betreff senden?')) return
  busy.value = true
  try {
    const p = payload()
    const r = await api<{ sent: boolean; error?: string }>('POST', `/api/mail/${acc.id}/send`, {
      ...p, inReplyTo: re && last ? last.messageId : undefined, references: re && last ? [...last.references, last.messageId] : undefined, thread: acc.shared && src ? src.thread : undefined,
      forward: c.mode === 'forward' && last ? { folder: last.folder, uid: last.uid, index: files.value.filter((f) => f.fwd != null).map((f) => f.fwd) } : undefined,
    })
    if (draftUid.value) api('DELETE', `/api/mail/${acc.id}/draft?uid=${draftUid.value}`).catch(() => {})
    window.clearInterval(beat); window.clearInterval(autosave)
    toast(r.sent ? 'Gesendet' : r.error!)
    emit('sent'); emit('close')
  } catch (e: any) { err.value = e.message } finally { busy.value = false }
}

async function discard() {
  window.clearInterval(beat); window.clearInterval(autosave)
  if (acc.shared && src && re) api('POST', `/api/mail/${acc.id}/lock`, { thread: src.thread, mode: 'unlock' }).catch(() => {})
  if (dirty.value || draftUid.value) {
    if (dirty.value) await saveDraft()
    toast('Als Entwurf gespeichert')
    emit('sent')
  }
  emit('close')
}

// Anhänge (bis 25 MB je Datei)
const fileInp = ref<HTMLInputElement>()
async function addFiles(list: FileList | null) {
  for (const f of Array.from(list ?? [])) {
    if (f.size > 25 * 1024 * 1024) { toast(`„${f.name}“ ist größer als 25 MB.`); continue }
    const item = ref({ id: '', name: f.name, size: f.size, up: true })
    files.value.push(item.value)
    const fd = new FormData(); fd.append('file', f)
    const res = await fetch('/api/mail/upload', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Workspace': '1' } })
    const j = await res.json().catch(() => ({}))
    const x = files.value.find((y) => y === item.value || (y.up && y.name === f.name))
    if (!res.ok || !x) { files.value = files.value.filter((y) => y !== x); toast(j.error || 'Hochladen fehlgeschlagen'); continue }
    x.id = j.id; x.up = false; dirty.value = true
  }
}
const kb = (n: number) => (n > 1e6 ? (n / 1e6).toFixed(1).replace('.', ',') + ' MB' : Math.max(1, Math.round(n / 1e3)) + ' KB')
const total = computed(() => files.value.reduce((a, f) => a + f.size, 0))

// Formatieren
function fmt(cmd: string) { editor.value?.focus(); if (cmd === 'link') { const u = prompt('Adresse des Links'); if (u && /^(https?:|mailto:)/i.test(u.trim())) document.execCommand('createLink', false, u.trim()) } else document.execCommand(cmd); dirty.value = true }
function onPaste(e: ClipboardEvent) {
  // Nur Text und einfache Formatierung übernehmen
  const html = e.clipboardData?.getData('text/html')
  if (!html) return
  e.preventDefault()
  const doc = new DOMParser().parseFromString(html, 'text/html')
  doc.querySelectorAll('script,style,meta,link,iframe,object').forEach((x) => x.remove())
  doc.querySelectorAll('*').forEach((x) => [...x.attributes].forEach((a) => { if (!['href'].includes(a.name)) x.removeAttribute(a.name) }))
  document.execCommand('insertHTML', false, doc.body.innerHTML)
}

// Vorschläge beim Tippen der Empfänger
const sug = ref<{ k: 'to' | 'cc' | 'bcc'; items: Suggestion[]; i: number } | null>(null)
const fields = { to, cc, bcc }
async function onAddr(k: 'to' | 'cc' | 'bcc') {
  dirty.value = true
  const v = fields[k].value, part = v.split(',').pop()!.trim()
  sug.value = part.length >= 1 ? { k, items: await suggest(part, acc.id), i: 0 } : null
}
function pick(k: 'to' | 'cc' | 'bcc', s: Suggestion) {
  const parts = fields[k].value.split(',').slice(0, -1).map((x) => x.trim()).filter(Boolean)
  fields[k].value = [...parts, addrLine({ name: s.name, addr: s.addr })].join(', ') + ', '
  sug.value = null
  document.getElementById(k + 'Inp')?.focus()
}
function addrKey(e: KeyboardEvent, k: 'to' | 'cc' | 'bcc') {
  const s = sug.value; if (!s || s.k !== k || !s.items.length) return
  if (e.key === 'ArrowDown') { e.preventDefault(); s.i = (s.i + 1) % s.items.length }
  else if (e.key === 'ArrowUp') { e.preventDefault(); s.i = (s.i - 1 + s.items.length) % s.items.length }
  else if (e.key === 'Enter' || e.key === 'Tab') { e.preventDefault(); pick(k, s.items[s.i]) }
  else if (e.key === 'Escape') { e.stopPropagation(); sug.value = null }
}
const avColor = (s: string) => ['#3b82c4', '#2e9d76', '#7a6ff0', '#e8a33d', '#2a9db0', '#c2457a'][[...s].reduce((a, x) => a + x.charCodeAt(0), 0) % 6]
</script>

<template>
  <Teleport to="body">
    <div class="scrim" @keydown.esc="sug ? (sug = null) : discard()">
      <div class="dlg wide compose" role="dialog" aria-modal="true" :aria-label="title">
        <div class="dh"><IconButton icon="x" title="Schließen" @click="discard" /><b>{{ title }}</b><button type="button" class="btn sug" :disabled="busy" @click="send"><Icon name="send" /> Senden</button></div>
        <div class="db" @click="sug = null">
          <p v-if="acc.shared && src && re" class="small muted" style="margin:0 0 12px">Die anderen sehen, dass du antwortest.</p>
          <div class="field"><span>An</span><div class="toline"><input id="toInp" v-model="to" class="inp addr" data-bwignore data-1p-ignore data-lpignore="true" data-form-type="other" placeholder="Name oder Adresse" autocomplete="off" @input="onAddr('to')" @keydown="addrKey($event, 'to')" /><span class="ccbtns"><button v-if="!showCc" type="button" class="ccbtn" title="Kopie an weitere Empfänger" @click="showCc = true"><Icon name="plus" /> Cc</button><button v-if="!showBcc" type="button" class="ccbtn" title="Blindkopie: Empfänger sehen sich gegenseitig nicht" @click="showBcc = true"><Icon name="plus" /> Bcc</button></span>
            <div v-if="sug?.k === 'to' && sug.items.length" class="sugbox"><button v-for="(s, i) in sug.items" :key="s.addr" type="button" :class="{ on: i === sug.i }" @click.stop="pick('to', s)"><span class="avatar sm" :style="{ background: avColor(s.name || s.addr) }">{{ (s.name || s.addr)[0].toUpperCase() }}</span><span class="w"><b>{{ s.name || s.addr }}</b><small>{{ s.addr }}</small></span></button></div></div></div>
          <div v-if="showCc" class="field" style="position:relative"><div class="flabel"><span>Kopie an</span><button type="button" class="link" @click="showCc = false; cc = ''">Entfernen</button></div><input id="ccInp" v-model="cc" class="inp addr" data-bwignore data-1p-ignore data-lpignore="true" data-form-type="other" placeholder="Name oder Adresse" autocomplete="off" @input="onAddr('cc')" @keydown="addrKey($event, 'cc')" />
            <div v-if="sug?.k === 'cc' && sug.items.length" class="sugbox"><button v-for="(s, i) in sug.items" :key="s.addr" type="button" :class="{ on: i === sug.i }" @click.stop="pick('cc', s)"><span class="avatar sm" :style="{ background: avColor(s.name || s.addr) }">{{ (s.name || s.addr)[0].toUpperCase() }}</span><span class="w"><b>{{ s.name || s.addr }}</b><small>{{ s.addr }}</small></span></button></div></div>
          <div v-if="showBcc" class="field" style="position:relative"><div class="flabel"><span>Blindkopie an</span><button type="button" class="link" @click="showBcc = false; bcc = ''">Entfernen</button></div><input id="bccInp" v-model="bcc" class="inp addr" data-bwignore data-1p-ignore data-lpignore="true" data-form-type="other" placeholder="Name oder Adresse" autocomplete="off" @input="onAddr('bcc')" @keydown="addrKey($event, 'bcc')" />
            <div v-if="sug?.k === 'bcc' && sug.items.length" class="sugbox"><button v-for="(s, i) in sug.items" :key="s.addr" type="button" :class="{ on: i === sug.i }" @click.stop="pick('bcc', s)"><span class="avatar sm" :style="{ background: avColor(s.name || s.addr) }">{{ (s.name || s.addr)[0].toUpperCase() }}</span><span class="w"><b>{{ s.name || s.addr }}</b><small>{{ s.addr }}</small></span></button></div>
            <small class="help">Diese Empfänger sehen die anderen nicht.</small></div>
          <label class="field"><span>Betreff</span><input id="subjInp" v-model="subject" class="inp" autocomplete="off" data-bwignore data-1p-ignore data-lpignore="true" @input="dirty = true" /></label>
          <div class="etool"><button type="button" class="ib" title="Fett" @mousedown.prevent="fmt('bold')"><b>B</b></button><button type="button" class="ib" title="Kursiv" @mousedown.prevent="fmt('italic')"><i>I</i></button><button type="button" class="ib" title="Unterstrichen" @mousedown.prevent="fmt('underline')"><u>U</u></button><IconButton icon="list" title="Liste" @mousedown.prevent="fmt('insertUnorderedList')" /><IconButton icon="link" title="Link" @mousedown.prevent="fmt('link')" /><IconButton icon="clip" title="Anhang hinzufügen" @click="fileInp?.click()" /></div>
          <div ref="editor" class="inp editor" contenteditable="true" spellcheck="true" @input="dirty = true" @paste="onPaste" @drop.prevent="addFiles($event.dataTransfer?.files ?? null)"></div>
          <input ref="fileInp" type="file" multiple hidden @change="addFiles(($event.target as HTMLInputElement).files); ($event.target as HTMLInputElement).value = ''" />
          <div v-if="files.length" class="catts"><span v-for="(f, i) in files" :key="i" class="catt"><Icon :name="/\.(png|jpe?g|gif|webp)$/i.test(f.name) ? 'image' : 'doc'" /><b>{{ f.name }}</b><small>{{ f.up ? 'wird hochgeladen …' : kb(f.size) }}</small><IconButton icon="x" title="Anhang entfernen" class="sm" @click="files.splice(i, 1); dirty = true" /></span></div>
          <p v-if="err" class="err" style="margin:8px 0 0">{{ err }}</p>
          <p v-else-if="saved" class="small muted" style="margin:8px 0 0">Entwurf gespeichert · {{ saved }}<template v-if="total > 20e6"> · Anhänge zusammen {{ kb(total) }}</template></p>
        </div>
      </div>
    </div>
  </Teleport>
</template>
