<!-- Fälligkeiten und Routinen eines Tages im Kalender: Fähnchen je fälliger Aufgabe, Routinen als ein aufklappbarer Eintrag -->
<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import { api, toast } from '../api'
import { cal, load, routinesOn, type DueMark, type RoutineMark } from './store'
import { openTask, tk, loadTasks } from './tasks'

const props = defineProps<{ day: string; part: 'due' | 'routines'; id?: number; style?: Record<string, string>; block?: boolean }>()
const due = computed<DueMark[]>(() => (cal.vis.task === false ? [] : cal.todo.due.filter((x) => x.date === props.day && (props.id == null || x.id === props.id))))
const rts = computed<RoutineMark[]>(() => (cal.vis.task === false ? [] : routinesOn(props.day)))
const doneN = computed(() => rts.value.filter((r) => r.done).length)

const open = ref(false)
const root = ref<HTMLElement | null>(null)
const away = (ev: PointerEvent) => { if (!root.value?.contains(ev.target as Node)) open.value = false }
watch(open, (o) => (o ? document.addEventListener('pointerdown', away, true) : document.removeEventListener('pointerdown', away, true)))
onUnmounted(() => document.removeEventListener('pointerdown', away, true))

async function show(id: number) {
  if (!tk.loaded) await loadTasks()
  const t = tk.list.find((x) => x.id === id)
  if (t) openTask(t)
}
async function check(r: RoutineMark, index: number | 'all') {
  try {
    await api('POST', `/api/tasks/${r.id}/check`, { index, day: props.day })
    if (index === 'all') r.done = !r.done
    else { r.items[index].done = !r.items[index].done; r.done = r.items.every((x) => x.done) }
    load()
  } catch (e) { toast((e as Error).message) }
}
</script>

<template>
  <template v-if="part === 'due'">
    <span v-for="d in due" :key="'d' + d.id" class="chip tdue" :class="{ late: d.late, done: d.done, block }" :style="style" :title="(d.late ? 'Überfällig: ' : 'Fällig: ') + d.title" @click.stop="show(d.id)"><Icon name="flag" /><span class="tl">{{ d.title }}</span></span>
  </template>
  <span v-else-if="rts.length" ref="root" class="tdwrap" :class="{ block }" :style="style">
    <span class="chip troutine" :class="{ done: doneN === rts.length, on: open }" @click.stop="open = !open">
      <Icon name="repeat" /><span class="tl">{{ rts.length === 1 ? rts[0].title : 'Routinen' }}</span><em v-if="rts.length > 1 || rts[0].items.length">{{ rts.length > 1 ? doneN + '/' + rts.length : rts[0].items.filter((x) => x.done).length + '/' + rts[0].items.length }}</em>
    </span>
    <span v-if="open" class="rtlist" @click.stop>
      <template v-for="r in rts" :key="r.id">
        <span class="rtrow" :class="{ done: r.done }">
          <button type="button" class="cb round" :class="{ on: r.done }" :title="r.done ? 'Wieder öffnen' : 'Erledigt'" @click="check(r, 'all')"><Icon name="check" /></button>
          <b @click="show(r.id)">{{ r.title }}</b>
        </span>
        <span v-for="(x, i) in r.items" :key="i" class="rtrow sub" :class="{ done: x.done }">
          <button type="button" class="cb round" :class="{ on: x.done }" @click="check(r, i)"><Icon name="check" /></button><span class="tl">{{ x.t }}</span>
        </span>
      </template>
    </span>
  </span>
</template>
