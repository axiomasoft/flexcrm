<script setup lang="ts">
import { computed, ref } from 'vue'
import {
  FxBreadcrumb,
  FxBreadcrumbItem,
  FxCard,
  FxTag,
  useMessage,
} from '~/components/ui/controls'
import FxButton from '~/components/ui/FxButton.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import { useShellStore } from '~/stores/shell.store'

const message = useMessage()
const shell = useShellStore()

const showRawConfig = ref(false)

const section = computed(() => shell.activeMatch?.section ?? null)
const topItem = computed(() => shell.activeMatch?.topItem ?? null)
const title = computed(() => topItem.value?.title ?? section.value?.title ?? 'Раздел FlexCRM')
const breadcrumbs = computed(() => shell.activeBreadcrumbs)

const sectionPayloadJson = computed(() =>
  JSON.stringify(
    {
      tenant: shell.bootstrap?.tenant,
      context: shell.bootstrap?.context,
      activeSection: section.value,
    },
    null,
    2,
  ),
)

function triggerQuickCreate(): void {
  const qc = section.value?.quick_create
  if (!qc) return
  message.info(`Действие «${qc.title}» (${qc.action})`)
}
</script>

<template>
  <div class="fx-section-view">
    <FxCard :bordered="true" class="fx-section-view__card">
      <div class="fx-section-view__header">
        <div class="fx-section-view__heading">
          <FxBreadcrumb class="fx-section-view__crumbs"
            ><FxBreadcrumbItem v-for="(crumb, idx) in breadcrumbs" :key="idx" :clickable="false">{{
              crumb
            }}</FxBreadcrumbItem></FxBreadcrumb
          >
          <h1 class="fx-section-view__title">{{ title }}</h1>
        </div>

        <div class="fx-section-view__actions">
          <FxTag size="small" :bordered="false" type="info">
            {{ shell.bootstrap?.context.active_role_name }}
          </FxTag>

          <FxButton
            v-if="section?.quick_create"
            type="primary"
            size="medium"
            @click="triggerQuickCreate"
          >
            <template #icon>
              <FxIcon name="plus" :size="15" />
            </template>
            {{ section.quick_create.title }}
          </FxButton>

          <FxButton secondary size="medium" @click="showRawConfig = !showRawConfig">
            {{ showRawConfig ? 'Скрыть API-конфиг' : 'Конфиг от API' }}
          </FxButton>
        </div>
      </div>

      <FxEmptyState
        :icon="section?.icon ?? 'layers'"
        :title="`Раздел «${title}» подключён к оболочке`"
        description="Пункты левого меню, верхнее горизонтальное меню, права доступа и тема рабочего пространства автоматически построены по ответу бэкенда (/api/v1/ui/bootstrap)."
      />

      <pre v-if="showRawConfig" class="fx-section-view__json">{{ sectionPayloadJson }}</pre>
    </FxCard>
  </div>
</template>

<style scoped lang="scss">
.fx-section-view {
  max-width: 1200px;
  margin: 0 auto;

  &__card {
    border-color: var(--color-border);
  }

  &__header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
    margin-bottom: 20px;
    flex-wrap: wrap;
  }

  &__heading {
    display: flex;
    flex-direction: column;
    gap: 4px;
  }

  &__crumbs {
    font-size: var(--text-xs);
    color: var(--color-text-muted);
  }

  &__title {
    margin: 0;
    font-size: var(--text-2xl);
    font-weight: 700;
    color: var(--color-text);
  }

  &__actions {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
  }

  &__json {
    margin: 16px 0 0;
    padding: 14px;
    border-radius: var(--radius-md);
    border: 1px solid var(--color-border);
    background: var(--color-bg-subtle);
    color: var(--color-text);
    font-family: var(--font-mono);
    font-size: 12px;
    line-height: 1.5;
    overflow-x: auto;
    max-height: 360px;
    @include fx-scrollbar;
  }
}
</style>
