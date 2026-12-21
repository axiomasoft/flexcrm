<script setup lang="ts">
import { nextTick, onMounted, ref } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxInput from '~/components/ui/FxInput.vue'
import { useSessionStore } from '~/stores/session.store'
import PostCard, { type FeedPostItem, type FeedSubjectItem } from './PostCard.vue'
import PostComposer from './PostComposer.vue'

const ANCHOR_KEY = 'flexcrm:feed:anchor:v1'
const session = useSessionStore()

const posts = ref<FeedPostItem[]>([])
const pendingNewPosts = ref<FeedPostItem[]>([])
const subjectsByPost = ref<Record<string, FeedSubjectItem[]>>({})
const nextCursor = ref<string | null>(null)
const searchQuery = ref('')
const loading = ref(false)
const error = ref<string | null>(null)
const composerOpen = ref(false)
let composerTrigger: HTMLElement | null = null

function authHeaders(): Record<string, string> {
  const headers: Record<string, string> = {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  }
  if (session.activeCompanyId) headers['FlexCrm-Company-Id'] = session.activeCompanyId
  if (session.activeRoleId) headers['FlexCrm-Active-Role'] = session.activeRoleId
  return headers
}

async function resolveSubjects(postIds: string[]) {
  if (postIds.length === 0) return
  try {
    const res = await fetch('/api/v1/feed/posts/subjects/resolve', {
      method: 'POST',
      headers: authHeaders(),
      body: JSON.stringify({ post_ids: postIds }),
    })
    if (!res.ok) return
    const payload = await res.json()
    if (payload?.subjects && typeof payload.subjects === 'object') {
      subjectsByPost.value = { ...subjectsByPost.value, ...payload.subjects }
    }
  } catch {
    // non-fatal: subjects remain empty if wire resolution fails
  }
}

async function loadFeed(cursor: string | null = null) {
  loading.value = true
  error.value = null
  try {
    const params = new URLSearchParams()
    if (searchQuery.value.trim()) params.set('q', searchQuery.value.trim())
    if (cursor) params.set('cursor', cursor)
    params.set('limit', '20')

    const res = await fetch(`/api/v1/feed/posts?${params.toString()}`, {
      headers: authHeaders(),
    })
    if (!res.ok) {
      error.value = `Не удалось загрузить ленту (${res.status})`
      return
    }
    const payload = await res.json()
    const items: FeedPostItem[] = Array.isArray(payload.items) ? payload.items : []
    if (cursor) {
      posts.value = [...posts.value, ...items]
    } else {
      posts.value = items
    }
    nextCursor.value = typeof payload.next_cursor === 'string' ? payload.next_cursor : null
    await resolveSubjects(items.map((item) => item.id))
    restoreAnchor()
  } catch (err) {
    error.value = err instanceof Error ? err.message : 'Ошибка загрузки ленты'
  } finally {
    loading.value = false
  }
}

function saveAnchor(postId: string) {
  try {
    sessionStorage.setItem(ANCHOR_KEY, postId)
  } catch {
    // ignore
  }
}

function restoreAnchor() {
  try {
    const anchor = sessionStorage.getItem(ANCHOR_KEY)
    if (!anchor) return
    void nextTick(() => {
      const el = document.querySelector(`[data-feed-post="${anchor}"]`)
      if (el instanceof HTMLElement) {
        el.scrollIntoView({ block: 'nearest' })
      }
    })
  } catch {
    // ignore
  }
}

function openComposer(event: MouseEvent) {
  composerTrigger = event.currentTarget instanceof HTMLElement ? event.currentTarget : null
  composerOpen.value = true
}

function closeComposer() {
  composerOpen.value = false
  void nextTick(() => {
    if (composerTrigger?.isConnected) {
      composerTrigger.focus({ preventScroll: true })
    }
    composerTrigger = null
  })
}

async function onPublished() {
  closeComposer()
  await loadFeed(null)
}

function applyPendingPosts() {
  if (pendingNewPosts.value.length === 0) return
  posts.value = [...pendingNewPosts.value, ...posts.value]
  pendingNewPosts.value = []
}

onMounted(() => {
  void loadFeed(null)
})
</script>

<template>
  <section class="fx-feed-screen" data-feed-screen>
    <header class="fx-feed-screen__header">
      <h1 class="fx-feed-screen__title">Лента</h1>
      <div class="fx-feed-screen__controls">
        <FxInput
          v-model="searchQuery"
          placeholder="Поиск по ленте..."
          data-feed-search
          @keyup.enter="loadFeed(null)"
        />
        <FxButton size="small" secondary data-feed-search-btn @click="loadFeed(null)">
          Найти
        </FxButton>
        <FxButton size="small" type="primary" data-feed-open-composer @click="openComposer">
          Новая запись
        </FxButton>
      </div>
    </header>

    <PostComposer
      v-if="composerOpen"
      :company-id="session.activeCompanyId || ''"
      @published="onPublished"
      @close="closeComposer"
    />

    <FxAlert v-if="error" type="error" :title="error" data-feed-error />

    <div v-if="pendingNewPosts.length > 0" class="fx-feed-screen__new-banner" data-feed-new-banner>
      <FxButton size="small" secondary @click="applyPendingPosts">
        Показать новые записи ({{ pendingNewPosts.length }})
      </FxButton>
    </div>

    <div class="fx-feed-screen__stream" data-feed-stream>
      <PostCard
        v-for="post in posts"
        :key="post.id"
        :post="post"
        :subjects="subjectsByPost[post.id]"
        @click="saveAnchor(post.id)"
      />
      <p v-if="!loading && posts.length === 0" class="fx-feed-screen__empty" data-feed-empty>
        В ленте пока нет записей.
      </p>
    </div>

    <div v-if="nextCursor" class="fx-feed-screen__more">
      <FxButton size="small" secondary :loading="loading" data-feed-load-more @click="loadFeed(nextCursor)">
        Загрузить ещё
      </FxButton>
    </div>
  </section>
</template>

<style scoped>
.fx-feed-screen {
  display: flex;
  flex-direction: column;
  gap: 16px;
  padding: 20px;
  max-width: 860px;
  margin: 0 auto;
}
.fx-feed-screen__header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
}
.fx-feed-screen__title {
  margin: 0;
  font-size: 22px;
  font-weight: 600;
}
.fx-feed-screen__controls {
  display: flex;
  align-items: center;
  gap: 8px;
}
.fx-feed-screen__stream {
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.fx-feed-screen__empty {
  color: var(--fx-text-muted, #64748b);
  text-align: center;
  padding: 24px 0;
}
.fx-feed-screen__more {
  display: flex;
  justify-content: center;
}
</style>
