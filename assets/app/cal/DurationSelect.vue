<script setup lang="ts">
import { nextTick, ref } from 'vue'

// Reisezeit/Puffer: übliche Werte zur Auswahl, sonst Stunden:Minuten selbst eintippen (bis 8 Stunden)
const model = defineModel<number>({ required: true })
const PRESETS = [0, 15, 30, 45, 60, 90, 120]
const label = (m: number) => (m === 0 ? 'Keine' : m < 60 ? m + ' Minuten' : m === 60 ? '1 Stunde' : m % 60 ? `${Math.floor(m / 60)}:${String(m % 60).padStart(2, '0')} Stunden` : m / 60 + ' Stunden')
const fmt = (m: number) => `${Math.floor(m / 60)}:${String(m % 60).padStart(2, '0')}`
const custom = ref(!PRESETS.includes(model.value))
const text = ref(fmt(model.value))
const inp = ref<HTMLInputElement>()

function pick(v: number) {
  if (v >= 0) { model.value = v; return }
  custom.value = true; text.value = ''
  nextTick(() => inp.value?.focus())
}
/** „2:45“, „2,5“, „2“ (Stunden) oder „150“ (Minuten) */
function commit() {
  const t = text.value.trim().replace(',', '.')
  let m: number | null = null
  const hm = /^(\d{1,2}):(\d{1,2})$/.exec(t)
  if (hm) m = +hm[1] * 60 + +hm[2]
  else if (/^\d+(\.\d+)?$/.test(t)) m = +t > 12 ? Math.round(+t) : Math.round(+t * 60)
  if (m == null || m <= 0) { custom.value = false; return }
  model.value = Math.min(480, Math.round(m / 5) * 5)
  text.value = fmt(model.value)
  if (PRESETS.includes(model.value)) custom.value = false
}
</script>

<template>
  <label v-if="custom" class="durin inp"><input ref="inp" v-model="text" inputmode="numeric" placeholder="2:45" @blur="commit" @keydown.enter.prevent="commit"><span>Stunden</span></label>
  <select v-else :value="model" class="inp" @change="pick(Number(($event.target as HTMLSelectElement).value))">
    <option v-for="m in PRESETS" :key="m" :value="m">{{ label(m) }}</option>
    <option :value="-1">Andere Dauer …</option>
  </select>
</template>
