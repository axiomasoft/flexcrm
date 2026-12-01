import test from 'node:test'
import assert from 'node:assert/strict'
import {merge} from '../../src/Infrastructure/Ooxml/ooxml-merge/merge.mjs'

const paragraph = text => ({xml: '<w:p><!--merge-slot--></w:p>', text})
const marker = text => ({marker: '{{' + text + '}}'})
const root = (...children) => ({before: '<w:body>', after: '</w:body>', children})

test('interpolates exact money and XML-escapes data and signature text', () => {
  const snapshot = {deal: {title: 'A & <B>', price: '123456789012345.67'}, signer: {
    name: 'Иванов & Партнёры', certificate: '<1234>', valid_from: '2026-01-01', valid_until: '2027-01-01',
  }}
  const [xml] = merge([root(paragraph('{{deal.title}} {{money_ru deal.price}} {{@ep_stamp signer}}'))], snapshot)
  assert.match(xml, /A &amp; &lt;B&gt; 123 456 789 012 345,67 ₽/)
  assert.match(xml, /Сертификат: &lt;1234&gt; · Владелец: Иванов &amp; Партнёры/)
})

test('repeats structural blocks and supports nested conditional text', () => {
  const [xml] = merge([root(marker('#each items'),
    paragraph('{{#if present}}{{name}}{{else}}missing{{/if}}'), marker('/each'))],
  {items: [{present: true, name: 'first'}, {present: false}]})
  assert.equal(xml, '<w:body><w:p>first</w:p><w:p>missing</w:p></w:body>')
})

test('hard-stops when aggregate iterations exceed 50,000', () => {
  const template = root(marker('#each items'), marker('/each'), marker('#each items'), marker('/each'))
  assert.throws(() => merge([template], {items: Array(25001).fill(0)}), /Iteration limit/)
})

test('an inherited slot and a call expression are refused', () => {
  assert.throws(() => merge([paragraph('{{constructor.constructor("fixture")()}}')], {}))
  assert.throws(() => merge([paragraph('{{constructor.name}}')], {}))
  assert.throws(() => merge([paragraph('{{a.__proto__.name}}')], {}))
})

test('rejects nine nested blocks even when the branch is not selected', () => {
  const nested = root(...Array.from({length: 8}, () => marker('#if a')), paragraph('{{#if a}}extra{{/if}}'),
    ...Array.from({length: 8}, () => marker('/if')))
  assert.throws(() => merge([nested], {a: false}), /nesting limit/)
})

test('validates dates and writes Russian words', () => {
  assert.deepEqual(merge([paragraph('{{date_ru day}} {{words_ru total}}')], {day: '2024-02-29', total: '21001'}),
    ['<w:p>29.02.2024 двадцать одна тысяча один</w:p>'])
  assert.throws(() => merge([paragraph('{{date_ru day}}')], {day: '2025-02-29'}), /Invalid date/)
})

test('keeps substituted text out of the directive grammar', () => {
  assert.deepEqual(merge([paragraph('{{value}}')], {value: '{{untouched}} <tag/>'}), ['<w:p>{{untouched}} &lt;tag/&gt;</w:p>'])
})
