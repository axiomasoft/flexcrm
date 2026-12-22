import { defineAsyncComponent } from 'vue'

export const MessengerScreen = defineAsyncComponent(() => import('./MessengerScreen.vue'))
export const loadConversation = () => import('./Conversation.vue').then((module) => module.default)
export {
  CHANNEL_KIND_LABELS,
  MESSENGER_CATEGORY_OPTIONS,
  MESSENGER_KIND_ICONS,
  MESSENGER_KIND_LABELS,
  countUnreadConversations,
  describeMessengerError,
  filterMessengerItems,
  formatConversationSubtitle,
  formatConversationTime,
  getMessengerErrorStatus,
  isAccessDeniedError,
  matchesMessengerCategory,
  parseMessengerTimestamp,
  sortMessengerItems,
  sumUnreadMessages,
  type MessengerCategory,
  type MessengerEntryKind,
  type MessengerFilterOptions,
  type MessengerListItem,
} from './messengerList'
export {
  ChannelDirectorySchema,
  DiscussionHttpError,
  MessageRowSchema,
  describeDiscussionError,
  isDefinitiveDiscussionRejection,
  readDiscussionError,
  type ChannelDirectoryItem,
  type DiscussionErrorInfo,
} from './chatomClient'
