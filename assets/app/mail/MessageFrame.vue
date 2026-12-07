<script setup lang="ts">
import { computed, onUnmounted, ref } from 'vue'

// Inhalt einer Mail in einem abgeschotteten Rahmen: keine Skripte, eigene Regeln für Bilder, Höhe passt sich an
const props = defineProps<{ acct: number; folder: string; uid: number; images: boolean }>()
const frame = ref<HTMLIFrameElement>()
const h = ref(60)
const dark = document.documentElement.getAttribute('data-theme') === 'dark'
const src = computed(() => `/api/mail/${props.acct}/body?folder=${encodeURIComponent(props.folder)}&uid=${props.uid}${props.images ? '&images=1' : ''}${dark ? '&dark=1' : ''}`)
let ro: ResizeObserver | null = null
function fit() {
  const doc = frame.value?.contentDocument
  if (!doc?.body) return
  const measure = () => { h.value = Math.max(40, doc.documentElement.scrollHeight) }
  measure()
  ro?.disconnect()
  ro = new ResizeObserver(measure)
  ro.observe(doc.body)
  doc.querySelectorAll('img').forEach((i) => i.addEventListener('load', measure))
}
onUnmounted(() => ro?.disconnect())
</script>

<template>
  <iframe ref="frame" class="mframe" :src="src" :style="{ height: h + 'px' }" sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer" title="Inhalt der Mail" @load="fit"></iframe>
</template>
