<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { EditorContent, useEditor } from '@tiptap/vue-3'
import StarterKit from '@tiptap/starter-kit'
import Image from '@tiptap/extension-image'
import { TableKit } from '@tiptap/extension-table'
import { Placeholder } from '@tiptap/extensions'
import Icon from '../components/Icon.vue'
import AppDialog from '../components/AppDialog.vue'
import { api, toast } from '../api'

// Formatierter Text für Notizen: Überschriften, Fett, Kursiv, Unterstrichen, Aufzählungen, Links, Bilder, Tabellen
const props = defineProps<{ modelValue: string; readonly?: boolean; noteId: number }>()
const emit = defineEmits<{ 'update:modelValue': [string]; typing: [boolean] }>()

// Schreibt man gerade (Fokus im Text)? Am Handy steht die Formatleiste dann über der Tastatur.
const focused = ref(false)
let blurTimer = 0
function setFocus(on: boolean) {
  window.clearTimeout(blurTimer)
  if (on) { focused.value = true; emit('typing', true); return }
  blurTimer = window.setTimeout(() => { focused.value = false; blocks.value = false; emit('typing', false) }, 120)
}

const editor = useEditor({
  content: props.modelValue,
  editable: !props.readonly,
  extensions: [
    StarterKit.configure({ heading: { levels: [2, 3] }, code: false, codeBlock: false, horizontalRule: false, blockquote: false, strike: false,
      link: { openOnClick: false, autolink: true, defaultProtocol: 'https', protocols: ['mailto'], HTMLAttributes: { target: '_blank', rel: 'noopener noreferrer' } } }),
    Image.configure({ inline: false }),
    TableKit.configure({ table: { resizable: false } }),
    Placeholder.configure({ placeholder: 'Schreib los …' }),
  ],
  editorProps: {
    attributes: { class: 'ntext', 'aria-label': 'Notiz' },
    handlePaste: (_v, e) => { const f = imageFile(e.clipboardData?.files); if (!f) return false; upload(f); return true },
    handleDrop: (_v, e) => { const f = imageFile((e as DragEvent).dataTransfer?.files); if (!f) return false; e.preventDefault(); upload(f); return true },
  },
  onUpdate: ({ editor: ed }) => emit('update:modelValue', ed.isEmpty ? '' : ed.getHTML()),
  onFocus: () => setFocus(true),
  onBlur: () => setFocus(false),
})
// Höhe der Bildschirmtastatur (iOS verschiebt nur den sichtbaren Ausschnitt)
const vv = window.visualViewport
const kb = () => { if (vv) document.documentElement.style.setProperty('--kb', Math.max(0, Math.round(window.innerHeight - vv.height - vv.offsetTop)) + 'px') }
onMounted(() => { vv?.addEventListener('resize', kb); vv?.addEventListener('scroll', kb); kb() })
onBeforeUnmount(() => { vv?.removeEventListener('resize', kb); vv?.removeEventListener('scroll', kb); window.clearTimeout(blurTimer); if (focused.value) emit('typing', false); editor.value?.destroy() })

// Inhalt von außen (andere Notiz, Änderung von jemand anderem) übernehmen, ohne dass das als Änderung zählt
watch(() => props.modelValue, (v) => { const ed = editor.value; if (ed && v !== (ed.isEmpty ? '' : ed.getHTML())) ed.commands.setContent(v || '', { emitUpdate: false }) })
watch(() => props.readonly, (r) => editor.value?.setEditable(!r))
// Sofort fokussieren (nicht erst im nächsten Bild), damit direkt Weitertippen im Text landet
defineExpose({ focus: () => { const ed = editor.value; if (!ed) return; ed.view.focus(); ed.commands.setTextSelection(1) } })

const block = () => { const ed = editor.value; return !ed ? 'p' : ed.isActive('heading', { level: 2 }) ? 'h2' : ed.isActive('heading', { level: 3 }) ? 'h3' : 'p' }
function setBlock(v: string) {
  const c = editor.value?.chain().focus(); if (!c) return
  if (v === 'p') c.setParagraph().run(); else c.setHeading({ level: v === 'h2' ? 2 : 3 }).run()
}

// Link
const ln = ref<null | { url: string }>(null)
function openLink() { const ed = editor.value; if (!ed) return; ln.value = { url: ed.getAttributes('link').href ?? '' } }
function saveLink() {
  const ed = editor.value!, raw = ln.value!.url.trim()
  ln.value = null
  if (!raw) { ed.chain().focus().extendMarkRange('link').unsetLink().run(); return }
  const url = /^(https?:\/\/|mailto:)/i.test(raw) ? raw : raw.includes('@') && !raw.includes('/') ? 'mailto:' + raw : 'https://' + raw
  if (ed.state.selection.empty && !ed.isActive('link')) ed.chain().focus().insertContent({ type: 'text', text: raw, marks: [{ type: 'link', attrs: { href: url } }] }).run()
  else ed.chain().focus().extendMarkRange('link').setLink({ href: url }).run()
}

// Bild: im Browser verkleinert, dann auf den eigenen Server
const picker = ref<HTMLInputElement>()
const uploading = ref(false)
const imageFile = (files?: FileList | null) => [...(files ?? [])].find((f) => /^image\/(jpeg|png|gif|webp)$/.test(f.type)) ?? null
async function shrink(f: File): Promise<string> {
  const read = () => new Promise<string>((res, rej) => { const r = new FileReader(); r.onload = () => res(String(r.result)); r.onerror = rej; r.readAsDataURL(f) })
  if (f.type === 'image/gif' || f.size < 600 * 1024) return read()
  const bmp = await createImageBitmap(f)
  const k = Math.min(1, 2000 / Math.max(bmp.width, bmp.height))
  const c = document.createElement('canvas'); c.width = Math.round(bmp.width * k); c.height = Math.round(bmp.height * k)
  c.getContext('2d')!.drawImage(bmp, 0, 0, c.width, c.height); bmp.close()
  return c.toDataURL(f.type === 'image/png' && k === 1 ? 'image/png' : 'image/jpeg', 0.86)
}
async function upload(f: File) {
  if (uploading.value) return
  uploading.value = true
  try {
    const r = await api<{ src: string }>('POST', `/api/notes/${props.noteId}/images`, { image: await shrink(f) })
    editor.value?.chain().focus().setImage({ src: r.src, alt: f.name.replace(/\.[^.]+$/, '') }).run()
  } catch (e: any) { toast(e.message || 'Dieses Bild lässt sich nicht verwenden.') } finally { uploading.value = false }
}
function picked(e: Event) { const i = e.target as HTMLInputElement; const f = imageFile(i.files); i.value = ''; if (f) upload(f) }

const tb = (cmd: (c: any) => any) => cmd(editor.value!.chain().focus()).run()
// Knöpfe der Leiste nehmen dem Text nicht den Fokus (sonst schließt am Handy die Tastatur)
const keep = (e: MouseEvent) => { if (!(e.target as HTMLElement).closest('select')) e.preventDefault() }
// Handy: „Aa“ zeigt die Absatzarten in derselben Zeile
const blocks = ref(false)
const BLOCKS = [['p', 'Normal'], ['h2', 'Überschrift'], ['h3', 'Unterüberschrift']] as const
function done() { editor.value?.commands.blur(); (document.activeElement as HTMLElement | null)?.blur() }
</script>

<template>
  <div class="ned" :class="{ ro: readonly, typing: focused }">
    <div v-if="editor && !readonly" class="ntools" role="toolbar" aria-label="Formatierung" @mousedown="keep">
      <template v-if="!blocks">
        <select class="inp nblock" :value="block()" aria-label="Absatzart" @change="setBlock(($event.target as HTMLSelectElement).value)">
          <option value="p">Normal</option><option value="h2">Überschrift</option><option value="h3">Unterüberschrift</option>
        </select>
        <button type="button" class="ntb naa" title="Absatzart" @click="blocks = true">Aa</button>
        <span class="nsep"></span>
        <button type="button" class="ntb nb" :class="{ on: editor.isActive('bold') }" title="Fett (Strg+B)" @click="tb((c) => c.toggleBold())">F</button>
        <button type="button" class="ntb ni" :class="{ on: editor.isActive('italic') }" title="Kursiv (Strg+I)" @click="tb((c) => c.toggleItalic())">K</button>
        <button type="button" class="ntb nu" :class="{ on: editor.isActive('underline') }" title="Unterstrichen (Strg+U)" @click="tb((c) => c.toggleUnderline())">U</button>
        <span class="nsep"></span>
        <button type="button" class="ntb" :class="{ on: editor.isActive('bulletList') }" title="Aufzählung" @click="tb((c) => c.toggleBulletList())"><Icon name="list" /></button>
        <button type="button" class="ntb" :class="{ on: editor.isActive('orderedList') }" title="Nummerierte Liste" @click="tb((c) => c.toggleOrderedList())"><Icon name="olist" /></button>
        <span class="nsep"></span>
        <button type="button" class="ntb" :class="{ on: editor.isActive('link') }" title="Link" @click="openLink"><Icon name="link" /></button>
        <button type="button" class="ntb" title="Bild" :disabled="uploading" @click="picker?.click()"><span v-if="uploading" class="spin"></span><Icon v-else name="image" /></button>
        <button type="button" class="ntb" :class="{ on: editor.isActive('table') }" title="Tabelle" @click="tb((c) => c.insertTable({ rows: 3, cols: 3, withHeaderRow: true }))"><Icon name="table" /></button>
        <span class="nfill"></span>
        <button type="button" class="ndone" @click="done">Fertig</button>
      </template>
      <template v-else>
        <button v-for="[v, l] in BLOCKS" :key="v" type="button" class="nbk" :class="{ on: block() === v }" @click="setBlock(v); blocks = false">{{ l }}</button>
        <span class="nfill"></span>
        <button type="button" class="ntb" title="Zurück" @click="blocks = false"><Icon name="x" /></button>
      </template>
      <input ref="picker" type="file" accept="image/jpeg,image/png,image/gif,image/webp" hidden @change="picked">
    </div>
    <div v-if="editor && !readonly && editor.isActive('table')" class="ntools nttable" role="toolbar" aria-label="Tabelle">
      <button type="button" class="btn sm" @click="tb((c) => c.addRowAfter())">Zeile einfügen</button>
      <button type="button" class="btn sm" @click="tb((c) => c.addColumnAfter())">Spalte einfügen</button>
      <button type="button" class="btn sm" @click="tb((c) => c.deleteRow())">Zeile löschen</button>
      <button type="button" class="btn sm" @click="tb((c) => c.deleteColumn())">Spalte löschen</button>
      <button type="button" class="btn sm dest" @click="tb((c) => c.deleteTable())">Tabelle löschen</button>
    </div>
    <EditorContent :editor="editor" class="nedc" />
  </div>

  <AppDialog v-if="ln" title="Link" action="Übernehmen" @close="ln = null" @act="saveLink">
    <label class="field" style="margin-bottom:0"><span>Adresse</span><input v-model="ln.url" class="inp" placeholder="https://… oder E-Mail-Adresse" @keydown.enter.prevent="saveLink"><small class="help">Leer lassen, um den Link zu entfernen.</small></label>
  </AppDialog>
</template>
