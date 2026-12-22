import { flushPromises, mount } from '@vue/test-utils'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  CanvasEditor,
  CanvasEditorScreen,
  applyLocalGesture,
  applyRemoteUpdate,
  exportSessionScene,
  loadBoardRecords,
  attachObjectLink,
  buildLinkTargetRoute,
  clampCanvasScale,
  createBoardRecord,
  createCanvasSession,
  fitViewportToScene,
  getBoardViewportStorageKey,
  getBoardsScopeKey,
  isProcessDiagramScene,
  loadBoardViewport,
  loadCanvasSnapshot,
  moveObjectGroup,
  normalizeCanvasViewport,
  rebasePendingOntoBase,
  reorderObjectLayer,
  saveBoardRecords,
  saveBoardViewport,
  saveCanvasSnapshot,
  toggleObjectLock,
  undoLocalUncommitted,
  validateCanvasScene,
  type CanvasScene,
} from '~/features/canvas'
import { useSessionStore } from '~/stores/session.store'
import * as client from '~/core/api/clientSingleton'

function createMemoryStorage(): Storage {
  const data = new Map<string, string>()
  return {
    get length() { return data.size },
    clear: () => { data.clear() },
    getItem: (key: string) => data.get(key) ?? null,
    key: (index: number) => Array.from(data.keys())[index] ?? null,
    removeItem: (key: string) => { data.delete(key) },
    setItem: (key: string, value: string) => { data.set(key, String(value)) },
  }
}

function makeRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/drive/boards', name: 'drive-boards', component: CanvasEditorScreen },
      { path: '/work/tasks', name: 'work-tasks', component: { template: '<div>tasks</div>' } },
      { path: '/sales', name: 'sales', component: { template: '<div>sales</div>' } },
      { path: '/work/projects', name: 'work-projects', component: { template: '<div>projects</div>' } },
      { path: '/doc/:id', name: 'doc', component: { template: '<div>doc</div>' } },
    ],
  })
}

async function mountScreen(initialUrl = '/drive/boards?workspace=ws-1&company=co-1') {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.activeRoleId = 'role-1'
  session.assertion = 'test-token'
  session.assertionExpiresAt = Date.now() + 60_000
  const query = new URL(initialUrl, 'https://test.local').searchParams
  session.activeAccountId = query.get('workspace') ?? 'ws-1'
  session.activeCompanyId = query.get('company') ?? 'co-1'
  session.identity = {
    id: 'user-1',
    email: 'anna@example.com',
    fullName: 'Анна Соколова',
    avatarUrl: null,
    locale: 'ru-RU',
    timezone: 'Europe/Moscow',
  }

  const router = makeRouter()
  await router.push(initialUrl)
  await router.isReady()

  const Root = defineComponent({
    setup: () => () => h(NConfigProvider, null, {
      default: () => h(NMessageProvider, null, {
        default: () => h(RouterView),
      }),
    }),
  })

  const wrapper = mount(Root, {
    attachTo: document.body,
    global: {
      plugins: [vaporInteropPlugin, pinia, router],
    },
  })
  await flushPromises()
  return { wrapper, router, session }
}

const NODE_A = '01950000-0000-7000-8000-000000000001'
const NODE_B = '01950000-0000-7000-8000-000000000002'
const CONN_AB = '01950000-0000-7000-8000-000000000003'
const BOARD_ID = '01950000-0000-7000-8000-000000000010'
const REV_ID = '01950000-0000-7000-8000-000000000020'

function makeLinkedScene(): CanvasScene {
  return {
    schemaVersion: 1,
    objects: [
      { id: NODE_A, kind: 'sticky', x: 100, y: 100, width: 160, height: 80, text: 'Узел А', zIndex: 0 },
      { id: NODE_B, kind: 'rect', x: 400, y: 100, width: 160, height: 80, text: 'Узел Б', zIndex: 1 },
      {
        id: CONN_AB,
        kind: 'connector',
        x: 0,
        y: 0,
        points: [180, 140, 480, 140],
        fromId: NODE_A,
        toId: NODE_B,
        stroke: '#334155',
        zIndex: 2,
      },
    ],
  }
}

let testStorage: Storage

beforeEach(() => {
  testStorage = createMemoryStorage()
  vi.stubGlobal('localStorage', testStorage)
  Object.defineProperty(window, 'localStorage', { value: testStorage, configurable: true })
  vi.restoreAllMocks()
})

afterEach(() => {
  document.body.innerHTML = ''
  vi.unstubAllGlobals()
})

describe('scene & viewport helpers (UI-23)', () => {
  it('clamps scale, normalizes invalid viewports, and fits scene to stage bounds', () => {
    expect(clampCanvasScale(0.05)).toBe(0.25)
    expect(clampCanvasScale(10)).toBe(3)
    expect(clampCanvasScale(Number.NaN)).toBe(1)

    expect(normalizeCanvasViewport(null)).toEqual({ x: 0, y: 0, scale: 1 })
    expect(normalizeCanvasViewport({ x: Number.POSITIVE_INFINITY, y: -40.4, scale: 9 })).toEqual({
      x: 0,
      y: -40,
      scale: 3,
    })

    const fitted = fitViewportToScene(makeLinkedScene(), 1000, 600, 40)
    expect(fitted.scale).toBeGreaterThanOrEqual(0.25)
    expect(fitted.scale).toBeLessThanOrEqual(1.5)
    expect(Number.isFinite(fitted.x)).toBe(true)
    expect(Number.isFinite(fitted.y)).toBe(true)
  })

  it('persists viewport per workspace/company/board scope safely', () => {
    const scopeA = getBoardsScopeKey('ws-1', 'co-1', 'user-1', 'role-1')
    const scopeB = getBoardsScopeKey('ws-2', 'co-1', 'user-1', 'role-1')
    saveBoardViewport(scopeA, BOARD_ID, { x: -120, y: 80, scale: 1.4 })

    expect(loadBoardViewport(scopeA, BOARD_ID)).toEqual({ x: -120, y: 80, scale: 1.4 })
    expect(loadBoardViewport(scopeB, BOARD_ID)).toEqual({ x: 0, y: 0, scale: 1 })

    testStorage.setItem(getBoardViewportStorageKey(scopeA, BOARD_ID), '{broken')
    expect(loadBoardViewport(scopeA, BOARD_ID)).toEqual({ x: 0, y: 0, scale: 1 })
  })

  it('builds neutral return-aware routes for linked CRM/task objects', () => {
    const taskRoute = buildLinkTargetRoute(
      { kind: 'task', targetId: 'task-42', taskId: 'task-42' },
      { workspace: 'ws-1', company: 'co-1', returnNodeId: BOARD_ID, returnObjectId: NODE_A },
    )
    expect(taskRoute).toEqual({
      path: '/work/tasks',
      query: {
        workspace: 'ws-1',
        company: 'co-1',
        fromBoard: BOARD_ID,
        fromObject: NODE_A,
        task: 'task-42',
      },
    })

    const dealRoute = buildLinkTargetRoute({ kind: 'deal', targetId: 'deal-7' })
    expect(dealRoute).toEqual({ path: '/sales', query: { deal: 'deal-7' } })

    const docRoute = buildLinkTargetRoute({ kind: 'document', targetId: 'doc-9' })
    expect(docRoute).toEqual({ path: '/doc/doc-9', query: {} })
  })

  it('detects BPMN/process diagrams so UI can label them as non-executable', () => {
    const processScene: CanvasScene = {
      schemaVersion: 1,
      objects: [
        { id: NODE_A, kind: 'ellipse', x: 0, y: 0, width: 64, height: 64, text: 'Старт' },
        { id: NODE_B, kind: 'rect', x: 160, y: 0, width: 120, height: 64, text: 'Шаг' },
        { id: CONN_AB, kind: 'connector', x: 0, y: 0, fromId: NODE_A, toId: NODE_B, points: [64, 32, 160, 32] },
      ],
    }
    expect(isProcessDiagramScene(processScene)).toBe(true)
    expect(isProcessDiagramScene(makeLinkedScene())).toBe(false)
    expect(isProcessDiagramScene(makeLinkedScene(), 'bpmn-flow')).toBe(true)
  })
})

describe('sceneSession group move, undo, links & rebase (UI-23)', () => {
  it('moves a group together, updates attached connectors, and undoes the entire group atomically', () => {
    const session = createCanvasSession(makeLinkedScene(), '"v1"')
    expect(attachObjectLink(session, NODE_A, { kind: 'deal', targetId: 'deal-1', label: 'Сделка №1' })).toBe(true)

    expect(moveObjectGroup(session, [NODE_A, NODE_B], 50, 30)).toBe(true)
    expect(session.objects.get(NODE_A)).toMatchObject({ x: 150, y: 130 })
    expect(session.objects.get(NODE_B)).toMatchObject({ x: 450, y: 130 })
    expect(session.objects.get(CONN_AB)?.points).toEqual([230, 170, 530, 170])

    // Single undo reverts both nodes AND the connector points
    expect(undoLocalUncommitted(session)).toBe(true)
    expect(session.objects.get(NODE_A)).toMatchObject({ x: 100, y: 100 })
    expect(session.objects.get(NODE_B)).toMatchObject({ x: 400, y: 100 })
    expect(session.objects.get(CONN_AB)?.points).toEqual([180, 140, 480, 140])
    expect(session.links.get(NODE_A)).toEqual({ kind: 'deal', targetId: 'deal-1', label: 'Сделка №1' })
  })

  it('reorders layers and enforces lock before move/delete while allowing unlock', () => {
    const session = createCanvasSession(makeLinkedScene(), '"v1"')
    expect(reorderObjectLayer(session, [NODE_A], 'front')).toBe(true)
    expect(session.objects.get(NODE_A)?.zIndex).toBe(2)

    expect(toggleObjectLock(session, NODE_A)).toBe(true)
    expect(session.objects.get(NODE_A)?.locked).toBe(true)
    expect(moveObjectGroup(session, [NODE_A], 40, 40)).toBe(false)
    expect(applyLocalGesture(session, NODE_A, null)).toBe(false)

    expect(toggleObjectLock(session, NODE_A)).toBe(true)
    expect(session.objects.get(NODE_A)?.locked).toBe(false)
    expect(moveObjectGroup(session, [NODE_A], 40, 40)).toBe(true)
    expect(session.objects.get(NODE_A)?.x).toBe(140)
  })

  it('rebases local pending edits onto fresh server base while respecting delete-wins', () => {
    const session = createCanvasSession(makeLinkedScene(), '"v1"')
    applyLocalGesture(session, NODE_A, { text: 'Локальный А' }, 'g-1')
    applyLocalGesture(session, NODE_B, { x: 520 }, 'g-2')

    // Server updated NODE_A position and deleted NODE_B
    const serverBase: CanvasScene = {
      schemaVersion: 1,
      objects: [
        { id: NODE_A, kind: 'sticky', x: 180, y: 200, width: 160, height: 80, text: 'Узел А', zIndex: 0 },
      ],
    }

    const result = rebasePendingOntoBase(session, serverBase, '"v2"')
    expect(result).toEqual({ rebasedCount: 1, skippedDeletedCount: 1 })
    expect(session.revisionId).toBe('"v2"')
    // Local text edit preserved on top of server's updated coordinates
    expect(session.objects.get(NODE_A)).toMatchObject({ x: 180, y: 200, text: 'Локальный А' })
    // Delete wins: NODE_B is not resurrected
    expect(session.objects.has(NODE_B)).toBe(false)
  })
})

describe('saveCanvasSnapshot & loadCanvasSnapshot contracts (UI-23)', () => {
  it('maps 412 and 409 to conflict, 403/404 to fail-closed statuses, and network error to retryable', async () => {
    const scene = makeLinkedScene()

    const conflict412 = await saveCanvasSnapshot(
      BOARD_ID,
      scene,
      '"v1"',
      vi.fn(async () => new Response(null, { status: 412, headers: { ETag: '"v2"' } })),
    )
    expect(conflict412).toMatchObject({
      status: 'conflict',
      conflict: { statusCode: 412, staleEtag: '"v1"', serverEtag: '"v2"' },
    })

    const conflict409 = await saveCanvasSnapshot(
      BOARD_ID,
      scene,
      '"v1"',
      vi.fn(async () => new Response(null, { status: 409 })),
    )
    expect(conflict409).toMatchObject({
      status: 'conflict',
      conflict: { statusCode: 409, staleEtag: '"v1"' },
    })

    const forbidden = await saveCanvasSnapshot(
      BOARD_ID,
      scene,
      '"v1"',
      vi.fn(async () => new Response(null, { status: 403 })),
    )
    expect(forbidden).toMatchObject({ status: 'forbidden', statusCode: 403 })

    const notFound = await saveCanvasSnapshot(
      BOARD_ID,
      scene,
      '"v1"',
      vi.fn(async () => new Response(null, { status: 404 })),
    )
    expect(notFound).toMatchObject({ status: 'not_found', statusCode: 404 })

    const offline = await saveCanvasSnapshot(
      BOARD_ID,
      scene,
      '"v1"',
      vi.fn(async () => { throw new TypeError('Failed to fetch') }),
    )
    expect(offline).toMatchObject({ status: 'error', retryable: true })
  })

  it('loads revision snapshots and fails closed on 403/404 or view=false', async () => {
    const res403 = await loadCanvasSnapshot(
      BOARD_ID,
      REV_ID,
      vi.fn(async () => new Response(null, { status: 403 })),
    )
    expect(res403).toMatchObject({ status: 'forbidden', statusCode: 403 })

    const res404 = await loadCanvasSnapshot(
      BOARD_ID,
      REV_ID,
      vi.fn(async () => new Response(null, { status: 404 })),
    )
    expect(res404).toMatchObject({ status: 'not_found', statusCode: 404 })

    const resDeniedAbility = await loadCanvasSnapshot(
      BOARD_ID,
      REV_ID,
      vi.fn(async () => new Response(JSON.stringify({
        id: BOARD_ID,
        nodeId: BOARD_ID,
        name: 'Секрет',
        type: 'flexcrm/canvas',
        schemaVersion: 1,
        mode: 'pin',
        revisionId: REV_ID,
        stateVersion: 1,
        etag: '"v1"',
        content: makeLinkedScene(),
        abilities: { view: false, edit: false },
      }), { status: 200 })),
    )
    expect(resDeniedAbility).toMatchObject({ status: 'forbidden', statusCode: 403 })
  })
})

describe('CanvasEditor & CanvasEditorScreen (UI-23)', () => {
  it('persists viewport across link navigation & reload, never leaking viewport or links into scene payload', async () => {
    const scope = getBoardsScopeKey('ws-1', 'co-1', 'user-1', 'role-1')
    const record = createBoardRecord({
      id: BOARD_ID,
      title: 'Связанная схема',
      templateId: 'bpmn-flow',
      folder: 'Проекты',
      owner: 'Анна',
    })
    record.scene = makeLinkedScene()
    record.etag = '"v1"'
    record.syncStatus = 'saved'
    record.links = {
      [NODE_A]: { kind: 'deal', targetId: 'deal-55', label: 'Сделка Север' },
    }
    saveBoardRecords(scope, [record])

    const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (_input, init) => {
      if ((init?.method ?? 'GET') === 'GET') {
        return new Response(JSON.stringify({
          id: BOARD_ID,
          nodeId: BOARD_ID,
          name: 'Связанная схема',
          type: 'flexcrm/canvas',
          schemaVersion: 1,
          mode: 'head',
          revisionId: REV_ID,
          stateVersion: 1,
          etag: '"v1"',
          content: makeLinkedScene(),
          abilities: { view: true, edit: true },
        }), { status: 200 })
      }
      return new Response(JSON.stringify({ ok: true }), { status: 200, headers: { ETag: '"v2"' } })
    })

    const { wrapper } = await mountScreen(`/drive/boards?workspace=ws-1&company=co-1&node=${BOARD_ID}`)

    // BPMN disclaimer is visible
    expect(wrapper.find('[data-testid="canvas-process-disclaimer"]').exists()).toBe(true)

    // Zoom in and pan viewport
    await wrapper.find('[data-testid="canvas-zoom-in"]').trigger('click')
    await wrapper.find('[data-testid="canvas-zoom-in"]').trigger('click')
    expect(wrapper.find('[data-testid="canvas-zoom-value"]').text()).toBe('120%')

    // Toggle hand mode and verify indicator
    await wrapper.find('[data-testid="canvas-mode-pan"]').trigger('click')
    expect(wrapper.find('[data-testid="canvas-mode-indicator"]').text()).toBe('Рука')
    await wrapper.find('[data-testid="canvas-mode-select"]').trigger('click')

    // Select node A and open its linked CRM deal
    await wrapper.find(`[data-node-id="${NODE_A}"]`).trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="canvas-active-link"]').text()).toContain('Сделка Север')

    await wrapper.find('[data-testid="canvas-open-link-btn"]').trigger('click')
    await nextTick()
    const linkPanel = wrapper.find('[data-testid="boards-link-panel"]')
    expect(linkPanel.exists()).toBe(true)
    expect(linkPanel.find('[data-testid="boards-link-href"]').attributes('href')).toContain('/drive/boards?workspace=ws-1&company=co-1')
    expect(linkPanel.find('[data-testid="boards-link-href"]').attributes('href')).toContain(`fromBoard=${BOARD_ID}`)
    expect(linkPanel.find('[data-testid="boards-link-href"]').attributes('href')).toContain(`fromObject=${NODE_A}`)

    // Return via Escape -> closes link panel only (stays on board!) and preserves zoom 120%
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await flushPromises()
    expect(wrapper.find('[data-testid="boards-link-panel"]').exists()).toBe(false)
    expect(wrapper.find('.canvas-editor').exists()).toBe(true)
    expect(wrapper.find('[data-testid="canvas-zoom-value"]').text()).toBe('120%')

    // Save and confirm PUT body strictly adheres to canvas scene schema (no viewport/links fields)
    await wrapper.find('[data-testid="canvas-save-btn"]').trigger('click')
    await flushPromises()
    const putCall = fetchMock.mock.calls.find((call) => call[1]?.method === 'PUT')
    expect(putCall).toBeTruthy()
    const body = JSON.parse(String(putCall![1]!.body)) as { content: CanvasScene }
    expect(validateCanvasScene(body.content).ok).toBe(true)
    expect(body.content.objects.every((o) => !('link' in o) && !('viewport' in o))).toBe(true)

    // Simulated reload restores persisted zoom 120%
    wrapper.unmount()
    const reloaded = await mountScreen(`/drive/boards?workspace=ws-1&company=co-1&node=${BOARD_ID}`)
    expect(reloaded.wrapper.find('[data-testid="canvas-zoom-value"]').text()).toBe('120%')
    reloaded.wrapper.unmount()
  })

  it('fails closed on 403 and 404 version access checks without leaking cached objects', async () => {
    const scope = getBoardsScopeKey('ws-1', 'co-1', 'user-1', 'role-1')
    const cached = createBoardRecord({
      id: BOARD_ID,
      title: 'Секретная доска',
      templateId: 'kanban-sketch',
      owner: 'Анна',
    })
    cached.scene = makeLinkedScene()
    cached.etag = '"v1"'
    cached.syncStatus = 'saved'
    cached.links = { [NODE_A]: { kind: 'deal', targetId: 'secret-deal', label: 'Закрытая сделка' } }
    saveBoardRecords(scope, [cached])

    vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(new Response(null, { status: 403 }))
    const denied = await mountScreen(`/drive/boards?workspace=ws-1&company=co-1&node=${BOARD_ID}&revision=${REV_ID}`)

    expect(denied.wrapper.find('[data-testid="canvas-access-error"]').exists()).toBe(true)
    expect(denied.wrapper.find('[data-testid="canvas-access-error"]').text()).toContain('403')
    expect(denied.wrapper.find('[data-testid="canvas-stage"]').exists()).toBe(false)
    expect(denied.wrapper.text()).not.toContain('Узел А')
    expect(denied.wrapper.text()).not.toContain('Закрытая сделка')
    denied.wrapper.unmount()

    vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(new Response(null, { status: 404 }))
    const missing = await mountScreen(`/drive/boards?workspace=ws-1&company=co-1&node=${BOARD_ID}&revision=${REV_ID}`)
    expect(missing.wrapper.find('[data-testid="canvas-access-error"]').exists()).toBe(true)
    expect(missing.wrapper.find('[data-testid="canvas-access-error"]').text()).toContain('404')
    expect(missing.wrapper.find('[data-testid="canvas-stage"]').exists()).toBe(false)
    missing.wrapper.unmount()
  })

  it('handles 412/409 save conflicts by preserving draft, rebasing onto latest base, and handles local retry after error', async () => {
    const serverUpdatedScene: CanvasScene = {
      schemaVersion: 1,
      objects: [
        { id: NODE_A, kind: 'sticky', x: 140, y: 120, width: 160, height: 80, text: 'Узел А', zIndex: 0 },
        { id: NODE_B, kind: 'rect', x: 400, y: 100, width: 160, height: 80, text: 'Серверный Б', zIndex: 1 },
      ],
    }

    let putAttempts = 0
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (_url, init) => {
      const method = init?.method ?? 'GET'
      if (method === 'GET') {
        return new Response(JSON.stringify({
          id: BOARD_ID,
          nodeId: BOARD_ID,
          name: 'Доска с конфликтом',
          type: 'flexcrm/canvas',
          schemaVersion: 1,
          mode: 'head',
          revisionId: REV_ID,
          stateVersion: 2,
          etag: '"v2"',
          content: serverUpdatedScene,
          abilities: { view: true, edit: true },
        }), { status: 200 })
      }

      putAttempts++
      if (putAttempts === 1) {
        return new Response(null, { status: 412, headers: { ETag: '"v2"' } })
      }
      if (putAttempts === 2) {
        throw new TypeError('Network offline')
      }
      return new Response(JSON.stringify({ ok: true }), { status: 200, headers: { ETag: '"v3"' } })
    })

    const wrapper = mount(CanvasEditor, {
      props: {
        nodeId: BOARD_ID,
        request: fetch,
        title: 'Доска с конфликтом',
        initialScene: makeLinkedScene(),
        initialEtag: '"v1"',
      },
      global: { plugins: [vaporInteropPlugin] },
    })

    // Edit node A locally
    await wrapper.find(`[data-node-id="${NODE_A}"]`).trigger('click')
    await wrapper.find('.canvas-inspector input[type="text"]').setValue('Локальная правка А')
    await nextTick()

    // First save -> 412 conflict, local draft preserved
    await wrapper.find('[data-testid="canvas-save-btn"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="canvas-conflict-alert"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="canvas-conflict-alert"]').text()).toContain('412')
    expect(wrapper.find(`[data-node-id="${NODE_A}"]`).text()).toContain('Локальная правка А')

    // Rebase manually onto server v2
    const editorVm = wrapper.vm as unknown as {
      applyRebasedBase: (base: CanvasScene, etag: string) => void
    }
    editorVm.applyRebasedBase(serverUpdatedScene, '"v2"')
    await nextTick()
    expect(wrapper.find('[data-testid="canvas-conflict-alert"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="canvas-rebase-notice"]').exists()).toBe(true)
    expect(wrapper.find(`[data-node-id="${NODE_A}"]`).text()).toContain('Локальная правка А')
    expect(wrapper.find(`[data-node-id="${NODE_B}"]`).text()).toContain('Серверный Б')

    // Second save -> network failure, dirty state + retry button shown
    await wrapper.find('[data-testid="canvas-save-btn"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="canvas-save-error"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="canvas-retry-save"]').exists()).toBe(true)
    expect(wrapper.find('[data-sync-state]').text()).toBe('Не сохранено')

    // Third save via explicit Retry button -> 200 OK with ETag "v3"
    await wrapper.find('[data-testid="canvas-retry-save"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="canvas-save-error"]').exists()).toBe(false)
    expect(wrapper.find('[data-sync-state]').text()).toBe('Сохранено')
    expect(putAttempts).toBe(3)
    expect((fetchMock.mock.calls.at(-1)?.[1]?.headers as Record<string, string>)['If-Match']).toBe('"v2"')
    wrapper.unmount()
  })

  it('supports searchable object list, multi-select group move, and single atomic undo in UI', async () => {
    const wrapper = mount(CanvasEditor, {
      props: {
        nodeId: BOARD_ID,
        request: fetch,
        title: 'Сложная схема',
        initialScene: makeLinkedScene(),
        initialEtag: '"v1"',
        initialLinks: { [NODE_A]: { kind: 'task', targetId: 't-10', label: 'Проверить договор' } },
      },
      global: { plugins: [vaporInteropPlugin] },
    })

    // Open searchable object list and filter by link label
    await wrapper.find('[data-testid="canvas-objects-toggle"]').trigger('click')
    await wrapper.find('[data-testid="canvas-object-search"]').setValue('договор')
    const items = wrapper.findAll('[data-object-list-item]')
    expect(items).toHaveLength(1)
    expect(items[0]!.attributes('data-object-list-item')).toBe(NODE_A)

    await wrapper.get('[data-testid="canvas-object-search"]').setValue('')
    await wrapper.get(`[data-object-list-item="${NODE_A}"]`).trigger('click')
    await wrapper.get(`[data-object-list-item="${NODE_B}"]`).trigger('click', { shiftKey: true })
    expect(wrapper.get('[data-testid="canvas-selection-bar"]').text()).toContain('Выделено: 2')

    for (const id of [NODE_A, NODE_B]) {
      const node = wrapper.get(`[data-node-id="${id}"]`)
      for (const type of ['pointerdown', 'pointerup', 'click'] as const) {
        await node.trigger(type, { shiftKey: id === NODE_B, clientX: 100, clientY: 100 })
      }
    }
    expect(wrapper.get('[data-testid="canvas-selection-bar"]').text()).toContain('Выделено: 2')
    const first = wrapper.get(`[data-node-id="${NODE_A}"]`)
    await first.trigger('pointerdown', { clientX: 100, clientY: 100 })
    window.dispatchEvent(new MouseEvent('pointermove', { clientX: 120, clientY: 100 }))
    window.dispatchEvent(new MouseEvent('pointerup'))
    await first.trigger('click')
    expect(wrapper.get('[data-testid="canvas-selection-bar"]').text()).toContain('Выделено: 2')
    expect(wrapper.find(`[data-node-id="${NODE_A}"]`).attributes('style')).toContain('left: 120px')
    expect(wrapper.find(`[data-node-id="${NODE_B}"]`).attributes('style')).toContain('left: 420px')
    expect(wrapper.find(`[data-connector-id="${CONN_AB}"]`).attributes('x1')).toBe('200')
    expect(wrapper.find(`[data-connector-id="${CONN_AB}"]`).attributes('x2')).toBe('500')

    // Single Undo restores both nodes and connector
    await wrapper.find('[data-testid="canvas-undo-btn"]').trigger('click')
    await nextTick()
    expect(wrapper.find(`[data-node-id="${NODE_A}"]`).attributes('style')).toContain('left: 100px')
    expect(wrapper.find(`[data-node-id="${NODE_B}"]`).attributes('style')).toContain('left: 400px')
    expect(wrapper.find(`[data-connector-id="${CONN_AB}"]`).attributes('x1')).toBe('180')
    expect(wrapper.find(`[data-connector-id="${CONN_AB}"]`).attributes('x2')).toBe('480')
    wrapper.unmount()
  })

  it('wipes visible scene and inspector when save returns 403', async () => {
    vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(new Response(null, { status: 403 }))

    const wrapper = mount(CanvasEditor, {
      props: {
        nodeId: BOARD_ID,
        request: fetch,
        title: 'Отзываемая доска',
        initialScene: makeLinkedScene(),
        initialEtag: '"v1"',
        initialLinks: { [NODE_A]: { kind: 'deal', targetId: 'd-secret', label: 'Секрет' } },
      },
      global: { plugins: [vaporInteropPlugin] },
    })

    await wrapper.find(`[data-node-id="${NODE_A}"]`).trigger('click')
    await wrapper.find('[data-testid="canvas-save-btn"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="canvas-access-error"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="canvas-stage"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Узел А')
    expect(wrapper.text()).not.toContain('Секрет')
    expect(wrapper.emitted('accessDenied')?.[0]?.[0]).toMatchObject({ statusCode: 403 })
    wrapper.unmount()
  })
})

const boardScope = getBoardsScopeKey('ws-1', 'co-1', 'user-1', 'role-1')
const boardUrl = `/drive/boards?workspace=ws-1&company=co-1&node=${BOARD_ID}`
const nodeA = `[data-node-id="${NODE_A}"]`
const saveButton = '[data-testid="canvas-save-btn"]'

function remoteBoard(edit = true, name = 'Серверная доска') {
  return Response.json({
    nodeId: BOARD_ID, revisionId: REV_ID, etag: '"v1"', name,
    content: makeLinkedScene(), abilities: { view: true, edit },
  })
}

function seedBoard() {
  const record = createBoardRecord({ title: 'Закрытая доска', templateId: 'blank', id: BOARD_ID })
  record.scene = makeLinkedScene()
  record.etag = '"v1"'
  record.syncStatus = 'saved'
  record.links = { [NODE_A]: { kind: 'deal', targetId: 'deal-55', label: 'Закрытая сделка' } }
  saveBoardRecords(boardScope, [record])
}

function delayedResponse() {
  let resolve!: (response: Response) => void
  const promise = new Promise<Response>(done => { resolve = done })
  return { promise, resolve }
}

describe('C11 board access and request lifetime', () => {
  it.each([403, 404])('hides all cached data before and after a delayed GET %i', async status => {
    seedBoard()
    const pending = delayedResponse()
    const http = vi.spyOn(globalThis, 'fetch').mockReturnValueOnce(pending.promise)
    const { wrapper, router } = await mountScreen(boardUrl)
    expect(wrapper.find(saveButton).exists()).toBe(false)
    expect(wrapper.html()).not.toMatch(/Закрытая|Узел А/)
    pending.resolve(new Response(null, { status }))
    await flushPromises()
    expect(wrapper.get('[data-testid="canvas-access-error"]').text()).toContain(String(status))
    expect(wrapper.html()).not.toMatch(/Закрытая|Узел А/)
    await wrapper.get('[data-testid="boards-back-btn"]').trigger('click')
    await flushPromises()
    expect(wrapper.html()).not.toMatch(/Закрытая|Узел А/)
    expect(loadBoardRecords(boardScope)).toHaveLength(0)
    http.mockResolvedValueOnce(remoteBoard())
    await router.push(boardUrl)
    await flushPromises()
    expect(http).toHaveBeenCalledTimes(2)
    expect(wrapper.get(nodeA).text()).toContain('Узел А')
    wrapper.unmount()
  })

  it.each([403, 404])('revokes on PUT %i and recovers on 200 with the same ETag', async status => {
    seedBoard()
    const pending = delayedResponse()
    vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(remoteBoard()).mockReturnValueOnce(pending.promise)
      .mockResolvedValueOnce(remoteBoard(status === 403, 'Доступ восстановлен'))
    const { wrapper } = await mountScreen(boardUrl)
    await wrapper.get(nodeA).trigger('click')
    await wrapper.get('[data-testid="canvas-open-link-btn"]').trigger('click')
    await wrapper.get(saveButton).trigger('click')
    pending.resolve(new Response(null, { status }))
    await flushPromises()
    expect(wrapper.html()).not.toMatch(/Закрытая|Узел А|Серверная доска/)
    expect(loadBoardRecords(boardScope)).toHaveLength(0)
    await wrapper.get('[data-testid="canvas-retry-access"]').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Доступ восстановлен')
    expect(wrapper.get(nodeA).text()).toContain('Узел А')
    expect(wrapper.find(saveButton).exists()).toBe(status === 403)
    wrapper.unmount()
  })

  it.each([200, 403, 404, 409, 412])('ignores stale GET and PUT %i after switching to a local board', async status => {
    for (const method of ['GET', 'PUT']) {
      const local = createBoardRecord({ title: 'Доска Б', templateId: 'retro-board' })
      saveBoardRecords(boardScope, [local])
      const pending = delayedResponse()
      const http = vi.spyOn(globalThis, 'fetch')
      if (method === 'PUT') http.mockResolvedValueOnce(remoteBoard())
      http.mockReturnValueOnce(pending.promise)
      const { wrapper, router } = await mountScreen(boardUrl)
      if (method === 'PUT') await wrapper.get(saveButton).trigger('click')
      await flushPromises()
      const signal = http.mock.calls.at(-1)?.[1]?.signal
      await router.push('/drive/boards')
      await router.push('/drive/boards?node=' + local.id)
      expect(signal?.aborted).toBe(true)
      pending.resolve(status === 200 ? remoteBoard() : new Response(null, { status }))
      await flushPromises()
      expect(wrapper.text()).toContain('Доска Б')
      expect(wrapper.get('.canvas-stage').text()).toContain('Что получилось')
      expect(wrapper.html()).not.toMatch(/canvas-conflict-alert|canvas-access-error|Узел А/)
      expect(loadBoardRecords(boardScope).find(item => item.id === local.id)).toMatchObject({ etag: '', syncStatus: 'local-draft' })
      wrapper.unmount()
      http.mockRestore()
    }
  })

  it('fences the prior revision and the prior role even with the same node ID', async () => {
    const initial = delayedResponse()
    const pin = delayedResponse()
    vi.spyOn(globalThis, 'fetch').mockReturnValueOnce(initial.promise).mockReturnValueOnce(pin.promise)
      .mockResolvedValueOnce(remoteBoard(false, 'Новая роль'))
    const { wrapper, router, session } = await mountScreen(boardUrl)
    await router.push(boardUrl + '&revision=' + REV_ID)
    await flushPromises()
    initial.resolve(remoteBoard())
    await flushPromises()
    expect(wrapper.find(nodeA).exists()).toBe(false)
    session.activeRoleId = 'role-2'
    await flushPromises()
    pin.resolve(new Response(null, { status: 403 }))
    await flushPromises()
    expect(wrapper.text()).toContain('Новая роль')
    expect(wrapper.find(saveButton).exists()).toBe(false)
    wrapper.unmount()
  })
})

describe('C11 durable edits', () => {
  it('acknowledges only the submitted gestures, restores the later edit after failure and retries it', async () => {
    const pending = delayedResponse()
    const http = vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(remoteBoard()).mockReturnValueOnce(pending.promise)
      .mockRejectedValueOnce(new Error('offline')).mockResolvedValueOnce(remoteBoard())
      .mockResolvedValueOnce(new Response(null, { headers: { ETag: '"v3"' } }))
    const { wrapper } = await mountScreen(boardUrl)
    await wrapper.get(nodeA).trigger('click')
    await wrapper.get('[data-testid="canvas-move-right"]').trigger('click')
    await wrapper.get(saveButton).trigger('click')
    await wrapper.get('[data-testid="canvas-move-right"]').trigger('click')
    pending.resolve(new Response(null, { headers: { ETag: '"v2"' } }))
    await flushPromises()
    expect(JSON.parse(String(http.mock.calls[1]?.[1]?.body)).content.objects[0].x).toBe(120)
    const saved = wrapper.getComponent(CanvasEditor).emitted('saved')![0]!
    expect((saved[1] as CanvasScene).objects[0]?.x).toBe(120)
    expect(wrapper.get(nodeA).attributes('style')).toContain('left: 140px')
    expect(wrapper.get('.boards-status-pill').text()).toBe('Не сохранено')
    expect(loadBoardRecords(boardScope)[0]).toMatchObject({ syncStatus: 'dirty', etag: '"v2"' })
    expect(loadBoardRecords(boardScope)[0]?.pending).toHaveLength(2)
    await wrapper.get(saveButton).trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="canvas-save-error"]').exists()).toBe(true)
    wrapper.unmount()

    const reopened = await mountScreen(boardUrl)
    expect(http.mock.calls[3]?.[1]?.method).toBe('GET')
    expect(reopened.wrapper.get(nodeA).attributes('style')).toContain('left: 140px')
    expect(reopened.wrapper.get('[data-sync-state]').text()).toBe('Не сохранено')
    await reopened.wrapper.get(saveButton).trigger('click')
    await flushPromises()
    expect(JSON.parse(String(http.mock.calls[4]?.[1]?.body)).content.objects[0].x).toBe(140)
    expect(loadBoardRecords(boardScope)[0]).toMatchObject({ syncStatus: 'saved', pending: [], etag: '"v3"' })
    reopened.wrapper.unmount()
  })

  it('detaches endpoints and frame references, restoring both and the CRM link on undo', () => {
    const scene = makeLinkedScene()
    scene.objects[0]!.kind = 'frame'
    scene.objects[1]!.frameId = NODE_A
    const link = { kind: 'deal' as const, targetId: 'deal-5' }
    const session = createCanvasSession(scene, 'v1', 1, { [NODE_A]: link })
    applyLocalGesture(session, NODE_A, null)
    expect(validateCanvasScene(exportSessionScene(session)).ok).toBe(true)
    expect(session.links.has(NODE_A)).toBe(false)
    expect(undoLocalUncommitted(session)).toBe(true)
    expect(session.objects.get(CONN_AB)?.fromId).toBe(NODE_A)
    expect(session.objects.get(NODE_B)?.frameId).toBe(NODE_A)
    expect(session.links.get(NODE_A)).toEqual(link)
  })

  it('never resurrects a confirmed deletion on rebase or late remote update', () => {
    for (const rebase of [true, false]) {
      const session = createCanvasSession(makeLinkedScene(), 'v1')
      applyLocalGesture(session, NODE_A, null)
      if (rebase) rebasePendingOntoBase(session, exportSessionScene(session), 'v2')
      else applyRemoteUpdate(session, 1, NODE_A, null)
      expect(undoLocalUncommitted(session)).toBe(false)
      expect(session.objects.has(NODE_A)).toBe(false)
      expect(validateCanvasScene(exportSessionScene(session)).ok).toBe(true)
    }
  })
})

describe('C11 return from linked cards', () => {
  it('loads the exact deal, returns via history and restores the pinned version and focus', async () => {
    seedBoard()
    const http = vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(remoteBoard(false))
      .mockResolvedValueOnce(Response.json({ data: { id: 'deal-55', title: 'Данные из CRM' } }))
    const { wrapper, router } = await mountScreen(boardUrl + '&revision=' + REV_ID)
    await wrapper.get('[data-testid="canvas-zoom-in"]').trigger('click')
    await wrapper.get('.canvas-viewport-group:last-child button:nth-child(2)').trigger('click')
    await wrapper.get(nodeA).trigger('click')
    await wrapper.get('[data-testid="canvas-open-link-btn"]').trigger('click')
    await wrapper.get('[data-testid="boards-link-open-full"]').trigger('click')
    await flushPromises()
    expect(http.mock.calls[1]?.[0]).toBe('/api/v1/crm/deals/deal-55')
    expect(wrapper.get('[data-testid="boards-deal-card"]').text()).toContain('Данные из CRM')
    router.back()
    await flushPromises()
    expect(router.currentRoute.value.query).toMatchObject({ node: BOARD_ID, revision: REV_ID, focusObject: NODE_A })
    expect(wrapper.find('[data-testid="boards-deal-card"]').exists()).toBe(false)
    expect(wrapper.get(nodeA).classes()).toContain('is-selected')
    expect(wrapper.get(nodeA).attributes('style')).toContain('left: 100px')
    expect(wrapper.get('.canvas-stage').attributes('style')).toContain('translate(40px, 0px) scale(1.1)')
    wrapper.unmount()
  })

  it('creates and links a task, opens its card and restores the selected object after remount', async () => {
    const record = createBoardRecord({ title: 'Задачи', templateId: 'blank', id: BOARD_ID })
    record.scene = makeLinkedScene()
    saveBoardRecords(boardScope, [record])
    const workspace = vi.fn().mockResolvedValueOnce({ actor: 'user-1', company: 'co-1', permissions: ['tasks.task.create'] })
      .mockResolvedValueOnce({ id: 'task-42' })
    vi.spyOn(client, 'getApiClient').mockReturnValue({ ...client.getApiClient(), workspace })
    const { wrapper, router } = await mountScreen(boardUrl)
    await wrapper.get(nodeA).trigger('click')
    await wrapper.get('[data-testid="canvas-move-right"]').trigger('click')
    await wrapper.get('[data-testid="canvas-zoom-in"]').trigger('click')
    await wrapper.get('[data-testid="canvas-create-task-btn"]').trigger('click')
    await wrapper.get('[data-testid="boards-task-form"]').trigger('submit')
    await flushPromises()
    expect(workspace.mock.calls[1]?.[1]).toBe('task')
    expect(loadBoardRecords(boardScope)[0]?.links?.[NODE_A]?.taskId).toBe('task-42')
    await wrapper.get('[data-testid="canvas-create-task-btn"]').trigger('click')
    await wrapper.get('[data-testid="boards-link-open-full"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.path).toBe('/work/tasks')
    expect(router.currentRoute.value.query.task).toBe('task-42')
    expect(wrapper.find(nodeA).exists()).toBe(false)
    router.back()
    await flushPromises()
    expect(wrapper.get(nodeA).classes()).toContain('is-selected')
    expect(wrapper.get(nodeA).attributes('style')).toContain('left: 120px')
    expect(wrapper.get('[data-testid="canvas-zoom-value"]').text()).toBe('110%')
    wrapper.unmount()
  })
})

describe('C11 protected previews', () => {
  it('waits for the gallery ACL and renders only the authorized server preview', async () => {
    seedBoard()
    const pending = delayedResponse()
    vi.spyOn(globalThis, 'fetch').mockReturnValueOnce(pending.promise)
    const { wrapper } = await mountScreen()
    expect(wrapper.html()).not.toMatch(/Закрытая|Узел А/)
    pending.resolve(Response.json({
      nodeId: BOARD_ID, name: 'Актуальная версия', etag: '"v2"', abilities: { view: true, edit: false },
      content: { schemaVersion: 1, objects: [] },
    }))
    await flushPromises()
    expect(wrapper.get('[data-board-card]').text()).toContain('Актуальная версия')
    expect(wrapper.html()).not.toMatch(/Закрытая|Узел А/)
    wrapper.unmount()
  })

  it('refuses a PUT with an empty precondition or an unconfirmed response', async () => {
    const http = vi.fn(async () => Response.json({ ok: true }))
    expect((await saveCanvasSnapshot(BOARD_ID, makeLinkedScene(), '', http)).status).toBe('error')
    expect(http).not.toHaveBeenCalled()
    expect((await saveCanvasSnapshot(BOARD_ID, makeLinkedScene(), '"v1"', http)).status).toBe('error')
  })
})
