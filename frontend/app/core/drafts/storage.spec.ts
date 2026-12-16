// @vitest-environment node
import { Window } from 'happy-dom'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { cleanDrafts, draftKey, lifetime, readRecord } from './storage'

beforeEach(() => {
  vi.stubGlobal('window', new Window())
})
afterEach(() => vi.unstubAllGlobals())

it('isolates drafts by user, account, company, role and entity', () => {
  const key = (scope: string[]) => draftKey(scope[0]!, scope.slice(1, 4), scope.slice(4))
  const base = ['a', 'b', 'c', 'd', 'conversation', 'task', 'x']
  for (let i = 0; i < base.length; i++) expect(key(base.with(i, 'other'))).not.toBe(key(base))
  const another = key(base.with(0, 'another'))
  for (const storage of [window.sessionStorage, window.localStorage]) {
    const data = JSON.stringify({ value: 'text', expires: Date.now() + lifetime })
    storage.setItem(key(base), data)
    storage.setItem(another, data)
    storage.setItem('theme', 'dark')
    cleanDrafts('a')
    expect(storage.getItem(key(base))).toBeNull()
    expect(readRecord(storage, another)).toBe('text')
    expect(storage.getItem('theme')).toBe('dark')
  }
})

it('purges expired, corrupt and unbounded records without restoring them', () => {
  const key = draftKey('user', ['company'], ['message', 'thread'])
  for (const raw of [
    '{',
    '{}',
    ...[Date.now() - 1, Date.now() + 2 * lifetime].map((expires) =>
      JSON.stringify({ value: 'text', expires }),
    ),
  ]) {
    window.localStorage.setItem(key, raw)
    cleanDrafts()
    expect(window.localStorage.getItem(key)).toBeNull()
  }
})
