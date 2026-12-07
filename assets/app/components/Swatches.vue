<script setup lang="ts">
defineProps<{ colors: string[]; modelValue: string }>()
const emit = defineEmits<{ 'update:modelValue': [string] }>()
</script>
<template>
  <div class="swatches" :class="{ two: colors.length > 8 }">
    <button v-for="c in colors" :key="c" type="button" class="dot sw-c" :class="{ on: c === modelValue }" :style="{ background: c }" :title="c" :aria-label="c" @click="emit('update:modelValue', c)"></button>
  </div>
</template>
