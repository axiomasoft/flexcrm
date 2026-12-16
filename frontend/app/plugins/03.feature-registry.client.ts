import { defineNuxtPlugin } from '#app'
import { defineAsyncComponent } from 'vue'
import { workspaceExtensions } from '~/core/contracts/extensions'

export default defineNuxtPlugin({
  name: 'workspace-extensions',
  setup({ vueApp }) {
    vueApp.provide(workspaceExtensions, {
      taskExtensions: [],
      panelViews: {
        task: defineAsyncComponent(() => import('~/features/tasks').then((m) => m.loadTaskPanel())),
        project: defineAsyncComponent(() =>
          import('~/features/projects').then((m) => m.loadProjectPanel()),
        ),
      },
      EmbeddedRail: defineAsyncComponent(() =>
        import('~/features/messenger').then((m) => m.MessengerScreen),
      ),
      Conversation: defineAsyncComponent(() =>
        import('~/features/messenger').then((m) => m.loadConversation()),
      ),
    })
  },
})
