import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { flushPromises, mount } from '@vue/test-utils'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { defineComponent, h, nextTick, ref, vaporInteropPlugin } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { FileRevision, Grant, Node, Share } from '@vaulter/vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import DriveInspector from '~/features/drive/DriveInspector.vue'

const mockJson = vi.fn()
const mockPage = vi.fn()
const mockNodeGet = vi.fn()
const mockTrash = vi.fn()
const mockRestore = vi.fn()
const mutationKey = vi.fn()
const mockTrashList = vi.fn()
const mockRevisions = vi.fn()
const mockRestoreRevision = vi.fn()
const mockAddRevision = vi.fn()
const mockCopy = vi.fn()
const mockDownload = vi.fn()
const mockDownloadRevision = vi.fn()
const mockGrantsList = vi.fn()
const mockGrantsListTagged = vi.fn()
const mockGrantsCreate = vi.fn()
const mockGrantsRevoke = vi.fn()
const mockSharesList = vi.fn()
const mockSharesCreate = vi.fn()
const mockSharesRevoke = vi.fn()
const mockRecordView = vi.fn()
let capturedOnDenied: (() => void) | undefined

vi.mock('~/features/drive/driveAdapter', () => ({
  isDriveDenied: (error: unknown) =>
    typeof error === 'object' && error !== null && 'status' in error
    && typeof error.status === 'number' && [401, 403, 404, 410].includes(error.status),
  createDriveAdapter: (options?: { signal: AbortSignal; onDenied: () => void }) => {
    capturedOnDenied = options?.onDenied
    const grantsApi = {
      list: mockGrantsList,
      listTagged: mockGrantsListTagged,
      create: mockGrantsCreate,
      revoke: mockGrantsRevoke,
    }
    const sharesApi = {
      list: mockSharesList,
      create: mockSharesCreate,
      revoke: mockSharesRevoke,
    }
    const filesApi = {
      revisions: mockRevisions,
      addRevision: mockAddRevision,
      restoreRevision: mockRestoreRevision,
      download: mockDownload,
      downloadRevision: mockDownloadRevision,
    }
    const nodesApi = {
      get: mockNodeGet,
      trash: mockTrash,
      restore: mockRestore,
      copy: mockCopy,
    }
    return {
      client: {
        nodes: nodesApi,
        files: filesApi,
        trash: { list: mockTrashList },
        grants: grantsApi,
        shares: sharesApi,
      },
      signal: options?.signal ?? new AbortController().signal,
      assertCurrent: () => undefined,
      json: mockJson,
      page: mockPage,
      recordView: mockRecordView,
      forMutation: (key: string) => {
        mutationKey(key)
        return { nodes: nodesApi, files: filesApi, grants: grantsApi, shares: sharesApi }
      },
    }
  },
}))

const DRIVE_ID = '00000000-0000-4000-8000-000000000010'
const FILE_ID = '00000000-0000-4000-8000-000000000001'
const USER_ID = '11111111-1111-4111-8111-111111111111'

function makeNode(overrides: Partial<Node> = {}): Node {
  return {
    id: FILE_ID,
    drive_id: DRIVE_ID,
    parent_id: '00000000-0000-4000-8000-000000000099',
    kind: 'file',
    name: 'Квартальный отчёт.pdf',
    etag: '"v2"',
    size_bytes: 4096,
    updated_at: '2026-12-22T12:00:00.000Z',
    viewer: { starred: false },
    abilities: {
      view: true,
      edit: true,
      download: true,
      create: false,
      move: true,
      copy: true,
      trash: true,
      manage: true,
      share: true,
      restore: false,
    },
    file: { revision_id: 'rev-2', revision_number: 2, size_bytes: 4096, mime_type: 'application/pdf' },
    ...overrides,
  } as Node
}

function makeRevision(overrides: Record<string, unknown> = {}): FileRevision {
  return {
    id: 'rev-2',
    node_id: FILE_ID,
    number: 2,
    is_head: true,
    size_bytes: 4096,
    created_at: '2026-12-22T12:00:00.000Z',
    scan_status: 'clean',
    ...overrides,
  } as unknown as FileRevision
}

function makeGrant(overrides: Partial<Grant> = {}): Grant {
  return {
    id: 'grant-1',
    node_id: FILE_ID,
    subject: { type: 'org_user', id: USER_ID },
    role: 'reader',
    role_version: 1,
    scope: 'item',
    expires_at: '2027-01-10T12:00:00.000Z',
    created_by: 'admin-user',
    created_at: '2026-12-20T10:00:00.000Z',
    ...overrides,
  }
}

function makeShare(overrides: Partial<Share> = {}): Share {
  return {
    id: 'share-1',
    node_id: FILE_ID,
    role: 'reader',
    role_version: 1,
    audience: 'authenticated',
    scope: 'item',
    expires_at: '2027-02-01T12:00:00.000Z',
    max_uses: null,
    use_count: 1,
    has_password: false,
    token_generation: 1,
    version: 1,
    etag: '"s1"',
    created_by: 'admin-user',
    created_at: '2026-12-20T10:00:00.000Z',
    ...overrides,
  }
}

function findButton(label: string, root: ParentNode = document.body): HTMLButtonElement | undefined {
  return Array.from(root.querySelectorAll('button')).find((b) => b.textContent?.trim() === label)
}

function findButtonByAria(ariaLabel: string, root: ParentNode = document.body): HTMLButtonElement | undefined {
  return root.querySelector<HTMLButtonElement>(`button[aria-label="${ariaLabel}"]`) ?? undefined
}

function findSummary(label: string): HTMLElement | undefined {
  return Array.from(document.body.querySelectorAll('summary')).find((s) => s.textContent?.trim() === label)
}

function findConfirmDialog(): HTMLElement | null {
  return document.body.querySelector<HTMLElement>('.confirm-dialog[role="dialog"]')
}

async function openDetails(label: string) {
  const summary = findSummary(label)
  expect(summary).toBeTruthy()
  const details = summary!.closest('details')!
  details.open = true
  details.dispatchEvent(new Event('toggle'))
  await flushPromises()
  await nextTick()
  return details
}

async function mountInspector(props: {
  driveId?: string
  nodeId?: string | null
  revisionId?: string | null
  allowRestore?: boolean
} = {}) {
  const onClose = vi.fn()
  const onChanged = vi.fn()
  const onDenied = vi.fn()
  const open = ref(true)
  const wrapper = mount(
    defineComponent({
      setup: () => () => h(NConfigProvider, null, {
        default: () => h(NMessageProvider, null, {
          default: () => open.value
            ? h(DriveInspector, {
                driveId: props.driveId ?? DRIVE_ID,
                nodeId: props.nodeId === undefined ? FILE_ID : props.nodeId,
                revisionId: props.revisionId ?? null,
                allowRestore: props.allowRestore ?? true,
                onClose,
                onChanged,
                onDenied,
              })
            : null,
        }),
      }),
    }),
    { attachTo: document.body, global: { plugins: [vaporInteropPlugin] } },
  )
  await flushPromises()
  await nextTick()
  return { wrapper, open, onClose, onChanged, onDenied }
}

describe('UI-09 · DriveInspector', () => {
  let confirmSpy: ReturnType<typeof vi.fn>
  let originalConfirm: typeof window.confirm | undefined

  beforeEach(() => {
    capturedOnDenied = undefined
    mutationKey.mockClear()
    originalConfirm = window.confirm
    confirmSpy = vi.fn(() => {
      throw new Error('window.confirm must not be used in DriveInspector')
    })
    Object.defineProperty(window, 'confirm', {
      configurable: true,
      writable: true,
      value: confirmSpy,
    })
    mockJson.mockReset().mockResolvedValue({
      node: makeNode(),
      capabilities: ['properties', 'access', 'grants', 'grant_add', 'grant_revoke', 'shares', 'share_add', 'share_revoke', 'revisions', 'revision_add', 'revision_restore', 'preview', 'activity', 'move', 'copy', 'trash'],
      sections: {
        access: [
          { kind: 'direct', role: 'owner', expiresAt: null },
          { kind: 'inherited', role: 'reader', expiresAt: '2027-03-01T10:00:00.000Z' },
        ],
      },
    })
    mockPage.mockReset().mockResolvedValue({ breadcrumbs: [{ id: 'root-1', name: 'Общий диск' }], items: [], total: 0, nextCursor: null })
    mockNodeGet.mockReset()
    mockTrash.mockReset().mockResolvedValue(undefined)
    mockRestore.mockReset().mockResolvedValue(makeNode())
    mockTrashList.mockReset().mockResolvedValue({ data: [], meta: { next_cursor: null } })
    mockRevisions.mockReset().mockResolvedValue({
      data: [
        makeRevision({ id: 'rev-2', number: 2, is_head: true, created_by: 'Иван Петров' }),
        makeRevision({ id: 'rev-1', number: 1, is_head: false, created_at: '2026-12-20T09:00:00.000Z', size_bytes: 1024, created_by: 'Анна Соколова' }),
      ],
      meta: { next_cursor: null },
    })
    mockRestoreRevision.mockReset().mockResolvedValue(makeRevision({ id: 'rev-3', number: 3, is_head: true }))
    mockAddRevision.mockReset()
    mockCopy.mockReset()
    mockDownload.mockReset()
    mockDownloadRevision.mockReset()
    mockGrantsList.mockReset().mockResolvedValue({ data: [makeGrant()], etag: '"g1"', meta: { next_cursor: null } })
    mockGrantsListTagged.mockReset().mockResolvedValue({ data: [makeGrant()], etag: '"g1"' })
    mockGrantsCreate.mockReset().mockResolvedValue(makeGrant({ id: 'grant-2' }))
    mockGrantsRevoke.mockReset().mockResolvedValue(undefined)
    mockSharesList.mockReset().mockResolvedValue([makeShare()])
    mockSharesCreate.mockReset().mockResolvedValue({ ...makeShare({ id: 'share-2' }), token: 'tok', url: 'https://app.test/s/tok' })
    mockSharesRevoke.mockReset().mockResolvedValue(undefined)
    mockRecordView.mockReset().mockResolvedValue(undefined)
  })

  afterEach(() => {
    if (originalConfirm === undefined) delete (window as { confirm?: unknown }).confirm
    else Object.defineProperty(window, 'confirm', { configurable: true, writable: true, value: originalConfirm })
    document.body.innerHTML = ''
  })

  it('contains no blocking browser dialogs in DriveInspector source', () => {
    const source = readFileSync(resolve(import.meta.dirname, '../../app/features/drive/DriveInspector.vue'), 'utf8')
    expect(source).not.toMatch(/window\.(confirm|alert|prompt)/)
  })

  it('renders file properties, access origin, fallback preview notice and returns focus on unmount', async () => {
    const trigger = document.createElement('button')
    trigger.textContent = 'Открыть свойства'
    document.body.appendChild(trigger)
    trigger.focus()

    mockJson.mockResolvedValueOnce({
      node: makeNode(),
      capabilities: ['properties', 'access'],
      sections: {
        access: [
          { kind: 'direct', role: 'owner', expiresAt: null },
          { kind: 'inherited', role: 'reader', expiresAt: '2027-03-01T10:00:00.000Z' },
        ],
      },
    })

    const { wrapper } = await mountInspector()
    expect(document.body.textContent).toContain('Квартальный отчёт.pdf')
    expect(document.body.textContent).toContain('Прямой доступ · Владелец')
    expect(document.body.textContent).toContain('По наследованию · Читатель')
    expect(document.body.textContent).toContain('Предпросмотр недоступен.')
    expect(findSummary('Предпросмотр')).toBeUndefined()

    wrapper.unmount()
    expect(document.activeElement).toBe(trigger)
  })

  it('confirms moving a file to trash via accessible popover without window.confirm', async () => {
    const { wrapper, onChanged, onClose } = await mountInspector()

    const trashTrigger = findButton('В корзину')
    expect(trashTrigger).toBeTruthy()
    trashTrigger!.click()
    await nextTick()

    const dialog = findConfirmDialog()
    expect(dialog?.textContent).toContain('Переместить «Квартальный отчёт.pdf» в корзину?')
    expect(mockTrash).not.toHaveBeenCalled()

    // Cancel leaves item untouched
    findButton('Отмена', dialog!)?.click()
    await nextTick()
    expect(mockTrash).not.toHaveBeenCalled()
    expect(findConfirmDialog()).toBeNull()

    // Confirm executes trash
    trashTrigger!.click()
    await nextTick()
    const dialogAgain = findConfirmDialog()!
    findButton('В корзину', dialogAgain)?.click()
    await flushPromises()

    expect(mockTrash).toHaveBeenCalledWith(FILE_ID, { etag: '"v2"' })
    expect(onChanged).toHaveBeenCalledTimes(1)
    expect(onClose).toHaveBeenCalledTimes(1)
    expect(confirmSpy).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('shows revision history with authors, alerts on missing pinned revision, and confirms restore via popover', async () => {
    const { wrapper, onChanged } = await mountInspector({ revisionId: 'rev-missing' })
    expect(document.body.textContent).toContain('Версия 2')
    expect(document.body.textContent).toContain('Иван Петров')
    expect(document.body.textContent).toContain('Анна Соколова')
    expect(document.body.querySelector('[role="alert"]')?.textContent).toContain('Закреплённая версия недоступна.')

    const oldRow = document.body.querySelector('[data-revision="rev-1"]')!
    const restoreBtn = findButton('Восстановить версию', oldRow)!
    restoreBtn.click()
    await nextTick()

    const dialog = findConfirmDialog()!
    expect(dialog.textContent).toContain('Восстановить версию 1?')
    expect(dialog.textContent).toContain('Текущая версия 2 останется в истории')
    expect(mockRestoreRevision).not.toHaveBeenCalled()

    // Confirm restore
    findButton('Восстановить', dialog)!.click()
    await flushPromises()
    expect(mockRestoreRevision).toHaveBeenCalledWith(FILE_ID, 'rev-1', { etag: '"v2"' })
    expect(onChanged).toHaveBeenCalledTimes(1)
    expect(confirmSpy).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('shows the projected revision before opening history and requires a fresh confirmation after a head change', async () => {
    const { wrapper } = await mountInspector()
    const summary = () => document.querySelector('.summary-block')!.textContent
    expect(summary()).toContain('Версия 2')
    expect(mockRevisions).not.toHaveBeenCalled()
    await openDetails('История версий')
    findButton('Восстановить версию')!.click()
    await nextTick()
    expect(findConfirmDialog()?.textContent).toContain('Текущая версия 2')

    mockJson.mockResolvedValue({
      node: makeNode({ etag: '"v3"', file: { ...makeNode().file!, revision_id: 'rev-3', revision_number: 3 } }),
      capabilities: ['activity', 'revisions', 'revision_restore'],
      sections: { access: [] },
    })
    mockRevisions.mockResolvedValue({
      data: [makeRevision({ id: 'rev-3', number: 3 }), makeRevision({ id: 'rev-1', number: 1, is_head: false })],
      meta: { next_cursor: null },
    })
    await openDetails('Журнал')
    expect(mockRevisions).toHaveBeenCalledTimes(2)
    expect(summary()).toContain('Версия 3')
    expect(document.querySelector('[data-revision="rev-2"]')).toBeNull()
    expect(findConfirmDialog()).toBeNull()
    expect(mockRestoreRevision).not.toHaveBeenCalled()
    findButton('Восстановить версию')!.click()
    await nextTick()
    expect(findConfirmDialog()?.textContent).toContain('Текущая версия 3')
    findButton('Восстановить', findConfirmDialog()!)!.click()
    await flushPromises()
    expect(mockRestoreRevision).toHaveBeenCalledWith(FILE_ID, 'rev-1', { etag: '"v3"' })
    wrapper.unmount()
  })

  it('invalidates restore confirmation even if only the ETag changed', async () => {
    const { wrapper } = await mountInspector({ revisionId: 'rev-1' })
    findButton('Восстановить версию')!.click()
    await nextTick()
    expect(findConfirmDialog()).toBeTruthy()
    mockJson.mockResolvedValueOnce({
      node: makeNode({ etag: '"updated"' }),
      capabilities: ['activity', 'revisions', 'revision_restore'],
      sections: { access: [] },
    })
    await openDetails('Журнал')
    expect(mockRevisions).toHaveBeenCalledTimes(2)
    expect(findConfirmDialog()).toBeNull()
    expect(findButton('Восстановить версию')!.getAttribute('aria-expanded')).toBe('false')
    expect(mockRestoreRevision).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('rejects history that disagrees with the inspector snapshot', async () => {
    const { wrapper } = await mountInspector()
    mockRevisions.mockResolvedValueOnce({
      data: [makeRevision({ id: 'rev-3', number: 3 }), makeRevision({ is_head: false })],
      meta: { next_cursor: null },
    })
    await openDetails('История версий')
    expect(findButton('Восстановить версию')).toBeUndefined()
    expect(findButton('Обновить')).toBeTruthy()
    wrapper.unmount()
  })

  it('dismisses the close confirmation when an in-flight command ends with 422', async () => {
    let refuse!: (failure: unknown) => void
    mockRestoreRevision.mockReturnValueOnce(new Promise((_, reject) => { refuse = reject }))
    const { wrapper, onClose } = await mountInspector({ revisionId: 'rev-1' })
    findButton('Восстановить версию')!.click()
    await nextTick()
    findButton('Восстановить', findConfirmDialog()!)!.click()
    await nextTick()
    document.querySelector<HTMLButtonElement>('.n-drawer-header .n-base-close')!.click()
    await nextTick()
    const sheet = wrapper.findAllComponents(FxSheet).find(s => s.props('title') === 'Результат не подтверждён')!
    expect(sheet.props('show')).toBe(true)
    refuse({ status: 422 })
    await flushPromises()
    expect(sheet.props('show')).toBe(false)
    expect(document.body.textContent).toContain('Сервер отклонил запрос')
    expect(findButton('Повторить отправку')).toBeUndefined()
    expect(findButton('Обновить')).toBeTruthy()
    expect(onClose).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('requires FxSheet confirmation when closing with an unconfirmed pending command', async () => {
    mockRestoreRevision.mockRejectedValueOnce(new Error('network drop'))
    const { wrapper, onClose } = await mountInspector({ revisionId: 'rev-1' })

    const oldRow = document.body.querySelector('[data-revision="rev-1"]')!
    findButton('Восстановить версию', oldRow)!.click()
    await nextTick()
    findButton('Восстановить', findConfirmDialog()!)!.click()
    await flushPromises()

    expect(document.body.textContent).toContain('Результат не подтверждён')
    expect(findButton('Повторить отправку')).toBeTruthy()

    // Attempt to close drawer via close icon button
    const closeBtn = document.body.querySelector<HTMLButtonElement>('.n-drawer-header .n-base-close')!
    closeBtn.click()
    await nextTick()

    expect(onClose).not.toHaveBeenCalled()
    expect(document.body.textContent).toContain('Восстановление версии')

    // Stay keeps drawer open
    findButton('Вернуться')!.click()
    await nextTick()
    expect(onClose).not.toHaveBeenCalled()

    // Try again and confirm closing without retry
    closeBtn.click()
    await nextTick()
    findButton('Закрыть без повтора')!.click()
    await nextTick()
    expect(onClose).toHaveBeenCalledTimes(1)
    expect(confirmSpy).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('confirms granting access and revoking grants via non-blocking dialogs', async () => {
    const { wrapper } = await mountInspector()
    const details = await openDetails('Управление доступом')

    // Revoke existing grant requires popover confirmation and preserves aria-label
    const revokeBtn = findButtonByAria(`Revoke org_user#${USER_ID}`, details)!
    expect(revokeBtn).toBeTruthy()
    revokeBtn.click()
    await nextTick()
    const popover = findConfirmDialog()!
    expect(popover.textContent).toContain(`Отозвать доступ у org_user#${USER_ID}?`)
    expect(mockGrantsRevoke).not.toHaveBeenCalled()

    findButton('Отозвать', popover)!.click()
    await flushPromises()
    expect(mockGrantsRevoke).toHaveBeenCalledWith(FILE_ID, 'grant-1', { etag: '"g1"' })

    // Re-open grants after reload and submit a new grant
    await flushPromises()
    const form = details.querySelector('form')!
    const input = form.querySelector<HTMLInputElement>('input:not([type="datetime-local"])')!
    input.value = USER_ID
    input.dispatchEvent(new Event('input', { bubbles: true }))
    await nextTick()

    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await nextTick()
    expect(mockGrantsCreate).not.toHaveBeenCalled()
    expect(document.body.textContent).toContain('Подтверждение выдачи прав')
    expect(document.body.textContent).toContain(USER_ID)

    findButton('Выдать права')!.click()
    await flushPromises()
    expect(mockGrantsCreate).toHaveBeenCalledTimes(1)
    expect(confirmSpy).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('confirms creating and revoking share links and validates expiry', async () => {
    const { wrapper } = await mountInspector()
    const details = await openDetails('Поделиться ссылкой')

    // Revoke share requires popover confirmation explaining old link stops working
    const revokeBtn = findButton('Отозвать', details)!
    revokeBtn.click()
    await nextTick()
    const popover = findConfirmDialog()!
    expect(popover.textContent).toContain('Отозвать ссылку доступа?')
    expect(popover.textContent).toContain('старой ссылкой')
    expect(mockSharesRevoke).not.toHaveBeenCalled()

    findButton('Отозвать', popover)!.click()
    await flushPromises()
    expect(mockSharesRevoke).toHaveBeenCalledWith(FILE_ID, 'share-1', { etag: '"s1"' })

    // Submit without expiry does NOT open confirmation or call create
    const form = details.querySelector('form')!
    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await nextTick()
    expect(document.body.textContent).not.toContain('Подтверждение создания ссылки')
    expect(mockSharesCreate).not.toHaveBeenCalled()

    // Submit with valid future expiry opens FxSheet confirmation
    const expiryInput = form.querySelector<HTMLInputElement>('input[type="datetime-local"]')!
    expiryInput.value = '2030-05-01T12:00'
    expiryInput.dispatchEvent(new Event('input', { bubbles: true }))
    await nextTick()
    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await nextTick()
    expect(document.body.textContent).toContain('Подтверждение создания ссылки')
    expect(document.body.textContent).toContain('Только вошедшие пользователи')
    expect(mockSharesCreate).not.toHaveBeenCalled()

    findButton('Создать ссылку')!.click()
    await flushPromises()
    expect(mockSharesCreate).toHaveBeenCalledTimes(1)
    expect(document.body.textContent).toContain('Скопируйте ссылку сейчас')
    expect(confirmSpy).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  describe.each([false, true])('access write (share = %s)', (publish) => {
    it.each([409, 412, undefined])('handles status %s locally and refreshes the list without another write', async (status) => {
      const create = publish ? mockSharesCreate : mockGrantsCreate
      const list = publish ? mockSharesList : mockGrantsListTagged
      create.mockRejectedValueOnce(Object.assign(new Error('lost response'), { status }))
      const { wrapper } = await mountInspector()
      const details = await openDetails(publish ? 'Поделиться ссылкой' : 'Управление доступом')
      const form = details.querySelector('form')!
      const input = form.querySelector<HTMLInputElement>(publish ? 'input[type="datetime-local"]' : 'input:not([type="datetime-local"])')!
      input.value = publish ? '2030-05-01T12:00' : USER_ID
      input.dispatchEvent(new Event('input', { bubbles: true }))
      await nextTick()
      form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
      await nextTick()
      findButton(publish ? 'Создать ссылку' : 'Выдать права')!.click()
      await flushPromises()
      expect(document.querySelector('.fx-alert')?.textContent).toContain(status ? 'Данные изменились' : 'Не удалось подтвердить')
      expect(document.body.textContent).not.toContain('Скопируйте ссылку сейчас')
      findButton('Обновить')!.click()
      await flushPromises()
      expect(list).toHaveBeenCalledTimes(2)
      expect(create).toHaveBeenCalledTimes(1)
      expect(findButton('Обновить')).toBeUndefined()
      wrapper.unmount()
    })
  })

  it('shows Russian error and retry button when read-only grants/shares fail to load', async () => {
    mockGrantsListTagged.mockRejectedValueOnce(Object.assign(new Error('boom'), { status: 500 }))
    const { wrapper } = await mountInspector()
    await openDetails('Управление доступом')
    expect(document.body.textContent).toContain('Не удалось загрузить права доступа.')
    expect(document.body.textContent).not.toContain('Could not load grants')

    findButton('Повторить')!.click()
    await flushPromises()
    expect(mockGrantsListTagged).toHaveBeenCalledTimes(2)
    expect(document.body.textContent).not.toContain('Не удалось загрузить права доступа.')
    wrapper.unmount()
  })

  it('renders read-only grants with Russian scope label, author and revoke confirmation', async () => {
    mockJson.mockResolvedValueOnce({
      node: makeNode({ abilities: { ...makeNode().abilities, manage: true } }),
      capabilities: ['properties', 'access', 'grants', 'grant_revoke'],
      sections: { access: [{ kind: 'direct', role: 'owner', expiresAt: null }] },
    })
    mockGrantsListTagged.mockResolvedValueOnce({
      data: [makeGrant({ scope: 'subtree', created_by: 'admin-uuid' })],
      etag: '"g1"',
    })
    const { wrapper } = await mountInspector()
    const details = await openDetails('Управление доступом')
    expect(details.textContent).toContain('С вложенными объектами')
    expect(details.textContent).toContain('admin-uuid')

    findButtonByAria(`Revoke org_user#${USER_ID}`, details)!.click()
    await nextTick()
    findButton('Отозвать', findConfirmDialog()!)!.click()
    await flushPromises()
    expect(mockGrantsRevoke).toHaveBeenCalledWith(FILE_ID, 'grant-1', { etag: '"g1"' })
    wrapper.unmount()
  })

  it('fails closed on 403/404 without leaking file name or showing retry button', async () => {
    mockJson.mockRejectedValueOnce(Object.assign(new Error('forbidden'), { status: 403 }))
    const { wrapper, onDenied } = await mountInspector()

    expect(document.body.textContent).toContain('Объект недоступен.')
    expect(document.body.textContent).not.toContain('Квартальный отчёт.pdf')
    expect(findButton('Обновить')).toBeUndefined()
    expect(onDenied).toHaveBeenCalledTimes(1)
    expect(capturedOnDenied).toBeTypeOf('function')
    wrapper.unmount()
  })

  it('shows conflict alert with retry button on 409 and recovers after transient 500', async () => {
    mockJson
      .mockRejectedValueOnce(Object.assign(new Error('server error'), { status: 500 }))
      .mockResolvedValueOnce({
        node: makeNode(),
        capabilities: ['properties', 'access', 'trash'],
        sections: { access: [{ kind: 'direct', role: 'owner', expiresAt: null }] },
      })
    const { wrapper } = await mountInspector()

    expect(document.body.textContent).toContain('Не удалось подтвердить результат')
    findButton('Обновить')!.click()
    await flushPromises()
    expect(document.body.textContent).toContain('Квартальный отчёт.pdf')

    // Now trigger 409 conflict on trash
    mockTrash.mockRejectedValueOnce(Object.assign(new Error('conflict'), { status: 409 }))
    findButton('В корзину')!.click()
    await nextTick()
    findButton('В корзину', findConfirmDialog()!)!.click()
    await flushPromises()
    expect(document.body.textContent).toContain('Объект изменился или имя занято')
    expect(findButton('Обновить')).toBeTruthy()
    wrapper.unmount()
  })

  it.each([undefined, 'archive'])('replays a lost trash restore receipt with the original key and destination %s', async (target) => {
    const item = makeNode({ abilities: { ...makeNode().abilities, restore: true } })
    const folder = makeNode({ id: 'archive', kind: 'folder', name: 'Архив' })
    mockPage.mockResolvedValue({ items: [folder], breadcrumbs: [], nextCursor: null })
    mockNodeGet.mockResolvedValue(folder)
    mockTrashList.mockResolvedValueOnce({ data: [item], meta: { next_cursor: null } })
    mockRestore.mockRejectedValueOnce(new Error('lost response'))
      .mockResolvedValueOnce(makeNode({ parent_id: target ?? item.parent_id }))
    const { wrapper, onChanged } = await mountInspector({ nodeId: null })
    if (target) {
      findButton('Восстановить в папку')!.click()
      await flushPromises()
      document.querySelector<HTMLElement>('.vaulter-folder-picker__item')!.click()
      await flushPromises()
      findButton('Восстановить сюда')!.click()
    } else {
      findButton('На прежнее место')!.click()
    }
    await flushPromises()
    expect(onChanged).not.toHaveBeenCalled()
    expect(findButton('На прежнее место')!.disabled).toBe(true)
    findButton('Повторить отправку')!.click()
    await flushPromises()
    const request = [FILE_ID, { etag: '"v2"', onConflict: 'fail', destinationId: target }]
    expect(mockRestore.mock.calls).toEqual([request, request])
    const key = mutationKey.mock.calls[0]![0]
    expect(key).toBeTruthy()
    expect(mutationKey.mock.calls).toEqual([[key], [key]])
    expect(onChanged).toHaveBeenCalledTimes(1)
    expect(document.body.textContent).toContain('Корзина пуста')
    expect(findButton('Повторить отправку')).toBeUndefined()
    wrapper.unmount()
  })

  it('handles trash listing, deleted metadata, direct restore and 409 conflict fallback', async () => {
    const trashedItem = makeNode({
      id: 'trash-1',
      name: 'Старый контракт.pdf',
      abilities: { ...makeNode().abilities, restore: true },
    }) as Node & { deleted_at?: string; original_path?: string }
    trashedItem.deleted_at = '2026-12-21T15:00:00.000Z'
    trashedItem.original_path = '/Договоры'
    mockTrashList.mockResolvedValue({ data: [trashedItem], meta: { next_cursor: null } })
    mockRestore.mockRejectedValueOnce(Object.assign(new Error('conflict'), { status: 409 }))

    const { wrapper } = await mountInspector({ nodeId: null, allowRestore: true })
    expect(document.body.textContent).toContain('Старый контракт.pdf')
    expect(document.body.textContent).toContain('Из: /Договоры')
    expect(document.body.textContent).toContain('Удалён')

    findButton('На прежнее место')!.click()
    await flushPromises()
    expect(mockRestore).toHaveBeenCalledWith('trash-1', { etag: '"v2"', onConflict: 'fail' })
    expect(document.body.textContent).toContain('Имя занято или исходная папка недоступна')
    // Item remains available so user can pick a new destination folder
    expect(findButton('Восстановить в папку')).toBeTruthy()
    wrapper.unmount()
  })
})
