<script setup lang="ts">
import { ref } from 'vue'
import FxButton from '~/components/ui/FxButton.vue'
import AckReport, { type AckReportData } from './AckReport.vue'

export interface FeedSubjectItem {
  subject_company_id: string
  subject_type: 'event' | 'task' | 'deal' | 'file' | 'document' | 'canvas'
  subject_id: string
  accessible: boolean
  route?: string | null
  title?: string | null
}

export interface FeedPollOption {
  option_id: string
  label: string
  votes?: number
}

export interface FeedPollSummary {
  poll_id: string
  question: string
  state: 'open' | 'closed'
  is_anonymous: boolean
  allow_multiple: boolean
  allow_vote_change: boolean
  closes_at?: string
  closed_at?: string | null
  results_suppressed?: boolean
  vote_count?: number | null
  options?: FeedPollOption[] | null
  can_close?: boolean
}

export interface FeedPostItem {
  id: string
  kind: 'post' | 'announcement' | 'poll'
  title: string
  body?: string | null
  surface: string
  target_id?: string | null
  requires_ack?: boolean
  ack_deadline_at?: string | null
  acknowledged_by_actor?: boolean
  ack_report?: AckReportData | null
  poll?: FeedPollSummary | null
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
  (e: 'acknowledge', post: FeedPostItem): void
  (e: 'vote-poll', payload: { pollId: string; optionIds: string[] }): void
  (e: 'close-poll', payload: { pollId: string }): void
}>()

const discussionOpen = ref(false)
const ackReportOpen = ref(false)
const selectedOptionIds = ref<string[]>([])

function toggleDiscussion() {
  discussionOpen.value = !discussionOpen.value
  if (discussionOpen.value) {
    emit('open-discussion', props.post)
  }
}

function toggleOption(optionId: string) {
  if (props.post.poll?.allow_multiple) {
    const idx = selectedOptionIds.value.indexOf(optionId)
    if (idx >= 0) selectedOptionIds.value.splice(idx, 1)
    else selectedOptionIds.value.push(optionId)
  } else {
    selectedOptionIds.value = [optionId]
  }
}

function submitVote() {
  if (!props.post.poll || selectedOptionIds.value.length === 0) return
  emit('vote-poll', { pollId: props.post.poll.poll_id, optionIds: [...selectedOptionIds.value] })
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
          {{ post.kind === 'announcement' ? 'Объявление' : post.kind === 'poll' ? 'Опрос' : 'Сообщение' }}
        </span>
        <span class="fx-feed-card__badge">
          {{ post.surface }}
        </span>
        <span v-if="post.requires_ack && !post.acknowledged_by_actor" class="fx-feed-card__badge fx-feed-card__badge--warn" data-feed-ack-pending-badge>
          Требует ознакомления
        </span>
        <span v-if="post.requires_ack && post.acknowledged_by_actor" class="fx-feed-card__badge" data-feed-ack-confirmed-badge>
          Подтверждено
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

    <section v-if="post.kind === 'poll' && post.poll" class="fx-feed-card__poll" data-feed-poll-card>
      <div class="fx-feed-card__meta">
        <span class="fx-feed-card__badge" data-feed-poll-state>{{ post.poll.state === 'open' ? 'Открыт' : 'Закрыт' }}</span>
        <span v-if="post.poll.is_anonymous" class="fx-feed-card__badge" data-feed-poll-anon-badge>Анонимный</span>
        <span v-if="post.poll.allow_multiple" class="fx-feed-card__badge">Несколько ответов</span>
        <span v-if="post.poll.allow_vote_change" class="fx-feed-card__badge">Можно переголосовать</span>
      </div>
      <div v-if="post.poll.state === 'open' && post.poll.options" class="fx-feed-card__poll-options" data-feed-poll-form>
        <label
          v-for="opt in post.poll.options"
          :key="opt.option_id"
          class="fx-feed-card__poll-option"
        >
          <input
            :type="post.poll.allow_multiple ? 'checkbox' : 'radio'"
            :name="`poll-${post.poll.poll_id}`"
            :value="opt.option_id"
            :checked="selectedOptionIds.includes(opt.option_id)"
            @change="toggleOption(opt.option_id)"
          >
          <span>{{ opt.label }}</span>
        </label>
        <div class="fx-feed-card__poll-actions">
          <FxButton size="small" type="primary" data-feed-poll-vote-btn @click="submitVote">
            Проголосовать
          </FxButton>
          <FxButton
            v-if="post.poll.can_close"
            size="small"
            secondary
            data-feed-poll-close-btn
            @click="emit('close-poll', { pollId: post.poll.poll_id })"
          >
            Закрыть опрос
          </FxButton>
        </div>
      </div>
      <div v-if="post.poll.results_suppressed" class="fx-feed-card__subject-restricted" data-feed-poll-suppressed>
        Итоги скрыты до достижения порога анонимности
      </div>
      <ul v-else-if="post.poll.options" class="fx-feed-card__poll-results" data-feed-poll-results>
        <li v-for="opt in post.poll.options" :key="opt.option_id">
          {{ opt.label }}: {{ opt.votes ?? 0 }}
        </li>
      </ul>
    </section>

    <footer class="fx-feed-card__footer">
      <FxButton
        v-if="post.requires_ack && !post.acknowledged_by_actor"
        size="small"
        type="primary"
        data-feed-ack-btn
        @click="emit('acknowledge', post)"
      >
        Ознакомлен
      </FxButton>
      <FxButton
        v-if="post.requires_ack"
        size="small"
        secondary
        data-feed-ack-report-toggle
        @click="ackReportOpen = !ackReportOpen"
      >
        {{ ackReportOpen ? 'Скрыть отчёт' : 'Отчёт ознакомления' }}
      </FxButton>
      <FxButton
        size="small"
        quaternary
        data-feed-discussion-toggle
        @click="toggleDiscussion"
      >
        {{ discussionOpen ? 'Скрыть обсуждение' : 'Обсуждение' }}
      </FxButton>
    </footer>

    <AckReport v-if="ackReportOpen && post.requires_ack" :report="post.ack_report ?? null" :denied="!post.ack_report" />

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
