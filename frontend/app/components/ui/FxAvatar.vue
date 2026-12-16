<script setup lang="ts">
import { computed } from 'vue'
import { NAvatar } from 'naive-ui'

const props = withDefaults(
  defineProps<{
    name?: string
    src?: string | null
    size?: number | 'small' | 'medium' | 'large'
    round?: boolean
  }>(),
  {
    name: 'Пользователь',
    src: null,
    size: 32,
    round: true,
  },
)

const initials = computed(() => {
  const parts = props.name.trim().split(/\s+/).filter(Boolean)
  if (parts.length === 0) return 'Ф'
  if (parts.length === 1) return parts[0]!.slice(0, 2).toUpperCase()
  return `${parts[0]![0] ?? ''}${parts[1]![0] ?? ''}`.toUpperCase()
})
</script>

<template>
  <NAvatar
    class="fx-avatar"
    :src="src || undefined"
    :size="size"
    :round="round"
  >
    {{ initials }}
  </NAvatar>
</template>

<style scoped lang="scss">
.fx-avatar {
  background: var(--gradient-brand);
  color: var(--color-on-primary);
  font-weight: 600;
  font-size: 12px;
  user-select: none;
}
</style>
