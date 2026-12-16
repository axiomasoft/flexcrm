import { computed, shallowRef, watch } from 'vue'

/** Keep the outgoing record in place until NModal finishes its leave transition. */
export function useSheetContent<T>(source: () => T | undefined) {
  const active = computed(source)
  const content = shallowRef<T>()
  watch(
    active,
    (record) => {
      if (record !== undefined) content.value = record
    },
    { immediate: true },
  )

  const visible = computed(() => active.value !== undefined)
  function afterLeave() {
    if (!visible.value) content.value = undefined
  }
  return { content, visible, afterLeave }
}
