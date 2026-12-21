<script setup lang="ts">
export interface SigningQueueParty {
  partyId: string
  ordinal: number
  identityRef: string
  authorityRef: string
  required: boolean
  state: 'waiting' | 'ready' | 'confirmed' | 'refused' | 'expired'
  latestAttemptId?: string | null
  latestAttemptState?: string | null
}

export interface SigningQueueProps {
  envelopeRef: string
  envelopeState: string
  parties: SigningQueueParty[]
  refusalReason?: string | null
  vaultDeepLink?: string | null
  canRecreateVersion?: boolean
}

const props = defineProps<SigningQueueProps>()
const emit = defineEmits<{
  startAttempt: [partyId: string]
  recreateVersion: []
}>()
</script>

<template>
  <section class="signing-queue" data-testid="signing-queue">
    <header class="signing-queue__header">
      <h3>Очередь подписания</h3>
      <span data-testid="envelope-state">{{ props.envelopeState }}</span>
    </header>

    <p v-if="props.envelopeState === 'refused'" role="alert" data-testid="refusal-banner">
      Подписание отклонено{{ props.refusalReason ? `: ${props.refusalReason}` : '' }}.
      <button
        v-if="props.canRecreateVersion"
        type="button"
        data-testid="recreate-version-btn"
        @click="emit('recreateVersion')"
      >
        Создать новую версию
      </button>
    </p>

    <p v-else-if="props.envelopeState === 'expired'" role="status" data-testid="expired-banner">
      Срок попытки подписания истёк.
    </p>

    <ol class="signing-queue__list">
      <li
        v-for="party in props.parties"
        :key="party.partyId"
        :data-testid="`party-row-${party.ordinal}`"
      >
        <span>Шаг {{ party.ordinal }}</span>
        <span>{{ party.authorityRef }}</span>
        <strong :data-testid="`party-state-${party.ordinal}`">{{ party.state }}</strong>
        <span v-if="party.latestAttemptState" :data-testid="`attempt-state-${party.ordinal}`">
          ({{ party.latestAttemptState }})
        </span>
        <button
          v-if="party.state === 'ready'"
          type="button"
          :data-testid="`start-attempt-${party.ordinal}`"
          @click="emit('startAttempt', party.partyId)"
        >
          Отправить попытку
        </button>
      </li>
    </ol>

    <footer v-if="props.envelopeState === 'complete' && props.vaultDeepLink" data-testid="vault-link-footer">
      <a :href="props.vaultDeepLink" data-testid="vault-deep-link">Открыть в сейфе</a>
    </footer>
  </section>
</template>
