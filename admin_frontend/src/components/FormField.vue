<script setup>
import { computed, useSlots } from 'vue'

const props = defineProps({
  label: String,
  labelFor: String,
  help: String,
  error: String,
  /** Put label and control on one horizontal row. */
  inline: Boolean,
})

const slots = useSlots()

const wrapperClass = computed(() => {
  const base = []
  const slotsLength = slots.default().length

  if (slotsLength > 1) {
    base.push('grid grid-cols-1 gap-3')
  }

  if (slotsLength === 2) {
    base.push('md:grid-cols-2')
  }

  if (props.inline) {
    base.push('min-w-0 flex-1')
  }

  return base
})
</script>

<template>
  <div class="mb-6 last:mb-0" :class="{ 'flex items-center gap-3': inline }">
    <label
      v-if="label"
      :for="labelFor"
      class="font-bold"
      :class="[
        inline ? 'mb-0 shrink-0' : 'mb-2 block',
        { 'text-red-600 dark:text-red-500': !!error },
      ]"
      >{{ label }}</label
    >
    <div :class="wrapperClass">
      <slot />
    </div>
    <div
      v-if="help || error"
      class="mt-1 text-xs"
      :class="error ? 'text-red-600 dark:text-red-500' : 'text-gray-500 dark:text-slate-400'"
    >
      {{ error ?? help }}
    </div>
  </div>
</template>
