import {money, date, words, stamp} from './formatters.mjs'

const MAX_ITERATIONS = 50_000
const MAX_BYTES = 16_777_216
const identifier = /^[a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_]+)*$/
const forbidden = new Set(['constructor', 'prototype', '__proto__'])
const formatters = new Map([['money_ru', money], ['date_ru', date], ['words_ru', words], ['@ep_stamp', stamp]])

function expression(path) {
  const keys = path.split('.')
  if (!identifier.test(path) || keys.some(key => forbidden.has(key))) throw new Error('Invalid path')
  return keys
}

function lookup(keys, contexts) {
  const first = keys[0]
  if (first === 'item' || first === 'this') return descend(contexts[0], keys.slice(1))
  for (const context of contexts) {
    if (context !== null && typeof context === 'object' && Object.hasOwn(context, first)) return descend(context, keys)
  }
  return null
}

function descend(context, keys) {
  for (const key of keys) {
    if (context === null || typeof context !== 'object' || !Object.hasOwn(context, key)) return null
    context = context[key]
  }
  return context
}

function text(value) {
  if (value === null) return ''
  if (typeof value !== 'string' && typeof value !== 'boolean' && !Number.isSafeInteger(value)) throw new Error('Expected scalar')
  const output = String(value)
  if (/[\u0000-\u0008\u000b\u000c\u000e-\u001f\ufffe\uffff]/u.test(output)) throw new Error('Invalid XML text')
  return output.replace(/[&<>"']/g, char => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&apos;'}[char]))
}

function directive(source) {
  const parts = source.trim().split(/\s+/)
  if (parts.length === 2 && ['#each', '#if'].includes(parts[0])) {
    return {kind: parts[0].slice(1), keys: expression(parts[1]), body: [], alternate: null}
  }
  if (parts.length === 1 && ['else', '/each', '/if'].includes(parts[0])) return {kind: parts[0]}
  if (parts.length === 1) return {kind: 'value', keys: expression(parts[0])}
  if (parts.length === 2 && formatters.has(parts[0])) return {kind: 'value', keys: expression(parts[1]), formatter: parts[0]}
  throw new Error('Unknown template expression')
}

function parse(parts, depth) {
  const body = []
  const frames = [{body}]
  for (const part of parts) {
    const current = frames.at(-1)
    if (part.kind === 'each' || part.kind === 'if') {
      if (depth + frames.length > 8) throw new Error('Template nesting limit')
      current.body.push(part)
      frames.push({block: part, body: part.body})
    } else if (part.kind === 'else') {
      if (current.block?.kind !== 'if' || current.block.alternate !== null) throw new Error('Unexpected else')
      current.block.alternate = []
      current.body = current.block.alternate
    } else if (part.kind === '/each' || part.kind === '/if') {
      if (current.block?.kind !== part.kind.slice(1)) throw new Error('Unmatched template block')
      frames.pop()
    } else {
      current.body.push(part)
    }
  }
  if (frames.length !== 1) throw new Error('Unclosed template block')
  return body
}

function inline(source, depth) {
  const parts = source.split(/(\{\{[^{}]*\}\})/u).filter(Boolean).map(part => {
    if (/^\{\{[^{}]*\}\}$/u.test(part)) return directive(part.slice(2, -2))
    if (part.includes('{{') || part.includes('}}')) throw new Error('Unbalanced template expression')
    return {kind: 'literal', data: text(part)}
  })
  return parse(parts, depth)
}

function compile(part) {
  if (typeof part === 'string') return {kind: 'literal', data: part}
  if (typeof part.marker === 'string') return directive(part.marker.slice(2, -2))
  if (Array.isArray(part.children)) {
    return {kind: 'container', before: part.before, after: part.after, children: parse(part.children.map(compile), 0)}
  }
  if (Array.isArray(part.slots)) {
    return {kind: 'slots', xml: part.xml, slots: part.slots.map(slot => inline(slot, 0)[0])}
  }
  return {kind: 'paragraph', xml: part.xml, children: inline(part.text, 0)}
}

function evaluate(node, contexts) {
  const value = lookup(node.keys, contexts)
  return text(node.formatter ? formatters.get(node.formatter)(value) : value)
}

function emit(nodes, contexts, sink, budget, depth = 0) {
  if (depth > 8) throw new Error('Template nesting limit')
  for (const node of nodes) {
    switch (node.kind) {
      case 'literal':
        sink(node.data)
        break
      case 'value':
        sink(evaluate(node, contexts))
        break
      case 'slots':
        sink(node.xml.replace(/<!--merge-slot-(\d+)-->/g, (_, index) => evaluate(node.slots[Number(index)], contexts)))
        break
      case 'container':
        sink(node.before)
        emit(node.children, contexts, sink, budget, depth)
        sink(node.after)
        break
      case 'paragraph': {
        const [before, after] = node.xml.split('<!--merge-slot-->')
        sink(before)
        emit(node.children, contexts, sink, budget, depth)
        sink(after)
        break
      }
      case 'if': {
        const value = lookup(node.keys, contexts)
        const truthy = Array.isArray(value) ? value.length > 0 : Boolean(value)
        emit((truthy ? node.body : node.alternate) ?? [], contexts, sink, budget, depth + 1)
        break
      }
      case 'each': {
        const list = lookup(node.keys, contexts)
        if (!Array.isArray(list)) throw new Error('Expected array for each')
        budget.iterations += list.length
        if (budget.iterations > MAX_ITERATIONS) throw new Error('Iteration limit')
        for (const item of list) emit(node.body, [item, ...contexts], sink, budget, depth + 1)
        break
      }
    }
  }
}

function assertDepth(nodes, depth = 0) {
  if (depth > 8) throw new Error('Template nesting limit')
  for (const node of nodes) {
    if (node.kind === 'container' || node.kind === 'paragraph') assertDepth(node.children, depth)
    if (node.kind === 'each' || node.kind === 'if') {
      assertDepth(node.body, depth + 1)
      if (node.alternate !== null) assertDepth(node.alternate, depth + 1)
    }
  }
}

export function merge(parts, snapshot) {
  const budget = {iterations: 0, bytes: 0}
  return parts.map(part => {
    const root = compile(part)
    assertDepth([root])
    const chunks = []
    emit([root], [snapshot], chunk => {
      budget.bytes += Buffer.byteLength(chunk)
      if (budget.bytes > MAX_BYTES) throw new Error('Output limit')
      chunks.push(chunk)
    }, budget)
    return chunks.join('')
  })
}
