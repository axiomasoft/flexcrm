<script setup lang="ts">
import { ref } from 'vue'
import FxButton from '~/components/ui/FxButton.vue'

export interface FeedSubjectItem {
  subject_company_id: string
  subject_type: 'event' | 'task' | 'deal' | 'file' | 'document' | 'canvas'
  subject_id: string
  accessible: boolean
  route?: string | null
  title?: string | null
}

export interface FeedPostItem {
  id: string
  kind: 'post' | 'announcement'
  title: string
  body?: string | null
  surface: string
  target_id?: string | null
  requires_ack?: boolean
  created_at?: string
  author_id?: string
  channel_id?: string | null
  media_url?: string | null
  subjects?: FeedSubjectItem[]
}

const props = defineProps<{
  post: FeedPostItem
  subjects?: FeedSubjectItem[]
}>()

const emit = defineEmits<{
  (e: 'open-discussion', post: FeedPostItem): void
  (e: 'open-subject', subject: FeedSubjectItem): void
}>()

const discussionOpen = ref(false)

function toggleDiscussion() {
  discussionOpen.value = !discussionOpen.value
  if (discussionOpen.value) {
    emit('open-discussion', props.post)
  }
}

const resolvedSubjects = () => props.subjects ?? props.post.subjects ?? []
</script>

<template>
  <article
    class="fx-feed-card"
    :data-feed-post="post.id"
    :data-feed-kind="post.kind"
    :data-feed-surface="post.surface"
  >
    <header class="fx-feed-card__header">
      <div class="fx-feed-card__meta">
        <span class="fx-feed-card__badge" :data-kind="post.kind">
          {{ post.kind === 'announcement' ? 'Объявление' : 'Сообщение' }}
        </span>
        <span class="fx-feed-card__badge">
          {{ post.surface }}
        </span>
        <span v-if="post.requires_ack" class="fx-feed-card__badge fx-feed-card__badge--warn">
          Требует ознакомления
        </span>
      </div>
      <time v-if="post.created_at" class="fx-feed-card__time" :datetime="post.created_at">
        {{ post.created_at }}
      </time>
    </header>

    <h3 class="fx-feed-card__title" data-feed-post-title>
      {{ post.title }}
    </h3>

    <p v-if="post.body" class="fx-feed-card__body" data-feed-post-body>
      {{ post.body }}
    </p>

    <div v-if="post.media_url" class="fx-feed-card__media">
      <img
        :src="post.media_url"
        :alt="post.title"
        loading="lazy"
        decoding="async"
        class="fx-feed-card__img"
      >
    </div>

    <ul v-if="resolvedSubjects().length > 0" class="fx-feed-card__subjects" data-feed-subjects>
      <li
        v-for="subject in resolvedSubjects()"
        :key="`${subject.subject_type}:${subject.subject_id}`"
        class="fx-feed-card__subject"
        :data-feed-subject="subject.subject_id"
        :data-feed-subject-accessible="String(subject.accessible)"
      >
        <template v-if="subject.accessible">
          <FxButton
            size="tiny"
            secondary
            @click="emit('open-subject', subject)"
          >
            {{ subject.subject_type }}: {{ subject.title || subject.subject_id }}
          </FxButton>
        </template>
        <template v-else>
          <span class="fx-feed-card__subject-restricted" data-feed-subject-restricted>
            Связанный объект недоступен
          </span>
        </template>
      </li>
    </ul>

    <footer class="fx-feed-card__footer">
      <FxButton
        size="small"
        quaternary
        data-feed-discussion-toggle
        @click="toggleDiscussion"
      >
        {{ discussionOpen ? 'Скрыть обсуждение' : 'Обсуждение' }}
      </FxButton>
    </footer>

    <div v-if="discussionOpen" class="fx-feed-card__discussion" data-feed-discussion-panel>
      <slot name="discussion" :post="post" />
    </div>
  </article>
</template>

<style scoped>
.fx-feed-card {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 16px;
  border-radius: 10px;
  border: 1px solid var(--fx-border, #e2e8f0);
  background: var(--fx-surface, #ffffff);
}
.fx-feed-card__header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
}
.fx-feed-card__meta {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.fx-feed-card__time {
  font-size: 12px;
  color: var(--fx-text-muted, #64748b);
}
.fx-feed-card__title {
  margin: 0;
  font-size: 16px;
  font-weight: 600;
}
.fx-feed-card__body {
  margin: 0;
  white-space: pre-wrap;
  line-height: 1.5;
}
.fx-feed-card__img {
  max-width: 100%;
  border-radius: 8px;
  display: block;
}
.fx-feed-card__subjects {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.fx-feed-card__subject-restricted {
  font-size: 12px;
  color: var(--fx-text-muted, #64748b);
  font-style: italic;
}
.fx-feed-card__footer {
  display: flex;
  justify-content: flex-end;
}
.fx-feed-card__discussion {
  border-top: 1px solid var(--fx-border, #e2e8f0);
  padding-top: 10px;
}
</style>
