import { Image } from '@tiptap/extension-image'
import type { Editor } from '@tiptap/vue-3'
import DocxWorker from '@vaulter/editor-pro-vue/worker?worker'
import type {
  DocxWorkerRequest,
  DocxWorkerResponse,
  TipTapDoc,
  TipTapNode,
} from '@vaulter/editor-pro-docx/browser'
import * as v from 'valibot'
import { FileSchema, CreatedSchema } from '~/core/contracts/workspace'
import type { useWorkspace } from '~/composables/useWorkspace'

type Api = ReturnType<typeof useWorkspace>['api']

export function validUrl(value: string, image = false) {
  return (
    !/[\s\u202a-\u202e\u2066-\u2069]/u.test(value) &&
    URL.canParse(value) &&
    (/^https:\/\//i.test(value) || (!image && /^(http:\/\/|mailto:)/i.test(value)))
  )
}

function imageType(data: string) {
  if (data.startsWith('iVBORw0KGgo')) return 'image/png'
  if (data.startsWith('/9j/')) return 'image/jpeg'
  if (data.startsWith('R0lGOD')) return 'image/gif'
  if (data.startsWith('UklGR') && atob(data.slice(0, 16)).slice(8) === 'WEBP') return 'image/webp'
  throw new Error('Выберите PNG, JPEG, GIF или WebP.')
}

export async function uploadImage(file: File, parent: string, api: Api) {
  if (!file.size || file.size > 5 * 1024 * 1024) throw new Error('Выберите изображение до 5 МБ.')
  const data = await new Promise<string>((resolve, reject) => {
    const reader = new FileReader()
    reader.onload = () => resolve(String(reader.result).split(',')[1]!)
    reader.onerror = () => reject(new Error('Не удалось прочитать файл.'))
    reader.readAsDataURL(file)
  })
  imageType(data)
  const { id } = v.parse(
    CreatedSchema,
    await api('upload', {
      name: file.name,
      operation: crypto.randomUUID(),
      parent,
      data,
    })
  )
  // The stored reference contains no access token. Each viewer downloads with their own permissions.
  return new URL('/drive/files?image=' + id, window.location.origin).href
}

export function documentImage(api: Api) {
  return Image.extend({
    parseHTML() {
      return [
        {
          tag: 'img[src]',
          getAttrs: (node) => (validUrl(node.getAttribute('src') ?? '', true) ? {} : false),
        },
      ]
    },
    addNodeView() {
      return ({ node }) => {
        const dom = document.createElement('img')
        const src = String(node.attrs.src)
        dom.alt = node.attrs.alt || 'Изображение'
        dom.referrerPolicy = 'no-referrer'
        const url = URL.canParse(src) ? new URL(src) : null
        const id = url?.pathname === '/drive/files' ? url.searchParams.get('image') : null
        const controller = new AbortController()
        if (id && v.is(v.pipe(v.string(), v.uuid()), id)) {
          void api('download', { id }, controller.signal)
            .then((result) => {
              const { data } = v.parse(FileSchema, result)
              dom.src = 'data:' + imageType(data) + ';base64,' + data
            })
            .catch(() => {
              dom.alt = 'Изображение недоступно'
            })
        } else if (validUrl(src, true)) dom.src = src
        return { dom, destroy: () => controller.abort() }
      }
    },
  })
}

function download(name: string, data: BlobPart, type: string) {
  const link = document.createElement('a')
  link.download = name
  link.href = URL.createObjectURL(new Blob([data], { type }))
  link.click()
  setTimeout(() => URL.revokeObjectURL(link.href), 5000)
}

export async function saveAs(editor: Editor, name: string, format: string) {
  if (format === 'txt') {
    download(name + '.txt', editor.getText(), 'text/plain;charset=utf-8')
    return
  }
  const rendered = editor.view.dom.querySelectorAll<HTMLImageElement>(
    'img:not(.ProseMirror-separator)'
  )
  const source = (index: number) => {
    const current = rendered[index]?.getAttribute('src')
    if (!current) throw new Error('Дождитесь загрузки всех изображений.')
    return current
  }
  if (format === 'html') {
    const page = document.implementation.createHTMLDocument(name)
    page.head.insertAdjacentHTML(
      'afterbegin',
      '<meta charset="utf-8"><meta name="referrer" content="no-referrer"><style>body{max-width:760px;margin:3em auto;font:16px/1.5 sans-serif}img,table{max-width:100%}table{border-collapse:collapse}td,th{border:1px solid #999;padding:6px}</style>'
    )
    page.body.innerHTML = editor.getHTML()
    Array.from(page.images).forEach((image, index) => {
      image.src = source(index)
    })
    download(
      name + '.html',
      '<!doctype html>' + page.documentElement.outerHTML,
      'text/html;charset=utf-8'
    )
    return
  }
  const doc = editor.getJSON() as TipTapDoc
  // Vaulter's DOCX mapper expects an inline image inside a paragraph. Tiptap
  // stores it as a block. Only use bytes the current viewer has already loaded.
  let index = 0
  function mapImages(node: TipTapNode): TipTapNode {
    if (node.type !== 'image')
      return node.content ? { ...node, content: node.content.map(mapImages) } : node
    const src = source(index)
    const image = rendered[index++]!
    if (!/^data:image\/(png|jpeg|gif);base64,/.test(src) || !image.naturalWidth)
      throw new Error('Для внешних изображений и WebP используйте экспорт HTML или печать.')
    const width = Math.min(600, image.naturalWidth)
    const height = Math.round((image.naturalHeight * width) / image.naturalWidth)
    return {
      type: 'paragraph',
      content: [{ type: 'image', attrs: { ...node.attrs, src, width, height } }],
    }
  }
  const content = doc.content?.map(mapImages)
  const worker = new DocxWorker()
  const response = await new Promise<Extract<DocxWorkerResponse, { ok: boolean }>>((resolve, reject) => {
    const fail = () => reject(new Error('Не удалось собрать DOCX. Попробуйте сохранить как HTML.'))
    worker.onerror = fail
    worker.onmessageerror = fail
    const id = crypto.randomUUID()
    worker.onmessage = ({ data }: MessageEvent<DocxWorkerResponse>) => {
      if (data.id !== id) return
      if ('ok' in data) resolve(data)
      else if (data.kind === 'cancelled') fail()
    }
    worker.postMessage({
      id,
      kind: 'export',
      input: { document: { type: 'doc', content }, title: name },
    } satisfies DocxWorkerRequest)
  }).finally(() => worker.terminate())
  if (
    !response.ok ||
    response.result.blocked ||
    !('binary' in response.result) ||
    !response.result.binary
  )
    throw new Error('Часть документа нельзя перенести в DOCX. Сохраните его как HTML.')
  if (
    response.result.report.summary.warning &&
    !window.confirm('Часть оформления может измениться при экспорте. Скачать DOCX?')
  )
    return
  download(
    name + '.docx',
    new Uint8Array(response.result.binary),
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
  )
}
