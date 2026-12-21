<script setup lang="ts">
import { ref } from 'vue'
import { CatalogScreen, type CatalogProduct } from '~/features/commerce'

const products = ref<CatalogProduct[]>([])
</script>

<template>
  <main class="sales-catalog-page">
    <CatalogScreen :products="products" />
  </main>
</template>
