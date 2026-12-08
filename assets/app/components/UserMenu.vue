<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue'
import Icon from './Icon.vue'
import { state, avStyle } from '../api'

const open = ref(false)
const close = () => (open.value = false)
onMounted(() => document.addEventListener('click', close))
onUnmounted(() => document.removeEventListener('click', close))
const emit = defineEmits<{ tour: [] }>()
</script>

<template>
  <span style="position:relative">
    <button class="ib" type="button" :title="state.me.name" style="width:auto;padding:0 2px" @click.stop="open = !open">
      <span class="avatar" :style="avStyle(state.me)">{{ state.me.name[0] }}</span>
    </button>
    <div v-if="open" class="menu" style="right:0;top:36px" @click.stop>
      <div style="padding:8px 10px"><b>{{ state.me.name }}</b><div class="small muted">{{ state.me.role === 'admin' ? 'Admin' : 'Mitglied' }}</div></div>
      <hr>
      <RouterLink to="/einstellungen" class="menuitem" @click="open = false"><button type="button"><Icon name="gear" /> Einstellungen</button></RouterLink>
      <button type="button" @click="open = false; emit('tour')"><Icon name="help" /> Rundgang starten</button>
      <a href="/abmelden" class="menuitem"><button type="button"><Icon name="logout" /> Abmelden</button></a>
    </div>
  </span>
</template>
