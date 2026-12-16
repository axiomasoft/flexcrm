import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { refDebounced } from '@vueuse/core'

export function useListRoute() {
  const route = useRoute()
  const router = useRouter()
  function field(key: string, fallback = '', options?: string[]) {
    return computed({
      get() {
        const value = route.query[key]
        return typeof value === 'string' && (!options || options.includes(value)) ? value : fallback
      },
      set(value: string) {
        const query = {
          ...route.query,
          page: undefined,
          [key]: value === fallback ? undefined : value,
        }
        void router.replace({ query, hash: route.hash })
      },
    })
  }
  const search = field('q')
  const q = refDebounced(
    computed(() => search.value.trim().slice(0, 200)),
    250,
  )
  const page = computed({
    get() {
      const value = route.query.page
      return typeof value === 'string' && /^[1-9]\d{0,5}$/.test(value) ? Number(value) : 1
    },
    set(value: number) {
      const query = { ...route.query, page: value > 1 ? String(value) : undefined }
      void router.push({ query, hash: route.hash })
    },
  })
  return { field, page, search, q }
}
