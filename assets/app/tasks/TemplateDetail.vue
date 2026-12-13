<!-- Geöffnete Vorlage: Titel, Schritte und Beschreibung; daraus eine Aufgabe machen. tpl = null: neue Vorlage, angelegt beim ersten Titel. -->
<script setup lang="ts">
import { nextTick, onMounted, onUnmounted, ref } from 'vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import AppDialog from '../components/AppDialog.vue'
import { api, toast } from '../api'
import { loadTasks, putTask, tk, type Task, type Template } from '../cal/tasks'

const props = defineProps<{ tpl: Template | null }>()
const emit = defineEmits<{ close: []; created: [t: Template]; used: [id: number] }>()
const cur = ref<Template | null>(props.tpl)
const title = ref(props.tpl?.title ?? '')
const titleEl = ref<HTMLTextAreaElement>()
const desc = ref(props.tpl?.note ?? '')
const descEl = ref<HTMLTextAreaElement>()
const newStep = ref('')
const due = ref('')
const menu = ref(false)
const del = ref(false)
const busy = ref(false)

function fitEl(el: HTMLTextAreaElement | undefined | null) { if (el) { el.style.height = 'auto'; el.style.height = el.scrollHeight + 'px' } }
function fitAll() { fitEl(titleEl.value); fitEl(descEl.value); document.querySelectorAll<HTMLTextAreaElement>('.tpldet textarea.tsin').forEach(fitEl) }
const closeMenu = () => { menu.value = false }
onMounted(() => { nextTick(fitAll); if (!cur.value) nextTick(() => titleEl.value?.focus()); document.addEventListener('click', closeMenu) })
onUnmounted(() => document.removeEventListener('click', closeMenu))

function put(x: Template) {
  cur.value = x
  const i = tk.templates.findIndex((y) => y.id === x.id)
  if (i >= 0) tk.templates[i] = x
  else tk.templates.push(x)
  tk.templates.sort((a, b) => a.title.localeCompare(b.title))
}
async function save(body: Partial<Template>) {
  if (!cur.value) return
  try { put(await api<Template>('PATCH', `/api/templates/${cur.value.id}`, body)) } catch (e) { toast((e as Error).message) }
}
async function saveTitle() {
  const v = title.value.trim()
  if (!cur.value) {
    if (!v || busy.value) return
    busy.value = true
    try { const x = await api<Template>('POST', '/api/templates', { title: v }); put(x); emit('created', x) } catch (e) { toast((e as Error).message) } finally { busy.value = false }
    return
  }
  if (!v) { title.value = cur.value.title; return }
  if (v !== cur.value.title) await save({ title: v })
}
async function addStep() {
  const v = newStep.value.trim()
  if (!v || !cur.value) return
  newStep.value = ''
  await save({ items: [...cur.value.items, v] })
  nextTick(fitAll)
}
async function renameStep(i: number, ev: Event) {
  if (!cur.value) return
  const v = (ev.target as HTMLTextAreaElement).value.trim()
  const list = [...cur.value.items]
  if (v === list[i]) return
  if (!v) list.splice(i, 1); else list[i] = v
  await save({ items: list })
}
async function removeStep(i: number) { if (cur.value) await save({ items: cur.value.items.filter((_, k) => k !== i) }) }
async function saveDesc() { if (cur.value && desc.value !== cur.value.note) await save({ note: desc.value }) }

/** Aus der Vorlage eine Aufgabe für mich machen */
async function use() {
  if (!cur.value || busy.value) return
  busy.value = true
  try {
    const t = await api<Task>('POST', `/api/templates/${cur.value.id}/use`, due.value ? { due: due.value } : {})
    putTask(t); await loadTasks()
    toast(`Aufgabe „${t.title}“ erstellt`)
    emit('used', t.id)
  } catch (e) { toast((e as Error).message) } finally { busy.value = false }
}
async function remove() {
  if (!cur.value) return
  await api('DELETE', `/api/templates/${cur.value.id}`)
  tk.templates = tk.templates.filter((x) => x.id !== cur.value!.id)
  toast('Vorlage gelöscht'); del.value = false; emit('close')
}
</script>

<template>
  <div class="cdetail tdet tpldet">
    <div class="rtool"><IconButton class="cback" icon="back" title="Zurück" @click="emit('close')" /><span class="rtt">Vorlagen</span><span style="flex:1"></span><IconButton class="cclose" icon="x" title="Schließen (Esc)" @click="emit('close')" /></div>
    <div class="tdgrid">
      <div class="tdtitle">
        <span class="tplic big"><Icon name="copy" /></span>
        <textarea ref="titleEl" v-model="title" class="tdt" rows="1" maxlength="200" placeholder="Name der Vorlage" @input="fitEl(titleEl)" @keydown.enter.prevent="($event.target as HTMLTextAreaElement).blur()" @blur="saveTitle"></textarea>
        <span v-if="cur" class="tdmore" @click.stop>
          <IconButton icon="dots" title="Mehr" @click="menu = !menu" />
          <div v-if="menu" class="menu" style="right:0;top:38px;min-width:200px">
            <button type="button" class="danger" @click="menu = false; del = true"><Icon name="trash" /> Löschen …</button>
          </div>
        </span>
      </div>

      <aside class="tdprops">
        <div class="pg">
          <div class="pl">Fällig</div>
          <label class="pv pmin"><Icon name="flag" /><input v-model="due" type="date" :disabled="!cur" aria-label="Fällig am"></label>
        </div>
        <button type="button" class="btn pri tpluse" :disabled="!cur || busy" @click="use"><Icon name="plus" /> Aufgabe erstellen</button>
      </aside>

      <div class="tdbody">
        <div class="sect">Schritte <span v-if="cur?.items.length" class="r">{{ cur.items.length }}</span></div>
        <template v-if="cur">
          <div v-for="(x, i) in cur.items" :key="i + x" class="tstep">
            <span class="tnum">{{ i + 1 }}</span>
            <textarea class="tsin" rows="1" :value="x" maxlength="200" @keydown.enter.prevent="($event.target as HTMLTextAreaElement).blur()" @input="fitEl($event.target as HTMLTextAreaElement)" @change="renameStep(i, $event)"></textarea>
            <button type="button" class="tsx" title="Entfernen" @click="removeStep(i)"><Icon name="x" /></button>
          </div>
        </template>
        <div class="tstep add" :class="{ off: !cur }"><Icon name="plus" /><input v-model="newStep" class="tsin" placeholder="Schritt hinzufügen" :disabled="!cur" @keydown.enter="addStep" @blur="addStep"></div>

        <div class="sect">Beschreibung</div>
        <textarea ref="descEl" v-model="desc" class="tdesc" rows="1" :placeholder="cur ? 'Text hinzufügen' : ''" :readonly="!cur" @input="fitEl(descEl)" @blur="saveDesc"></textarea>
      </div>
    </div>
  </div>
  <AppDialog v-if="del && cur" :title="`„${cur.title}“ löschen?`" confirm danger action="Löschen" @close="del = false" @act="remove">
    <p style="margin:0">Aufgaben, die aus der Vorlage entstanden sind, bleiben.</p>
  </AppDialog>
</template>
