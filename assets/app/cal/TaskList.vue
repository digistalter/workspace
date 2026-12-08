<!-- Aufgaben in der Seitenleiste neben der Woche: „Meine“ und „Vergeben“, zum Einplanen in die Woche ziehen. Öffnen führt in den Bereich Aufgaben. -->
<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { avStyle, pref, state, toast } from '../api'
import { member } from './store'
import { checkTask, groupTasks, isGiven, isMine, mayCheck, PERIOD, short, taskLink, tk, when, type Task } from './tasks'

onMounted(() => { if (!tk.loaded) import('./tasks').then((m) => m.loadTasks()) })
const router = useRouter()

const tab = ref<'mine' | 'given'>((pref.get('ws.tasks.tab') as 'mine' | 'given') || 'mine')
function setTab(t: 'mine' | 'given') { tab.value = t; pref.set('ws.tasks.tab', t) }

const mine = computed(() => tk.list.filter(isMine))
const given = computed(() => tk.list.filter(isGiven))
const groups = computed(() => groupTasks(tab.value === 'mine' ? mine.value : given.value, tab.value === 'mine'))
const counts = computed(() => ({ mine: mine.value.filter((t) => !t.done).length, given: given.value.filter((t) => !t.done).length }))

// Viele Unteraufgaben: drei zeigen, Rest aufklappbar
const openItems = ref<Record<number, boolean>>({})
const MAX = 3
const shown = (t: Task) => (t.items.length > MAX + 1 && !openItems.value[t.id] ? t.items.slice(0, MAX) : t.items)
const doneN = (t: Task) => t.items.filter((x) => x.done).length
// Unteraufgabe gehört jemand anderem (in „Meine“ blass)
const foreign = (t: Task, who: number | null) => tab.value === 'mine' && (who ?? t.assignee) !== state.me.id

async function toggle(t: Task, i: number | 'all') {
  const was = i === 'all' ? t.done : t.items[i].done
  const r = await checkTask(t, i)
  if (r && i === 'all' && t.mode !== 'routine') toast(was ? 'Wieder offen' : 'Erledigt', async () => { await checkTask(r, 'all') })
}
function drag(ev: DragEvent, t: Task) {
  ev.dataTransfer?.setData('application/x-ws-task', String(t.id))
  ev.dataTransfer?.setData('text/plain', t.title)
  if (ev.dataTransfer) ev.dataTransfer.effectAllowed = 'copy'
}
const newsText = (t: Task) => (t.unseen?.k === 'done' ? `Erledigt von ${member(t.unseen.by ?? 0)?.first ?? 'jemandem'}` : t.unseen?.k === 'back' ? 'Zurück an dich' : 'Neu für dich')
const canDrag = (t: Task) => tab.value === 'mine' && (t.assignee === state.me.id || t.items.some((x) => x.who === state.me.id))
</script>

<template>
  <div class="tasklist compact">
    <div class="tlhead">
      <span class="vseg tseg">
        <button type="button" :class="{ on: tab === 'mine' }" @click="setTab('mine')">Meine<i v-if="counts.mine" class="vcount">{{ counts.mine }}</i></button>
        <button type="button" :class="{ on: tab === 'given' }" @click="setTab('given')">Vergeben<i v-if="counts.given" class="vcount">{{ counts.given }}</i></button>
      </span>
      <button type="button" class="btn tnewbtn ib" title="Neue Aufgabe" @click="router.push(taskLink('neu'))"><Icon name="plus" /></button>
    </div>
    <div v-for="g in groups" :key="g.key" class="tgroup" :class="'g-' + g.key">
      <div class="tgh"><Icon v-if="g.key === 'routine'" name="repeat" />{{ g.name }} <small>{{ g.list.length }}</small></div>
      <div v-for="t in g.list" :key="t.id" class="tcard" :class="{ done: t.done, late: t.late, routine: t.mode === 'routine', drag: canDrag(t) }" :draggable="canDrag(t) && !t.done ? 'true' : undefined" @dragstart="drag($event, t)">
        <div class="trow2">
          <button type="button" class="cb" :class="{ on: t.done, round: t.mode === 'routine' }" :title="t.done ? 'Wieder öffnen' : 'Erledigt'" :disabled="!mayCheck(t, 'all')" @click.stop="toggle(t, 'all')"><Icon name="check" /></button>
          <div class="w" @click="router.push(taskLink(t.id))">
            <b><i v-if="t.unseen" class="tnew" :class="t.unseen.k" :title="newsText(t)"></i>{{ t.title }}</b>
            <small>
              <span :class="{ latetxt: t.late }">{{ when(t) }}</span>
              <template v-if="t.mode === 'routine'"> · {{ t.done ? 'erledigt' : 'offen' }} {{ PERIOD[t.rhythm] }}</template>
              <template v-if="t.owner !== state.me.id"> · von {{ member(t.owner)?.first }}</template>
              <template v-if="t.next"> · <Icon name="cal" /> {{ short(t.next) }} {{ t.next.slice(11) }}</template>
            </small>
          </div>
          <span v-if="tab === 'mine' && !t.done && t.mode !== 'routine' && !t.planned && t.assignee === state.me.id" class="ttag warn" title="Noch keine Zeit eingeplant">nicht eingeplant</span>
          <span v-if="tab === 'given' || t.assignee !== state.me.id" class="tav" :style="avStyle(member(t.assignee))" :title="member(t.assignee)?.first">{{ member(t.assignee)?.name[0] }}</span>
          <em v-if="t.items.length" class="tcount">{{ doneN(t) }}/{{ t.items.length }}</em>
        </div>
        <div v-if="tab === 'given' && t.items.length" class="tbar"><i :style="{ width: Math.round((doneN(t) / t.items.length) * 100) + '%' }"></i></div>
        <div v-else-if="t.items.length" class="titems">
          <div v-for="(x, i) in shown(t)" :key="i" class="tsub" :class="{ done: x.done, dim: foreign(t, x.who) }">
            <button type="button" class="cb" :class="{ on: x.done, round: t.mode === 'routine' }" :disabled="!mayCheck(t, i)" @click.stop="toggle(t, i)"><Icon name="check" /></button>
            <span class="tt">{{ x.t }}</span>
            <Icon v-if="x.planned && !x.done" name="cal" class="tplan" />
            <span v-if="x.who && x.who !== state.me.id" class="tav sm" :style="avStyle(member(x.who))" :title="member(x.who)?.first">{{ member(x.who)?.name[0] }}</span>
          </div>
          <button v-if="t.items.length > MAX + 1" type="button" class="tmore" @click.stop="openItems[t.id] = !openItems[t.id]">{{ openItems[t.id] ? 'Weniger' : `+${t.items.length - MAX} weitere` }}</button>
        </div>
      </div>
    </div>
    <div v-if="tk.loaded && !groups.length" class="empty" style="height:180px">
      <Icon name="check" />
      <b>{{ tab === 'mine' ? 'Nichts zu tun' : 'Nichts vergeben' }}</b>
    </div>
    <p v-if="tab === 'mine' && groups.length" class="small muted thint">In die Woche ziehen, um Zeit einzuplanen</p>
  </div>
</template>
