<script setup lang="ts">
import Icon from './Icon.vue'
defineProps<{ icon: string; title: string }>()
</script>
<template><button type="button" class="ib" :title="title" :aria-label="title"><Icon :name="icon" /></button></template>
