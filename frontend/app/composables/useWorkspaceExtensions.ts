import { inject } from 'vue'
import { workspaceExtensions } from '~/core/contracts/extensions'

export function useWorkspaceExtensions() {
  const extensions = inject(workspaceExtensions)
  if (!extensions) throw new Error('Workspace extensions are not registered')
  return extensions
}
