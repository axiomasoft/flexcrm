<script setup lang="ts">
import { definePageMeta } from '#imports'
import RegistrationForm from '~/features/auth/RegistrationForm.vue'

definePageMeta({ layout: 'auth' })
</script>

<template>
  <RegistrationForm verify />
</template>
