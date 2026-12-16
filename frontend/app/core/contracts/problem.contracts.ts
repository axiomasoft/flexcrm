import * as v from 'valibot'

export const ProblemDetailsSchema = v.object({
  type: v.optional(v.string(), 'about:blank'),
  title: v.optional(v.string(), 'Ошибка запроса'),
  status: v.number(),
  error_code: v.optional(v.string()),
  detail: v.optional(v.string()),
  instance: v.optional(v.string()),
  errors: v.optional(v.record(v.string(), v.array(v.string()))),
})

export type ProblemDetails = v.InferOutput<typeof ProblemDetailsSchema>

export class ApiError extends Error {
  public readonly status: number
  public readonly errorCode: string
  public readonly detail: string
  public readonly fieldErrors: Readonly<Record<string, readonly string[]>>

  public constructor(problem: ProblemDetails) {
    super(problem.detail || problem.title || `HTTP ${problem.status}`)
    this.name = 'ApiError'
    this.status = problem.status
    this.errorCode = problem.error_code ?? `http_${problem.status}`
    this.detail = problem.detail || problem.title || 'Не удалось выполнить запрос.'
    this.fieldErrors = problem.errors ?? {}
  }
}
