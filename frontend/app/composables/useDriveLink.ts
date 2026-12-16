import { useSessionStore } from '~/stores/session.store'

export function useDriveLink() {
  const session = useSessionStore()
  return (folder?: string | null, document?: string) => ({
    path: '/drive/files',
    query: {
      workspace: session.activeAccountId || undefined,
      company: session.activeCompanyId || undefined,
      folder: folder || undefined,
      document,
    },
  })
}
