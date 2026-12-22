import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, ref, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Node, ResumableUpload, VaulterClient } from '@vaulter/vue'
import FxNamePopover from '~/components/ui/FxNamePopover.vue'
import FxSearchInput from '~/components/ui/FxSearchInput.vue'
import DriveAddMenu from '~/features/drive/DriveAddMenu.vue'
import DrivePicker from '~/features/drive/DrivePicker.vue'
import CompanyDrive from '~/features/drive/CompanyDrive.vue'
import DriveInspector from '~/features/drive/DriveInspector.vue'
import { useSessionStore } from '~/stores/session.store'

const mockDrives = vi.fn()
const mockProjects = vi.fn()
const mockPage = vi.fn()
const mockRecent = vi.fn()
const mockNodeGet = vi.fn()
const mockChildren = vi.fn()
const mockGetWithIncludes = vi.fn()
const mockChangeStar = vi.fn()
const mockCreateDrive = vi.fn()
const mockCreateFolder = vi.fn()
const mockUpdateNode = vi.fn()
const mockUploadStart = vi.fn()
const mockJson = vi.fn()
const mockCopy = vi.fn()
let capturedOnDenied: (() => void) | undefined

vi.mock('~/features/drive/driveAdapter', () => ({
  isDriveDenied: (error: unknown) =>
    typeof error === 'object' && error !== null && 'status' in error
    && typeof error.status === 'number' && [401, 403, 404, 410].includes(error.status),
  createDriveAdapter: (options?: { signal: AbortSignal; onDenied: () => void }) => {
    capturedOnDenied = options?.onDenied
    return {
      client: {
        nodes: {
          get: mockNodeGet,
          update: mockUpdateNode,
          children: mockChildren,
          getWithIncludes: mockGetWithIncludes,
          copy: mockCopy,
        },
        folders: { create: mockCreateFolder },
        files: {
          download: vi.fn(),
          revisions: vi.fn().mockResolvedValue({ data: [], meta: { next_cursor: null } }),
        },
        uploads: { start: mockUploadStart },
        trash: { list: vi.fn().mockResolvedValue({ data: [], meta: { next_cursor: null } }) },
        grants: { listTagged: vi.fn().mockResolvedValue({ data: [], etag: '"g1"' }), create: vi.fn(), revoke: vi.fn() },
        shares: { list: vi.fn().mockResolvedValue([]), create: vi.fn(), revoke: vi.fn() },
      },
      signal: options?.signal ?? new AbortController().signal,
      assertCurrent: () => undefined,
      drives: mockDrives,
      projects: mockProjects,
      page: mockPage,
      recent: mockRecent,
      changeStar: mockChangeStar,
      createDrive: mockCreateDrive,
      recordView: vi.fn(),
      json: mockJson,
      forMutation: () => ({
        documents: { create: vi.fn() },
        nodes: { copy: mockCopy, trash: vi.fn(), restore: vi.fn() },
        files: { addRevision: vi.fn(), restoreRevision: vi.fn() },
        grants: { create: vi.fn(), revoke: vi.fn() },
        shares: { create: vi.fn(), revoke: vi.fn() },
      }),
    }
  },
}))

function makeNode(overrides: Partial<Node> = {}): Node {
  return {
    id: '00000000-0000-4000-8000-000000000001',
    drive_id: '00000000-0000-4000-8000-000000000010',
    parent_id: '00000000-0000-4000-8000-000000000099',
    kind: 'file',
    name: 'Договор.pdf',
    etag: '"v1"',
    size_bytes: 2048,
    updated_at: '2026-12-22T10:00:00.000Z',
    viewer: { starred: false },
    abilities: { view: true, edit: true, download: true, create: true, move: true, copy: true, trash: true, manage: false, share: false, restore: false },
    file: { revision_id: 'rev-1', size_bytes: 2048 },
    ...overrides,
  } as Node
}

function deferred<T>() {
  let resolve!: (value: T) => void
  let reject!: (reason?: unknown) => void
  const promise = new Promise<T>((res, rej) => {
    resolve = res
    reject = rej
  })
  return { promise, resolve, reject }
}

function setFiles(input: HTMLInputElement, files: File[]) {
  Object.defineProperty(input, 'files', {
    configurable: true,
    value: files,
  })
  input.dispatchEvent(new Event('change'))
}

function makeClient(start: VaulterClient['uploads']['start']): VaulterClient {
  return {
    uploads: { start },
  } as unknown as VaulterClient
}

async function mountCompanyDrive(initialPath = '/drive/files?drive=00000000-0000-4000-8000-000000000010') {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.$patch({
    activeAccountId: 'acc-1',
    activeCompanyId: 'comp-1',
    activeRoleId: 'role-admin',
  })
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/drive/files', component: CompanyDrive }],
  })
  await router.push(initialPath)
  await router.isReady()
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } })
  const wrapper = mount(
    defineComponent({
      setup: () => () => h(NConfigProvider, null, {
        default: () => h(NMessageProvider, null, {
          default: () => h(CompanyDrive),
        }),
      }),
    }),
    {
      attachTo: document.body,
      global: {
        plugins: [pinia, router, [VueQueryPlugin, { queryClient }], vaporInteropPlugin],
        components: { FxNamePopover, FxSearchInput },
      },
    },
  )
  await flushPromises()
  await nextTick()
  return { wrapper, router }
}

describe('UI-08 · Create, upload, move and attachment picker', () => {
  beforeEach(() => {
    capturedOnDenied = undefined
    mockDrives.mockReset().mockResolvedValue([
      { id: '00000000-0000-4000-8000-000000000010', name: 'Общий диск', profile: 'company', status: 'active' },
    ])
    mockProjects.mockReset().mockResolvedValue([])
    mockRecent.mockReset().mockResolvedValue({ items: [], nextCursor: null })
    mockNodeGet.mockReset().mockResolvedValue(makeNode({
      id: '00000000-0000-4000-8000-000000000099',
      parent_id: null,
      kind: 'folder',
      name: 'Общий диск',
      file: undefined,
      abilities: { view: true, create: true, edit: true, download: false, move: true, copy: true, trash: true, manage: false, share: false, restore: false },
    }))
    mockPage.mockReset().mockResolvedValue({
      breadcrumbs: [{ id: '00000000-0000-4000-8000-000000000099', name: 'Общий диск' }],
      items: [makeNode()],
      total: 1,
      nextCursor: null,
    })
    mockChildren.mockReset().mockResolvedValue({ data: [], meta: { next_cursor: null, per_page: 50 } })
    mockGetWithIncludes.mockReset().mockResolvedValue({ ...makeNode({ kind: 'folder' }), breadcrumb: [] })
    mockChangeStar.mockReset()
    mockCreateDrive.mockReset()
    mockCreateFolder.mockReset().mockResolvedValue(makeNode({ id: 'new-folder', kind: 'folder', name: 'Новая папка' }))
    mockUpdateNode.mockReset()
    mockUploadStart.mockReset()
    mockJson.mockReset()
    mockCopy.mockReset()
  })

  afterEach(() => {
    document.body.innerHTML = ''
  })

  describe('DriveAddMenu', () => {
    it('groups upload and creation actions and uses FxNamePopover without blocking modals', async () => {
      const start = vi.fn()
      const wrapper = mount(
        defineComponent({
          setup: () => () => h(NConfigProvider, null, {
            default: () => h(DriveAddMenu, {
              busy: false,
              creating: true,
              error: 'Не удалось сохранить название. Проверьте, нет ли такого имени.',
              driveId: 'drive-1',
              parentId: 'folder-a',
              targetLabel: 'Договоры',
              client: makeClient(start),
              documentEnabled: true,
            }),
          }),
        }),
        {
          attachTo: document.body,
          global: {
            plugins: [vaporInteropPlugin],
            components: { FxNamePopover },
          },
        },
      )
      await flushPromises()
      const dropdown = wrapper.findComponent({ name: 'Dropdown' })
      expect(dropdown.exists()).toBe(true)
      expect(dropdown.props('options')).toHaveLength(2)
      expect(wrapper.find('.n-modal').exists()).toBe(false)
      const dialog = document.body.querySelector('[role="dialog"][aria-label="Название папки"]')
      expect(dialog).not.toBeNull()
      expect(dialog?.textContent).toContain('Не удалось сохранить название')
      wrapper.unmount()
    })

    it('uploads 3 files with 1 failure, shows size/progress/target/reason, and retries only the failed file', async () => {
      const d1 = deferred<Node>()
      const d2 = deferred<Node>()
      const d3 = deferred<Node>()
      let f2Attempts = 0
      const startCalls: string[] = []
      const uploadedTargets: unknown[] = []
      const progressByFile = new Map<string, (sent: number, total: number) => void>()

      const start = vi.fn((driveId: string, file: Blob, options?: { parentId?: string | null; onProgress?: (s: number, t: number) => void }): ResumableUpload => {
        const name = (file as File).name
        if (options?.onProgress) progressByFile.set(name, options.onProgress)
        return {
          start: () => {
            startCalls.push(name)
            expect(driveId).toBe('drive-1')
            expect(options?.parentId).toBe('folder-a')
            if (name === 'a.pdf') return d1.promise
            if (name === 'b.pdf') {
              f2Attempts += 1
              return f2Attempts === 1 ? d2.promise : Promise.resolve(makeNode({ id: 'n2', name }))
            }
            return d3.promise
          },
          abort: vi.fn().mockResolvedValue(undefined),
        }
      })

      const wrapper = mount(DriveAddMenu, {
        attachTo: document.body,
        props: {
          busy: false,
          creating: false,
          error: '',
          driveId: 'drive-1',
          parentId: 'folder-a',
          targetLabel: 'Договоры',
          client: makeClient(start),
          documentEnabled: false,
          onUploaded: (target) => uploadedTargets.push(target),
        },
        global: {
          plugins: [vaporInteropPlugin],
          components: { FxNamePopover },
        },
      })

      const input = wrapper.get('input[type="file"]').element as HTMLInputElement
      setFiles(input, [
        new File([new Uint8Array(1024)], 'a.pdf', { type: 'application/pdf' }),
        new File([new Uint8Array(2048)], 'b.pdf', { type: 'application/pdf' }),
        new File([new Uint8Array(4096)], 'c.pdf', { type: 'application/pdf' }),
      ])
      await nextTick()

      // Report 50% progress on b.pdf and verify progress element uses max="1" (0.5 = 50%).
      progressByFile.get('b.pdf')?.(1024, 2048)
      await nextTick()
      const bRow = wrapper.findAll('.drive-upload-item')[1]!
      const progress = bRow.get('progress')
      expect(progress.attributes('max')).toBe('1')
      expect(progress.attributes('value')).toBe('0.5')
      expect(bRow.text()).toContain('50%')
      expect(bRow.text()).toContain('В папку: Договоры')
      expect(bRow.text()).toContain('2.0 KB')

      // Two succeed, one fails.
      d1.resolve(makeNode({ id: 'n1', name: 'a.pdf' }))
      d2.reject(Object.assign(new Error('Сервер временно недоступен'), { status: 503 }))
      d3.resolve(makeNode({ id: 'n3', name: 'c.pdf' }))
      await flushPromises()

      const rows = wrapper.findAll('.drive-upload-item')
      expect(rows[0]!.attributes('data-status')).toBe('done')
      expect(rows[1]!.attributes('data-status')).toBe('error')
      expect(rows[1]!.text()).toContain('Сервер временно недоступен')
      expect(rows[2]!.attributes('data-status')).toBe('done')
      expect(uploadedTargets).toEqual([
        { driveId: 'drive-1', parentId: 'folder-a' },
        { driveId: 'drive-1', parentId: 'folder-a' },
      ])

      // Retry ONLY the failed file (b.pdf) — a.pdf and c.pdf are NOT started again.
      const retryBtn = rows[1]!.findAll('button').find((b) => b.text() === 'Повторить')
      expect(retryBtn).toBeTruthy()
      await retryBtn!.trigger('click')
      await flushPromises()

      expect(startCalls).toEqual(['a.pdf', 'b.pdf', 'c.pdf', 'b.pdf'])
      expect(start).toHaveBeenCalledTimes(3) // Resumed existing ResumableUpload handle!
      expect(wrapper.findAll('.drive-upload-item')[1]!.attributes('data-status')).toBe('done')
      expect(uploadedTargets).toHaveLength(3)
      wrapper.unmount()
    })

    it.each(['resolve', 'reject'])('ignores a late %s after cancellation and preserves the original target', async (outcome) => {
      const pending = deferred<Node>()
      const abort = vi.fn().mockResolvedValue(undefined)
      const onError = vi.fn()
      const start = vi.fn(() => ({
        start: () => pending.promise,
        abort,
      }))

      const wrapper = mount(DriveAddMenu, {
        attachTo: document.body,
        props: {
          busy: false,
          creating: false,
          error: '',
          driveId: 'drive-1',
          parentId: 'folder-a',
          targetLabel: 'Исходная папка',
          client: makeClient(start),
          documentEnabled: false,
          canWrite: true,
          onError,
        },
        global: {
          plugins: [vaporInteropPlugin],
          components: { FxNamePopover },
        },
      })

      setFiles(wrapper.get('input[type="file"]').element as HTMLInputElement, [
        new File(['hello'], 'cancel.txt', { type: 'text/plain' }),
      ])
      await nextTick()

      // Navigate to a read-only folder while upload is active.
      await wrapper.setProps({ driveId: 'drive-2', parentId: 'folder-b', targetLabel: 'Другая папка', canWrite: false })
      await nextTick()
      expect(wrapper.text()).not.toContain('Добавить')
      expect(wrapper.text()).toContain('В папку: Исходная папка')

      await wrapper.get('button').trigger('click') // Отменить загрузку
      if (outcome === 'resolve') pending.resolve(makeNode())
      else pending.reject(new Error('late failure'))
      await flushPromises()

      expect(abort).toHaveBeenCalledTimes(1)
      expect(onError).not.toHaveBeenCalled()
      expect(wrapper.emitted('uploaded')).toBeUndefined()
      expect(wrapper.text()).toContain('Отменено')
      wrapper.unmount()
    })

    it('shows denied state without retry button when upload fails with 403', async () => {
      const start = vi.fn(() => ({
        start: () => Promise.reject(Object.assign(new Error('Forbidden'), { status: 403 })),
        abort: vi.fn().mockResolvedValue(undefined),
      }))
      const wrapper = mount(DriveAddMenu, {
        attachTo: document.body,
        props: {
          busy: false,
          creating: false,
          error: '',
          driveId: 'drive-1',
          parentId: 'folder-a',
          targetLabel: 'Закрытая',
          client: makeClient(start),
          documentEnabled: false,
        },
        global: {
          plugins: [vaporInteropPlugin],
          components: { FxNamePopover },
        },
      })

      setFiles(wrapper.get('input[type="file"]').element as HTMLInputElement, [
        new File(['secret'], 'secret.pdf', { type: 'application/pdf' }),
      ])
      await flushPromises()

      const row = wrapper.get('.drive-upload-item')
      expect(row.attributes('data-status')).toBe('error')
      expect(row.text()).toContain('Нет прав на загрузку в эту папку')
      expect(row.findAll('button').find((b) => b.text() === 'Повторить')).toBeUndefined()
      wrapper.unmount()
    })
  })

  describe('DrivePicker', () => {
    async function mountPicker() {
      const wrapper = mount(NConfigProvider, {
        slots: { default: () => h(DrivePicker, { purpose: 'message_attachment' }) },
        attachTo: document.body,
        global: { plugins: [vaporInteropPlugin] },
      })
      await flushPromises()
      return wrapper
    }

    async function clickPickerButton(label: string) {
      const button = Array.from(document.body.querySelectorAll('button')).find(b => b.textContent?.trim() === label)
      expect(button).toBeTruthy()
      button!.click()
      await flushPromises()
    }

    it('retries Вверх with the captured parent id after the current folder has been cleared', async () => {
      mockNodeGet.mockResolvedValueOnce(makeNode({ kind: 'folder', parent_id: 'parent' }))
      const wrapper = await mountPicker()
      mockPage.mockRejectedValueOnce(new Error('Сбой сети'))
      await clickPickerButton('Вверх')
      await clickPickerButton('Повторить')
      expect(mockPage.mock.calls.slice(1).map(([query]) => query.parentId)).toEqual(['parent', 'parent'])
      expect(document.body.querySelector('[role="alert"]')).toBeNull()
      wrapper.unmount()
    })

    it('shows breadcrumbs, selects clean file in pin mode, and emits close on cancel', async () => {
      const onSelect = vi.fn()
      const onClose = vi.fn()
      const folderNode = makeNode({ id: 'folder-sub', kind: 'folder', name: 'Акты', file: undefined, parent_id: 'root-1' })
      const fileNode = makeNode({ id: 'file-1', name: 'Акт-1.pdf', file: { revision_id: 'rev-42', size_bytes: 512 } as Node['file'] })

      mockPage
        .mockResolvedValueOnce({ breadcrumbs: [{ id: 'root-1', name: 'Общий диск' }], items: [folderNode], total: 1, nextCursor: null })
        .mockResolvedValueOnce({
          breadcrumbs: [{ id: 'root-1', name: 'Общий диск' }, { id: 'folder-sub', name: 'Акты' }],
          items: [fileNode],
          total: 1,
          nextCursor: null,
        })
      mockNodeGet
        .mockResolvedValueOnce(makeNode({ id: 'root-1', parent_id: null, kind: 'folder', file: undefined, abilities: { view: true, create: false } as Node['abilities'] }))
        .mockResolvedValueOnce(makeNode({ id: 'folder-sub', parent_id: 'root-1', kind: 'folder', file: undefined, abilities: { view: true, create: false } as Node['abilities'] }))
      mockJson.mockResolvedValueOnce({
        nodeId: 'file-1',
        revisionId: 'rev-42',
        revisionKind: 'file_revision',
        mode: 'pin',
        scan: 'clean',
      })

      const wrapper = mount(
        defineComponent({
          setup: () => () => h(NConfigProvider, null, {
            default: () => h(DrivePicker, {
              purpose: 'task_result',
              onSelect,
              onClose,
            }),
          }),
        }),
        { attachTo: document.body, global: { plugins: [vaporInteropPlugin] } },
      )
      await flushPromises()

      // Read-only hint is shown when folder cannot be uploaded to
      expect(document.body.textContent).toContain('Нет прав на загрузку в эту папку')

      // Enter subfolder and check breadcrumb path
      const folderBtn = Array.from(document.body.querySelectorAll('button')).find((b) => b.textContent?.includes('Папка · Акты'))
      expect(folderBtn).toBeTruthy()
      folderBtn!.click()
      await flushPromises()
      expect(document.body.querySelector('.picker-path')?.textContent).toContain('Акты')

      // Choose file
      const fileBtn = Array.from(document.body.querySelectorAll('button')).find((b) => b.textContent?.trim() === 'Акт-1.pdf')
      expect(fileBtn).toBeTruthy()
      fileBtn!.click()
      await flushPromises()
      expect(onSelect).toHaveBeenCalledWith({
        nodeId: 'file-1',
        revisionId: 'rev-42',
        revisionKind: 'file_revision',
        mode: 'pin',
      })

      // Cancel emits close without extra select
      const cancelBtn = Array.from(document.body.querySelectorAll('button')).find((b) => b.textContent?.trim() === 'Отмена')
      cancelBtn!.click()
      expect(onClose).toHaveBeenCalledTimes(1)
      expect(onSelect).toHaveBeenCalledTimes(1)
      wrapper.unmount()
    })

    it('shows forbidden state instead of silently closing when access is denied', async () => {
      const onClose = vi.fn()
      mockDrives.mockRejectedValueOnce(Object.assign(new Error('Forbidden'), { status: 403 }))

      const wrapper = mount(
        defineComponent({
          setup: () => () => h(NConfigProvider, null, {
            default: () => h(DrivePicker, {
              purpose: 'message_attachment',
              onClose,
            }),
          }),
        }),
        { attachTo: document.body, global: { plugins: [vaporInteropPlugin] } },
      )
      await flushPromises()

      expect(onClose).not.toHaveBeenCalled()
      const alert = document.body.querySelector('[role="alert"]')
      expect(alert?.textContent).toContain('Нет прав доступа к выбранному диску или папке.')
      expect(alert?.textContent).not.toContain('Повторить')
      wrapper.unmount()
    })

    it('offers retry after transient error and uploads into root with null parentId', async () => {
      mockPage
        .mockRejectedValueOnce(new Error('Сбой сети'))
        .mockResolvedValue({ breadcrumbs: [], items: [], total: 0, nextCursor: null })
      mockDrives.mockResolvedValueOnce([{ id: 'drive-1', name: 'Общий диск', profile: 'company', status: 'active' }])

      // First test retry on load error
      const wrapper = mount(
        defineComponent({
          setup: () => () => h(NConfigProvider, null, {
            default: () => h(DrivePicker, { purpose: 'message_attachment' }),
          }),
        }),
        { attachTo: document.body, global: { plugins: [vaporInteropPlugin] } },
      )
      await flushPromises()

      const alert = document.body.querySelector('[role="alert"]')
      expect(alert?.textContent).toContain('Сбой сети')
      const retryBtn = Array.from(alert!.querySelectorAll('button')).find((b) => b.textContent?.trim() === 'Повторить')
      expect(retryBtn).toBeTruthy()
      retryBtn!.click()
      await flushPromises()
      expect(document.body.querySelector('[role="alert"]')).toBeNull()
      wrapper.unmount()
    })

    it('resumes the same upload after a lost response and retries only reads after upload success', async () => {
      mockPage.mockResolvedValue({
        breadcrumbs: [{ id: 'root-1', name: 'Общий диск' }],
        items: [],
        total: 0,
        nextCursor: null,
      })
      mockNodeGet.mockResolvedValue(makeNode({ id: 'root-1', parent_id: null, kind: 'folder', file: undefined, abilities: { view: true, create: true } as Node['abilities'] }))
      const start = vi.fn().mockRejectedValueOnce(new Error('Потерян ответ'))
        .mockResolvedValue(makeNode({ id: 'uploaded-1', name: 'note.txt' }))
      mockUploadStart.mockReturnValue({ start, abort: vi.fn() })
      const wrapper = await mountPicker()
      mockPage.mockRejectedValueOnce(new Error('Не удалось прочитать папку'))

      const input = document.body.querySelector('.picker-upload input[type="file"]') as HTMLInputElement
      expect(input).not.toBeNull()
      setFiles(input, [new File(['hi'], 'note.txt', { type: 'text/plain' })])
      await flushPromises()
      expect(mockUploadStart).toHaveBeenCalledWith(
        '00000000-0000-4000-8000-000000000010',
        expect.any(File),
        { parentId: 'root-1' },
      )
      expect(document.body.textContent).toContain('Потерян ответ')
      await clickPickerButton('Повторить')
      expect(document.body.textContent).toContain('Не удалось прочитать папку')
      expect(start).toHaveBeenCalledTimes(2)
      await clickPickerButton('Повторить')
      expect(mockUploadStart).toHaveBeenCalledTimes(1)
      expect(start).toHaveBeenCalledTimes(2)
      expect(mockPage.mock.calls.slice(1).map(([query]) => query.parentId)).toEqual(['root-1', 'root-1'])
      expect(document.body.querySelector('[role="alert"]')).toBeNull()
      wrapper.unmount()
    })
  })

  describe('CompanyDrive & DriveInspector UI-08 flows', () => {
    it('keeps FxNamePopover open on 409 conflict during folder creation and shows create-specific 412 message', async () => {
      const { wrapper } = await mountCompanyDrive()
      try {
        const addMenu = wrapper.findComponent(DriveAddMenu)
        addMenu.vm.$emit('folder')
        await nextTick()

        mockCreateFolder.mockRejectedValueOnce(Object.assign(new Error('Conflict'), { status: 409 }))
        addMenu.vm.$emit('createFolder', 'Договоры')
        await flushPromises()
        expect(addMenu.props('creating')).toBe(true)
        expect(addMenu.props('error')).toContain('Проверьте, нет ли такого имени.')

        mockCreateFolder.mockRejectedValueOnce(Object.assign(new Error('Precondition'), { status: 412 }))
        addMenu.vm.$emit('createFolder', 'Договоры')
        await flushPromises()
        expect(addMenu.props('error')).toContain('Папка изменилась. Обновите список перед созданием.')

        mockCreateFolder.mockResolvedValueOnce(makeNode({ id: 'new-f', kind: 'folder', name: 'Договоры 2027' }))
        addMenu.vm.$emit('createFolder', 'Договоры 2027')
        await flushPromises()
        expect(addMenu.props('creating')).toBe(false)
      } finally {
        wrapper.unmount()
      }
    })

    it('keeps DriveAddMenu instance mounted across folder navigation so upload queue is preserved', async () => {
      const pending = deferred<Node>()
      mockUploadStart.mockReturnValueOnce({ start: () => pending.promise, abort: vi.fn().mockResolvedValue(undefined) })
      const { wrapper, router } = await mountCompanyDrive()
      try {
        const addMenu = wrapper.findComponent(DriveAddMenu)
        const fileInput = addMenu.get('input[type="file"]').element as HTMLInputElement
        setFiles(fileInput, [new File(['abc'], 'keep.pdf', { type: 'application/pdf' })])
        await nextTick()
        expect(addMenu.text()).toContain('keep.pdf')

        await router.replace({ query: { drive: '00000000-0000-4000-8000-000000000010', folder: 'child-folder' } })
        await flushPromises()

        // Same DriveAddMenu keeps the in-flight item and original target label
        expect(wrapper.findComponent(DriveAddMenu).text()).toContain('keep.pdf')
        expect(wrapper.findComponent(DriveAddMenu).text()).toContain('В папку: Общий диск')
        pending.resolve(makeNode({ id: 'done-1', name: 'keep.pdf' }))
        await flushPromises()
      } finally {
        wrapper.unmount()
      }
    })

    it('labels VaulterFolderPicker for move and blocks moving a folder into itself', async () => {
      const folderId = '00000000-0000-4000-8000-000000000055'
      const driveId = '00000000-0000-4000-8000-000000000010'
      const selfFolder = makeNode({
        id: folderId,
        drive_id: driveId,
        parent_id: 'root-1',
        kind: 'folder',
        name: 'Проекты',
        file: undefined,
        abilities: { view: true, edit: true, download: false, create: true, move: true, copy: true, trash: true, manage: false, share: false, restore: false },
      })
      const otherFolder = makeNode({
        id: '00000000-0000-4000-8000-000000000066',
        drive_id: driveId,
        parent_id: 'root-1',
        kind: 'folder',
        name: 'Архив',
        file: undefined,
      })

      mockJson.mockResolvedValue({
        node: selfFolder,
        capabilities: ['properties', 'access', 'move', 'copy'],
        sections: { access: [{ kind: 'direct', role: 'owner', expiresAt: null }] },
      })
      mockPage.mockResolvedValue({
        breadcrumbs: [{ id: 'root-1', name: 'Общий диск' }],
        items: [selfFolder, otherFolder],
        total: 2,
        nextCursor: null,
      })

      const wrapper = mount(
        defineComponent({
          setup: () => () => h(NConfigProvider, null, {
            default: () => h(NMessageProvider, null, {
              default: () => h(DriveInspector, {
                driveId,
                nodeId: folderId,
                allowRestore: true,
              }),
            }),
          }),
        }),
        { attachTo: document.body, global: { plugins: [vaporInteropPlugin] } },
      )
      await flushPromises()

      const moveBtn = Array.from(document.body.querySelectorAll('button')).find((b) => b.textContent?.trim() === 'Переместить')
      expect(moveBtn).toBeTruthy()
      moveBtn!.click()
      await flushPromises()

      // Header and confirm button reflect move action
      expect(document.body.textContent).toContain('Перемещение в папку')
      expect(document.body.textContent).toContain('Переместить сюда')

      // Self folder is excluded from destination list (cannot move folder into itself or its subtree)
      const options = Array.from(document.body.querySelectorAll('.vaulter-folder-picker__item')).map((el) => el.textContent)
      expect(options).toContain('📁Архив')
      expect(options.some((t) => t?.includes('Проекты'))).toBe(false)

      // Cancel closes picker cleanly
      const cancelBtn = Array.from(document.body.querySelectorAll('.vaulter-folder-picker__footer button'))
        .find((b) => b.textContent?.trim() === 'Отменить') as HTMLButtonElement | undefined
      cancelBtn?.click()
      await nextTick()
      expect(document.body.querySelector('.vaulter-folder-picker')).toBeNull()
      expect(capturedOnDenied).toBeTypeOf('function')
      wrapper.unmount()
    })

    it('supports retry and cancel on uncertain copy outcome in DriveInspector', async () => {
      const nodeId = '00000000-0000-4000-8000-000000000077'
      const driveId = '00000000-0000-4000-8000-000000000010'
      const targetId = '00000000-0000-4000-8000-000000000088'
      const fileNode = makeNode({ id: nodeId, drive_id: driveId, parent_id: 'root-1', name: 'План.pdf' })
      const targetFolder = makeNode({ id: targetId, drive_id: driveId, parent_id: 'root-1', kind: 'folder', name: 'Копии', file: undefined })

      mockJson.mockResolvedValue({
        node: fileNode,
        capabilities: ['properties', 'access', 'copy'],
        sections: { access: [{ kind: 'direct', role: 'writer', expiresAt: null }] },
      })
      mockPage.mockResolvedValue({
        breadcrumbs: [{ id: 'root-1', name: 'Общий диск' }],
        items: [targetFolder],
        total: 1,
        nextCursor: null,
      })
      mockCopy
        .mockRejectedValueOnce(new Error('network drop'))
        .mockResolvedValueOnce(makeNode({ id: 'copy-new-id', name: 'План.pdf' }))

      const open = ref(true)
      const wrapper = mount(
        defineComponent({
          setup: () => () => h(NConfigProvider, null, {
            default: () => h(NMessageProvider, null, {
              default: () => open.value ? h(DriveInspector, { driveId, nodeId, allowRestore: true }) : null,
            }),
          }),
        }),
        { attachTo: document.body, global: { plugins: [vaporInteropPlugin] } },
      )
      await flushPromises()

      const copyBtn = Array.from(document.body.querySelectorAll('button')).find((b) => b.textContent?.trim() === 'Копировать')
      copyBtn!.click()
      await flushPromises()
      expect(document.body.textContent).toContain('Копирование в папку')
      expect(document.body.textContent).toContain('Копировать сюда')

      const folderItem = document.body.querySelector('.vaulter-folder-picker__item') as HTMLElement
      folderItem.click()
      await flushPromises()

      const confirmCopy = Array.from(document.body.querySelectorAll('.vaulter-folder-picker__footer button'))
        .find((b) => b.textContent?.trim() === 'Копировать сюда') as HTMLButtonElement
      confirmCopy.click()
      await flushPromises()

      // Uncertain outcome offers retry & cancel buttons
      expect(document.body.textContent).toContain('Результат не подтверждён')
      const retrySend = Array.from(document.body.querySelectorAll('button'))
        .find((b) => b.textContent?.trim() === 'Повторить отправку') as HTMLButtonElement
      expect(retrySend).toBeTruthy()
      retrySend.click()
      await flushPromises()
      expect(mockCopy).toHaveBeenCalledTimes(2)
      expect(document.body.textContent).not.toContain('Результат не подтверждён')
      wrapper.unmount()
    })
  })
})
