<script setup lang="ts">
import { ICONS } from '../icons'
defineProps<{ name: string }>()
</script>
<template><span class="ic"><svg viewBox="0 0 16 16" v-html="ICONS[name] || ''"></svg></span></template>
