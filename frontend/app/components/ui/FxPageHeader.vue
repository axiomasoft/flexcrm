<script setup lang="ts">
defineProps<{
  title: string
  description?: string
  eyebrow?: string
}>()
</script>

<template>
  <header class="fx-page-header">
    <div class="fx-page-header__lead">
      <div class="fx-page-header__heading">
        <slot name="leading" />
        <div class="fx-page-header__copy">
          <p v-if="eyebrow" class="fx-page-header__eyebrow">{{ eyebrow }}</p>
          <h1 tabindex="-1">{{ title }}</h1>
          <p v-if="description" class="fx-page-header__description">{{ description }}</p>
        </div>
      </div>
      <div v-if="$slots.primary" class="fx-page-header__commands"><slot name="primary" /></div>
    </div>
    <div v-if="$slots.actions" class="fx-page-header__commands"><slot name="actions" /></div>
    <div v-if="$slots.search" class="fx-page-header__search"><slot name="search" /></div>
    <div v-if="$slots.tabs" class="fx-page-header__tabs"><slot name="tabs" /></div>
  </header>
</template>
