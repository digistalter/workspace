<script setup lang="ts">
import { computed } from 'vue'
import Icon from '../components/Icon.vue'
import TodoMarks from './TodoMarks.vue'
import { avStyle } from '../api'
import { addDays, cal, chipStyle, isOther, member, startOfWeek, visible, vacOff, WD, ymd , bdayTitle } from './store'

const first = computed(() => new Date(cal.anchor.getFullYear(), cal.anchor.getMonth(), 1))
const cells = computed(() => { const s = startOfWeek(first.value); return Array.from({ length: 42 }, (_, i) => addDays(s, i)) })
const today = ymd(new Date())
function list(d: Date) {
  const k = ymd(d)
  return cal.events.filter((e) => visible(e) && e.start.slice(0, 10) <= k && e.end.slice(0, 10) >= k && !(e.end.slice(0, 10) === k && !e.allDay && e.end.slice(11) === '00:00' && e.start.slice(0, 10) !== k))
    .sort((a, b) => Number(b.allDay) - Number(a.allDay) || a.start.localeCompare(b.start))
}
function newDay(d: Date) { cal.edit = { isNew: true, kind: 'event', title: '', start: ymd(d), end: ymd(d), allDay: true } }
</script>

<template>
  <div class="month">
    <div v-for="w in WD" :key="w" class="wd">{{ w }}</div>
    <div v-for="d in cells" :key="ymd(d)" class="c" :class="{ o: d.getMonth() !== first.getMonth(), today: ymd(d) === today }" @click.self="newDay(d)">
      <div class="d" @click="newDay(d)">{{ d.getDate() }}</div>
      <span v-if="cal.holidays[ymd(d)] && cal.vis.hol" class="chip" :style="{ background: '#8a8a85' }"><Icon name="flag" /> {{ cal.holidays[ymd(d)] }}</span>
      <span v-for="b in (cal.vis.bday ? cal.birthdays[ymd(d)] ?? [] : [])" :key="'b' + b.id" class="chip" :style="{ background: '#c2457a' }"><Icon name="cake" /> {{ bdayTitle(b) }}</span>
      <TodoMarks :day="ymd(d)" part="due" />
      <TodoMarks :day="ymd(d)" part="routines" />
      <span v-for="e in list(d).slice(0, 3)" :key="e.id + e.occ" class="chip" :class="{ vacoff: vacOff(e, d) }" :style="{ ...chipStyle(e), opacity: ymd(d) < today ? '.55' : undefined }" @click="cal.ev = e">
        <i v-if="isOther(e) && !e.with?.length" class="evwho" :style="avStyle(member(e.owner))">{{ member(e.owner)?.name[0] }}</i>{{ e.allDay ? '' : e.start.slice(11) + ' ' }}{{ e.title }}
      </span>
      <div v-if="list(d).length > 3" class="more">+ {{ list(d).length - 3 }} weitere</div>
    </div>
  </div>
</template>
