<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import { avStyle, state } from '../api'
import { member, type Presence } from './store'

// Köpfe im Tageskopf: Urlaub, Homeoffice, frei. Ab vielen Personen gestapelt mit „+N“, aufklappbar als Liste.
// Single: statt Köpfen eine Marke „Homeoffice“ (label = mit Text, sonst nur das Zeichen)
const props = withDefaults(defineProps<{ vac: number[]; presence?: Presence; max?: number; label?: boolean }>(), { max: 3 })
const emit = defineEmits<{ home: [on: boolean] }>()
const open = ref(false)

type Item = { id: number; k: 'vac' | 'home' | 'off' }
const ORDER = { home: 0, vac: 1, off: 2 }
const items = computed<Item[]>(() => {
  const all: Item[] = [...props.vac.map((id) => ({ id, k: 'vac' as const })), ...(props.presence?.people ?? []).map((p) => ({ id: p.id, k: p.state }))]
  return all.sort((a, b) => Number(b.id === state.me.id) - Number(a.id === state.me.id) || ORDER[a.k] - ORDER[b.k])
})
// „+1“ wäre so breit wie der Kopf selbst: dann lieber alle zeigen
const shown = computed(() => (items.value.length > props.max + 1 ? items.value.slice(0, props.max) : items.value))
const rest = computed(() => items.value.length - shown.value.length)
const mineHome = (x: Item) => x.id === state.me.id && x.k === 'home'
const canAdd = computed(() => !!props.presence?.canHome && !props.presence.people.some((p) => p.id === state.me.id))
const who = (x: Item) => (x.id === state.me.id ? 'Du' : member(x.id)?.first ?? '')
const what = (x: Item) => (x.k === 'home' ? 'Homeoffice' : x.k === 'vac' ? 'Urlaub' : 'frei')
const icon = (x: Item) => (x.k === 'home' ? 'home' : x.k === 'vac' ? 'sun' : 'moon')
// Klick daneben schließt die Liste
const root = ref<HTMLElement | null>(null)
const list = ref<HTMLElement | null>(null)
const away = (ev: PointerEvent) => { const t = ev.target as Node; if (!root.value?.contains(t) && !list.value?.contains(t)) open.value = false }
watch(open, (o) => (o ? document.addEventListener('pointerdown', away, true) : document.removeEventListener('pointerdown', away, true)))
onUnmounted(() => document.removeEventListener('pointerdown', away, true))
const homeHere = computed(() => !!props.presence?.people.some((p) => p.id === state.me.id && p.state === 'home'))
function remove(x: Item) { if (mineHome(x)) { open.value = false; emit('home', false) } }
</script>

<template>
  <span v-if="state.single" class="wr dm">
    <slot />
    <button v-if="homeHere" type="button" class="dmark home" :class="{ lab: label }" :disabled="!presence?.canHome" :title="presence?.canHome ? 'Homeoffice – klicken zum Austragen' : 'Homeoffice'" @click.stop="emit('home', false)"><Icon name="home" /><span v-if="label">Homeoffice</span></button>
    <button v-else-if="presence?.canHome" type="button" class="dmark add" :class="{ lab: label }" title="Homeoffice an diesem Tag" @click.stop="emit('home', true)"><Icon name="home" /><span v-if="label">Homeoffice</span></button>
  </span>
  <span v-else ref="root" class="wr">
    <slot />
    <i v-for="x in shown" :key="x.k + x.id" :class="[x.k === 'vac' ? 'off' : x.k, { self: mineHome(x), pic: !!member(x.id)?.avatar }]" :style="{ '--c': member(x.id)?.color, ...avStyle(member(x.id)) }"
      :title="who(x) + ' · ' + what(x) + (mineHome(x) ? ' – klicken zum Austragen' : '')" @click.stop="remove(x)">{{ member(x.id)?.name[0] }}<em><Icon :name="icon(x)" /></em></i>
    <button v-if="rest" type="button" class="avmore" :class="{ on: open }" :title="open ? 'Weniger' : 'Alle zeigen'" @click.stop="open = !open">+{{ rest }}</button>
    <button v-if="canAdd" type="button" class="hoadd" title="Homeoffice an diesem Tag" @click="emit('home', true)"><Icon name="home" /></button>
  </span>
  <span v-if="!state.single && open && rest" ref="list" class="wlist" @click.stop>
    <span v-for="x in items" :key="'l' + x.k + x.id" :class="{ self: mineHome(x) }" :title="mineHome(x) ? 'Klicken zum Austragen' : undefined" @click="remove(x)">
      <i :class="[x.k === 'vac' ? 'off' : x.k, { pic: !!member(x.id)?.avatar }]" :style="{ '--c': member(x.id)?.color, ...avStyle(member(x.id)) }">{{ member(x.id)?.name[0] }}</i>
      <b>{{ who(x) }}</b><Icon :name="icon(x)" /><small>{{ what(x) }}</small>
    </span>
  </span>
</template>
