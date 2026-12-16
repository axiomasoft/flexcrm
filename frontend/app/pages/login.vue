<script setup lang="ts">
import { definePageMeta } from '#imports'
import { AuthScreen } from '~/features/auth'

definePageMeta({ layout: 'auth' })
</script>

<template>
  <AuthScreen />
</template>
