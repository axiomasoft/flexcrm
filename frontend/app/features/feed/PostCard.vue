<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import AckReport, { type AckReportData } from './AckReport.vue'
import { formatFeedAudienceLabel, isRestrictedAudience, isSafeMediaUrl } from './feedStorage'

export interface FeedSubjectItem {
  subject_company_id: string
  subject_type: 'event' | 'task' | 'deal' | 'file' | 'document' | 'canvas'
  subject_id: string
  accessible?: boolean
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
  has_voted?: boolean
  options?: FeedPollOption[] | null
  can_close?: boolean
}

export interface FeedPostItem {
  id: string
  kind: 'post' | 'announcement' | 'poll'
  title: string
  body?: string | null
  headline?: string | null
  surface: string
  target_id?: string | null
  outcomeUnavailable?: boolean
  requires_ack?: boolean
  ack_deadline_at?: string | null
  acknowledged_by_actor?: boolean
  ack_report?: AckReportData | null
  poll?: FeedPollSummary | null
  created_at?: string
  pinned_until?: string | null
  author_id?: string
  channel_id?: string | null
  media_url?: string | null
  subjects?: FeedSubjectItem[]
}

const props = withDefaults(defineProps<{
  post: FeedPostItem
  subjects?: FeedSubjectItem[]
  ackBusy?: boolean
  ackError?: string | null
  ackForbidden?: boolean
  voteBusy?: boolean
  closeBusy?: boolean
  pollHasVoted?: boolean
  pollError?: string | null
  pollErrorRetryable?: boolean
  pollForbidden?: boolean
  pollCloseForbidden?: boolean
  ackReport?: AckReportData | null
  ackReportLoading?: boolean
  ackReportLoadingMore?: boolean
  ackReportDenied?: boolean
  ackReportError?: string | null
}>(), {
  subjects: undefined,
  ackBusy: false,
  ackError: null,
  ackForbidden: false,
  voteBusy: false,
  closeBusy: false,
  pollHasVoted: false,
  pollError: null,
  pollErrorRetryable: false,
  pollForbidden: false,
  pollCloseForbidden: false,
  ackReport: undefined,
  ackReportLoading: false,
  ackReportLoadingMore: false,
  ackReportDenied: undefined,
  ackReportError: null,
})

const emit = defineEmits<{
  (e: 'retry-outcome'): void
  (e: 'open-discussion', post: FeedPostItem): void
  (e: 'open-subject', subject: FeedSubjectItem): void
  (e: 'acknowledge', post: FeedPostItem): void
  (e: 'vote-poll', payload: { pollId: string; optionIds: string[] }): void
  (e: 'close-poll', payload: { pollId: string }): void
  (e: 'retry-poll', payload: { pollId: string }): void
  (e: 'toggle-ack-report', payload: { post: FeedPostItem; open: boolean }): void
  (e: 'retry-ack-report', post: FeedPostItem): void
  (e: 'load-more-ack-report', post: FeedPostItem): void
}>()

const discussionOpen = ref(false)
const ackReportOpen = ref(false)
const selectedOptionIds = ref<string[]>([])
const pollValidationError = ref<string | null>(null)

// Both ReadFeed and the standalone resolver project allowed subjects with a route.
const resolvedSubjects = computed(() => (props.subjects ?? props.post.subjects ?? []).map((subject) => ({
  ...subject,
  accessible: subject.accessible === true || (subject.accessible === undefined &&
    typeof subject.route === 'string' && subject.route.startsWith('/') && !subject.route.startsWith('//')),
})))
const audienceLabel = computed(() => formatFeedAudienceLabel(props.post.surface, props.post.target_id))
const restrictedAudience = computed(() => isRestrictedAudience(props.post.surface))
const safeMediaUrl = computed(() => (isSafeMediaUrl(props.post.media_url) ? props.post.media_url : null))
const effectiveAckReport = computed(() =>
  props.ackReport !== undefined ? props.ackReport : (props.post.ack_report ?? null),
)
const effectiveAckReportDenied = computed(() => {
  if (props.ackReportDenied !== undefined) return props.ackReportDenied
  if (props.ackReportError) return false
  return !effectiveAckReport.value
})

const formattedAckDeadline = computed(() => formatDateTime(props.post.ack_deadline_at))
const isAckOverdue = computed(() => {
  if (!props.post.requires_ack || props.post.acknowledged_by_actor || !props.post.ack_deadline_at) return false
  const ts = Date.parse(props.post.ack_deadline_at)
  return !Number.isNaN(ts) && ts < Date.now()
})

const isPollOpen = computed(() => Boolean(props.post.poll && props.post.poll.state === 'open' && !props.post.poll.closed_at))
const effectivePollHasVoted = computed(() => Boolean(props.pollHasVoted || props.post.poll?.has_voted))
const isPollVoteLocked = computed(() =>
  Boolean(isPollOpen.value && effectivePollHasVoted.value && !props.post.poll?.allow_vote_change),
)
const canSubmitVote = computed(() =>
  Boolean(
    isPollOpen.value &&
    !props.pollForbidden &&
    !isPollVoteLocked.value &&
    !props.voteBusy &&
    !props.closeBusy &&
    selectedOptionIds.value.length > 0,
  ),
)
const canShowCloseButton = computed(() =>
  Boolean(isPollOpen.value && props.post.poll?.can_close && !props.pollForbidden && !props.pollCloseForbidden),
)
const formattedPollClosesAt = computed(() => formatDateTime(props.post.poll?.closes_at))
const formattedPollClosedAt = computed(() => formatDateTime(props.post.poll?.closed_at))

const pollTotalBallots = computed(() => {
  const opts = props.post.poll?.options
  if (!opts || opts.length === 0) return 0
  return opts.reduce((sum, opt) => sum + Math.max(0, opt.votes ?? 0), 0)
})

const pollTotalDisplay = computed(() => {
  if (typeof props.post.poll?.vote_count === 'number') {
    return props.post.poll.vote_count
  }
  return pollTotalBallots.value
})

watch(
  () => [props.post.poll?.poll_id, props.post.poll?.state] as const,
  () => {
    selectedOptionIds.value = []
    pollValidationError.value = null
  },
)

function formatDateTime(raw: string | null | undefined): string | null {
  if (!raw) return null
  const date = new Date(raw)
  if (Number.isNaN(date.getTime())) return raw
  try {
    return new Intl.DateTimeFormat('ru-RU', {
      day: '2-digit',
      month: '2-digit',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
    }).format(date)
  } catch {
    return raw
  }
}

function getOptionPercent(votes?: number): number {
  const total = pollTotalBallots.value
  if (total <= 0) return 0
  return Math.round((Math.max(0, votes ?? 0) / total) * 100)
}

function formatSubjectLabel(subject: FeedSubjectItem): string {
  const display = subject.title || subject.subject_id
  if (subject.subject_type === 'event') {
    return `Событие в календаре: ${display}`
  }
  return `${subject.subject_type}: ${display}`
}

const card = ref<HTMLElement>()

function toggleDiscussion() {
  discussionOpen.value = !discussionOpen.value
  if (discussionOpen.value) {
    emit('open-discussion', props.post)
  } else {
    void nextTick(() => {
      card.value?.scrollIntoView?.({ block: 'nearest' })
      card.value?.querySelector<HTMLElement>('[data-feed-discussion-toggle]')?.focus({ preventScroll: true })
    })
  }
}

function toggleAckReport() {
  ackReportOpen.value = !ackReportOpen.value
  emit('toggle-ack-report', { post: props.post, open: ackReportOpen.value })
}

function closeAckReport() {
  ackReportOpen.value = false
  emit('toggle-ack-report', { post: props.post, open: false })
}

function onAckClick() {
  if (props.ackBusy || props.ackForbidden || props.post.acknowledged_by_actor) return
  emit('acknowledge', props.post)
}

function toggleOption(optionId: string) {
  if (!isPollOpen.value || isPollVoteLocked.value || props.pollForbidden || props.voteBusy || props.closeBusy) return
  pollValidationError.value = null
  if (props.post.poll?.allow_multiple) {
    const idx = selectedOptionIds.value.indexOf(optionId)
    if (idx >= 0) selectedOptionIds.value.splice(idx, 1)
    else selectedOptionIds.value.push(optionId)
  } else {
    selectedOptionIds.value = [optionId]
  }
}

function submitVote() {
  if (!props.post.poll || props.voteBusy || props.closeBusy || props.pollForbidden) return
  if (!isPollOpen.value) {
    pollValidationError.value = 'Опрос уже закрыт.'
    return
  }
  if (isPollVoteLocked.value) {
    pollValidationError.value = 'Вы уже проголосовали; изменение голоса отключено.'
    return
  }
  if (selectedOptionIds.value.length === 0) {
    pollValidationError.value = 'Выберите хотя бы один вариант ответа.'
    return
  }
  if (!props.post.poll.allow_multiple && selectedOptionIds.value.length > 1) {
    pollValidationError.value = 'Можно выбрать только один вариант ответа.'
    return
  }
  pollValidationError.value = null
  emit('vote-poll', { pollId: props.post.poll.poll_id, optionIds: [...selectedOptionIds.value] })
}

function requestClosePoll() {
  if (props.closeBusy || props.voteBusy || !props.post.poll || !isPollOpen.value || !canShowCloseButton.value) return
  pollValidationError.value = null
  emit('close-poll', { pollId: props.post.poll.poll_id })
}
</script>

<template>
  <article
    class="fx-feed-card"
    ref="card"
    :data-feed-post="post.id"
    :data-feed-kind="post.kind"
    :data-feed-surface="post.surface"
  >
    <header class="fx-feed-card__header">
      <div class="fx-feed-card__meta">
        <span class="fx-feed-card__badge" :data-kind="post.kind">
          {{ post.kind === 'announcement' ? 'Объявление' : post.kind === 'poll' ? 'Опрос' : 'Сообщение' }}
        </span>
        <span
          class="fx-feed-card__badge"
          :class="{ 'fx-feed-card__badge--restricted': restrictedAudience }"
          data-feed-post-audience
        >
          {{ audienceLabel }}
        </span>
        <span v-if="restrictedAudience" class="fx-feed-card__badge fx-feed-card__badge--restricted" data-feed-restricted-badge>
          Ограниченная аудитория
        </span>
        <span v-if="post.requires_ack && !post.outcomeUnavailable && !post.acknowledged_by_actor" class="fx-feed-card__badge fx-feed-card__badge--warn" data-feed-ack-pending-badge>
          Требует ознакомления
        </span>
        <span v-if="post.requires_ack && post.acknowledged_by_actor" class="fx-feed-card__badge" data-feed-ack-confirmed-badge>
          Подтверждено
        </span>
        <span
          v-if="post.requires_ack && formattedAckDeadline"
          class="fx-feed-card__badge"
          :class="{ 'fx-feed-card__badge--danger': isAckOverdue }"
          data-feed-ack-deadline
        >
          Срок: {{ formattedAckDeadline }}{{ isAckOverdue ? ' (просрочено)' : '' }}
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
    <p v-else-if="post.headline" class="fx-feed-card__body fx-feed-card__headline" data-feed-post-headline>
      {{ post.headline }}
    </p>

    <div v-if="safeMediaUrl" class="fx-feed-card__media">
      <img
        :src="safeMediaUrl"
        :alt="post.title"
        loading="lazy"
        decoding="async"
        class="fx-feed-card__img"
      >
    </div>

    <ul v-if="resolvedSubjects.length > 0" class="fx-feed-card__subjects" data-feed-subjects>
      <li
        v-for="subject in resolvedSubjects"
        :key="`${subject.subject_type}:${subject.subject_id}`"
        class="fx-feed-card__subject"
        :data-feed-subject="subject.subject_id"
        :data-feed-subject-type="subject.subject_type"
        :data-feed-subject-accessible="String(subject.accessible)"
      >
        <template v-if="subject.accessible">
          <FxButton
            size="tiny"
            secondary
            :data-feed-subject-event-link="subject.subject_type === 'event' ? subject.subject_id : undefined"
            @click="emit('open-subject', subject)"
          >
            {{ formatSubjectLabel(subject) }}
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
        <span class="fx-feed-card__badge" data-feed-poll-state>{{ isPollOpen ? 'Открыт' : 'Закрыт' }}</span>
        <span v-if="post.poll.is_anonymous" class="fx-feed-card__badge" data-feed-poll-anon-badge>Анонимный</span>
        <span v-if="post.poll.allow_multiple" class="fx-feed-card__badge">Несколько ответов</span>
        <span v-if="post.poll.allow_vote_change" class="fx-feed-card__badge">Можно переголосовать</span>
        <span v-if="effectivePollHasVoted" class="fx-feed-card__badge" data-feed-poll-voted-badge>Вы проголосовали</span>
        <span v-if="isPollOpen && formattedPollClosesAt" class="fx-feed-card__badge" data-feed-poll-closes-at>
          До: {{ formattedPollClosesAt }}
        </span>
        <span v-if="!isPollOpen && formattedPollClosedAt" class="fx-feed-card__badge" data-feed-poll-closed-at>
          Закрыт: {{ formattedPollClosedAt }}
        </span>
      </div>

      <FxAlert
        v-if="pollValidationError"
        type="warning"
        :title="pollValidationError"
        data-feed-poll-validation-error
      />

      <FxAlert
        v-if="pollError"
        type="error"
        :title="pollError"
        :retry-label="pollErrorRetryable && !pollForbidden ? 'Повторить' : ''"
        :retrying="voteBusy || closeBusy"
        data-feed-poll-error
        @retry="emit('retry-poll', { pollId: post.poll!.poll_id })"
      />

      <p v-if="!isPollOpen" class="fx-feed-card__subject-restricted" data-feed-poll-closed-note>
        Опрос завершён. Голосование недоступно.
      </p>
      <p v-else-if="isPollVoteLocked" class="fx-feed-card__subject-restricted" data-feed-poll-locked>
        Вы уже проголосовали; изменение голоса в этом опросе отключено.
      </p>

      <div v-if="isPollOpen && post.poll.options && !pollForbidden" class="fx-feed-card__poll-options" data-feed-poll-form>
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
            :disabled="isPollVoteLocked || voteBusy || closeBusy"
            @change="toggleOption(opt.option_id)"
          >
          <span>{{ opt.label }}</span>
        </label>
        <div class="fx-feed-card__poll-actions">
          <FxButton
            size="small"
            type="primary"
            :loading="voteBusy"
            :disabled="!canSubmitVote"
            data-feed-poll-vote-btn
            @click="submitVote"
          >
            {{ effectivePollHasVoted && post.poll.allow_vote_change ? 'Изменить голос' : 'Проголосовать' }}
          </FxButton>
        </div>
      </div>

      <div v-if="canShowCloseButton" class="fx-feed-card__poll-actions">
        <FxButton
          size="small"
          secondary
          :loading="closeBusy"
          :disabled="closeBusy || voteBusy"
          data-feed-poll-close-btn
          @click="requestClosePoll"
        >
          Закрыть опрос
        </FxButton>
      </div>

      <div v-if="post.poll.results_suppressed" class="fx-feed-card__subject-restricted" data-feed-poll-suppressed>
        Итоги скрыты до достижения порога анонимности
      </div>
      <div v-else-if="post.poll.options" class="fx-feed-card__poll-results-wrap">
        <ul class="fx-feed-card__poll-results" data-feed-poll-results>
          <li
            v-for="opt in post.poll.options"
            :key="opt.option_id"
            class="fx-feed-card__poll-result-item"
            :data-feed-poll-result-option="opt.option_id"
          >
            <div class="fx-feed-card__poll-result-row">
              <span>{{ opt.label }}</span>
              <span class="fx-feed-card__poll-result-count" data-feed-poll-result-count>
                {{ opt.votes ?? 0 }} ({{ getOptionPercent(opt.votes) }}%)
              </span>
            </div>
            <div class="fx-feed-card__poll-bar" aria-hidden="true">
              <div class="fx-feed-card__poll-bar-fill" :style="{ width: `${getOptionPercent(opt.votes)}%` }" />
            </div>
          </li>
        </ul>
        <p class="fx-feed-card__poll-total" data-feed-poll-total>
          Всего голосов: {{ pollTotalDisplay }}
        </p>
      </div>
    </section>

    <FxAlert
      v-if="ackError"
      type="error"
      :title="ackError"
      :retry-label="ackForbidden ? '' : 'Повторить'"
      :retrying="ackBusy"
      data-feed-ack-error
      @retry="onAckClick"
    />

    <FxAlert
      v-if="post.outcomeUnavailable"
      type="warning"
      title="Не удалось загрузить данные публикации"
      retry-label="Повторить"
      data-feed-outcome-error
      @retry="emit('retry-outcome')"
    />
    <footer class="fx-feed-card__footer">
      <FxButton
        v-if="post.requires_ack && !post.outcomeUnavailable && !post.acknowledged_by_actor && !ackForbidden"
        size="small"
        type="primary"
        :loading="ackBusy"
        :disabled="ackBusy"
        data-feed-ack-btn
        @click="onAckClick"
      >
        Ознакомлен
      </FxButton>
      <FxButton
        v-if="post.requires_ack && !post.outcomeUnavailable"
        size="small"
        secondary
        data-feed-ack-report-toggle
        @click="toggleAckReport"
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

    <AckReport
      v-if="ackReportOpen && post.requires_ack"
      :report="effectiveAckReport"
      :loading="ackReportLoading"
      :loading-more="ackReportLoadingMore"
      :denied="effectiveAckReportDenied"
      :error="ackReportError"
      @retry="emit('retry-ack-report', post)"
      @load-more="emit('load-more-ack-report', post)"
      @close="closeAckReport"
    />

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
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
}
.fx-feed-card__meta {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.fx-feed-card__badge {
  font-size: 12px;
  padding: 2px 8px;
  border-radius: 999px;
  background: var(--fx-surface-subtle, #f1f5f9);
  color: var(--fx-text-muted, #475569);
}
.fx-feed-card__badge--warn {
  background: var(--fx-warning-bg, #ffedd5);
  color: var(--fx-warning-text, #9a3412);
}
.fx-feed-card__badge--danger {
  background: #fee2e2;
  color: #991b1b;
}
.fx-feed-card__badge--restricted {
  background: var(--fx-warning-bg, #fef3c7);
  color: var(--fx-warning-text, #92400e);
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
.fx-feed-card__headline {
  color: var(--fx-text-muted, #475569);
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
  margin: 0;
  font-size: 12px;
  color: var(--fx-text-muted, #64748b);
  font-style: italic;
}
.fx-feed-card__poll {
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.fx-feed-card__poll-options {
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.fx-feed-card__poll-option {
  display: flex;
  align-items: center;
  gap: 8px;
}
.fx-feed-card__poll-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.fx-feed-card__poll-results-wrap {
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.fx-feed-card__poll-results {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.fx-feed-card__poll-result-item {
  display: flex;
  flex-direction: column;
  gap: 3px;
}
.fx-feed-card__poll-result-row {
  display: flex;
  justify-content: space-between;
  gap: 8px;
  font-size: 13px;
}
.fx-feed-card__poll-result-count {
  font-weight: 600;
  color: var(--fx-text-muted, #334155);
  white-space: nowrap;
}
.fx-feed-card__poll-bar {
  height: 6px;
  border-radius: 999px;
  background: var(--fx-surface-subtle, #e2e8f0);
  overflow: hidden;
}
.fx-feed-card__poll-bar-fill {
  height: 100%;
  background: var(--fx-accent, #2563eb);
  border-radius: 999px;
  transition: width 0.2s ease;
}
.fx-feed-card__poll-total {
  margin: 0;
  font-size: 12px;
  color: var(--fx-text-muted, #64748b);
}
.fx-feed-card__footer {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 8px;
}
.fx-feed-card__discussion {
  border-top: 1px solid var(--fx-border, #e2e8f0);
  padding-top: 10px;
}
@media (max-width: 767px) {
  .fx-feed-card__poll-option,
  .fx-feed-card__footer :deep(button),
  .fx-feed-card__poll-actions :deep(button) {
    min-height: 44px;
  }
}
</style>
