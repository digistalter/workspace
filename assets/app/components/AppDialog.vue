<script setup lang="ts">
import { nextTick, onMounted, ref } from 'vue'
import IconButton from './IconButton.vue'
// Dialog im Stil des Prototyps: links Schließen, Mitte Titel, rechts Hauptaktion; oder unten zwei Knöpfe (confirm)
defineProps<{ title: string; wide?: boolean; action?: string; busy?: boolean; disabled?: boolean; confirm?: boolean; danger?: boolean; cancel?: string }>()
const emit = defineEmits<{ close: []; act: [] }>()
// Erstes Eingabefeld fokussieren (autofocus greift bei nachträglich eingeblendeten Dialogen nicht)
const body = ref<HTMLElement>()
onMounted(async () => {
  await nextTick()
  const el = body.value?.querySelector<HTMLElement>('[autofocus], input:not([type=hidden]):not([type=checkbox]):not([readonly]):not([disabled]), textarea')
  el?.focus()
})
</script>
<template>
  <Teleport to="body">
  <div class="scrim" @mousedown.self="emit('close')" @keydown.esc="emit('close')">
    <div class="dlg" :class="{ wide }" role="dialog" aria-modal="true" :aria-label="title">
      <div class="dh">
        <IconButton v-if="!confirm" icon="x" title="Schließen" @click="emit('close')" />
        <span v-else style="width:34px"></span>
        <b>{{ title }}</b>
        <button v-if="action && !confirm" type="button" class="btn sug" :disabled="busy || disabled" @click="emit('act')">{{ action }}</button>
        <span v-else style="width:34px"></span>
      </div>
      <div ref="body" class="db"><slot /></div>
      <div v-if="confirm" class="df">
        <button type="button" class="btn" @click="emit('close')">{{ cancel || 'Abbrechen' }}</button>
        <button type="button" class="btn" :class="danger ? 'dest' : 'sug'" :disabled="busy" @click="emit('act')">{{ action }}</button>
      </div>
    </div>
  </div>
  </Teleport>
</template>
