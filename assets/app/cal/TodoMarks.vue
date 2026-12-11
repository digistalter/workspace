<!-- Fälligkeiten eines Tages im Kalender: ein Fähnchen je fälliger Aufgabe -->
<script setup lang="ts">
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { cal, type DueMark } from './store'
import { taskLink } from './tasks'

const props = defineProps<{ day: string; id?: number; style?: Record<string, string>; block?: boolean }>()
const due = computed<DueMark[]>(() => (cal.vis.task === false ? [] : cal.todo.due.filter((x) => x.date === props.day && (props.id == null || x.id === props.id))))
const router = useRouter()
function show(id: number) { router.push(taskLink(id)) }
</script>

<template>
  <span v-for="d in due" :key="'d' + d.id" class="chip tdue" :class="{ late: d.late, done: d.done, block }" :style="style" :title="(d.late ? 'Überfällig: ' : 'Fällig: ') + d.title" @click.stop="show(d.id)"><Icon name="flag" /><span class="tl">{{ d.title }}</span></span>
</template>
