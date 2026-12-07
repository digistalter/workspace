<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { state, toast } from '../api'
import { endTour, narrow, medium, steps } from '../tour'
import { cal } from '../cal/store'

const router = useRouter()
const rect = ref<null | { left: number; top: number; width: number; height: number }>(null)
const card = ref({ left: 0, top: 0 })
const list = computed(() => steps())
const st = computed(() => (state.tour == null ? null : list.value[state.tour]))
const CW = 320, PAD = 6

async function place() {
  if (!st.value) return
  if (router.currentRoute.value.path !== st.value.path) { await router.push(st.value.path) }
  // Schritte zur Woche zeigen immer die Wochenansicht
  if (st.value.sel.startsWith('.week')) cal.view = 'week'
  // auf den Aufbau der Seite warten
  for (let i = 0; i < 20; i++) {
    await nextTick(); await new Promise((r) => setTimeout(r, 60))
    let el = document.querySelector<HTMLElement>((narrow() && st.value.nsel) || (medium(st.value.mw) && st.value.msel) || st.value.sel)
    if (el && st.value.up) el = el.closest<HTMLElement>(st.value.up) ?? el
    if (el) {
      el.scrollIntoView({ block: 'nearest' })
      const r = el.getBoundingClientRect(), vw = innerWidth, vh = innerHeight
      rect.value = { left: r.left - PAD, top: r.top - PAD, width: r.width + PAD * 2, height: r.height + PAD * 2 }
      let cx = Math.min(Math.max(12, r.left), vw - CW - 12)
      let cy = r.bottom + 16 + 200 < vh ? r.bottom + 16 : Math.max(12, r.top - 16 - 200)
      if (r.height > vh * 0.6) { cx = r.right + 16 + CW < vw ? r.right + 16 : Math.max(12, r.left + 24); cy = Math.min(vh - 220, r.top + 24) }
      card.value = { left: cx, top: cy }
      return
    }
  }
  rect.value = null
  card.value = { left: (innerWidth - CW) / 2, top: innerHeight / 2 - 100 }
}
watch(() => state.tour, place)
onMounted(() => { window.addEventListener('resize', place); if (!state.me.tourSeen && state.tour == null) state.tour = 0; else place() })
onUnmounted(() => window.removeEventListener('resize', place))
const last = computed(() => state.tour === list.value.length - 1)
function next() { if (last.value) { endTour(); toast('Den Rundgang findest du jederzeit im Menü oben rechts.') } else state.tour!++ }
const title = computed(() => (narrow() && st.value?.nt) || st.value?.t)
const text = computed(() => (narrow() && st.value?.nx) || (medium(st.value?.mw) && st.value?.mx) || st.value?.x)
</script>

<template>
  <div v-if="st" class="tourlayer">
    <div class="tourblock"></div>
    <template v-if="rect">
      <div class="tourdim" :style="{ left: 0, top: 0, right: 0, height: rect.top + 'px' }"></div>
      <div class="tourdim" :style="{ left: 0, top: rect.top + rect.height + 'px', right: 0, bottom: 0 }"></div>
      <div class="tourdim" :style="{ left: 0, top: rect.top + 'px', width: rect.left + 'px', height: rect.height + 'px' }"></div>
      <div class="tourdim" :style="{ left: rect.left + rect.width + 'px', top: rect.top + 'px', right: 0, height: rect.height + 'px' }"></div>
      <div class="tourhole" :style="{ left: rect.left + 'px', top: rect.top + 'px', width: rect.width + 'px', height: rect.height + 'px' }"></div>
    </template>
    <div v-else class="tourdim" style="inset:0"></div>
    <div class="tourcard" :style="{ left: card.left + 'px', top: card.top + 'px', width: CW + 'px' }">
      <div class="tch"><small>Schritt {{ state.tour! + 1 }} von {{ list.length }}</small><button type="button" class="link" @click="endTour">Überspringen</button></div>
      <b>{{ title }}</b><p>{{ text }}</p>
      <div class="tbtns"><button type="button" class="btn" :disabled="!state.tour" @click="state.tour!--">Zurück</button><button type="button" class="btn sug" @click="next">{{ last ? 'Fertig' : 'Weiter' }}</button></div>
    </div>
  </div>
</template>
