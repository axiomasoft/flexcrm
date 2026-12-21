<script setup lang="ts">
import { ref } from 'vue'

export interface PublicCatalogProduct {
  code: string
  title: string
  category: string
  currency: string
  priceMinor: number
  inStock: boolean
  availableQty: number
}

const props = withDefaults(defineProps<{
  products?: PublicCatalogProduct[]
  categories?: string[]
}>(), {
  products: () => [],
  categories: () => [],
})

const emit = defineEmits<{
  (e: 'add-to-cart', productCode: string): void
}>()

const selectedCategory = ref('')
</script>

<template>
  <section class="catalog-block" data-testid="catalog-block" data-endpoint="/api/v1/public/store/catalog">
    <div v-if="categories.length > 0" class="catalog-categories">
      <button type="button" @click="selectedCategory = ''">Все</button>
      <button v-for="cat in categories" :key="cat" type="button" @click="selectedCategory = cat">{{ cat }}</button>
    </div>
    <div class="catalog-grid">
      <article
        v-for="item in props.products.filter((p) => !selectedCategory || p.category === selectedCategory)"
        :key="item.code"
      >
        <h4>{{ item.title }}</h4>
        <p>{{ (item.priceMinor / 100).toFixed(2) }} {{ item.currency }}</p>
        <p v-if="!item.inStock">Нет в наличии</p>
        <button type="button" :disabled="!item.inStock" @click="emit('add-to-cart', item.code)">
          В корзину
        </button>
      </article>
    </div>
  </section>
</template>
