/**
 * Errors returned by the EventOS API are RFC 9457 problem documents
 * (application/problem+json) with a stable machine-readable `code`.
 */
export interface ProblemDocument {
  type?: string
  title?: string
  status?: number
  detail?: string
  code?: string
  request_id?: string
  errors?: Record<string, string[]>
}

export class ApiError extends Error {
  readonly status: number
  readonly code: string
  readonly errors: Record<string, string[]>
  readonly requestId: string | undefined

  constructor(status: number, problem: ProblemDocument) {
    super(problem.detail || problem.title || `Request failed (${status})`)
    this.name = 'ApiError'
    this.status = status
    this.code = problem.code ?? (status === 0 ? 'network_error' : 'unknown_error')
    this.errors = problem.errors ?? {}
    this.requestId = problem.request_id
  }

  /** First validation message of a field, if any. */
  field(name: string): string | undefined {
    return this.errors[name]?.[0]
  }

  get isValidation(): boolean {
    return this.status === 422 && Object.keys(this.errors).length > 0
  }
}

export function isApiError(error: unknown, code?: string): error is ApiError {
  return error instanceof ApiError && (code === undefined || error.code === code)
}

/** A user-facing message for any thrown value. */
export function errorMessage(error: unknown): string {
  if (error instanceof ApiError) {
    if (error.status === 0) return 'Geen verbinding met de server. Probeer het opnieuw.'
    if (error.status === 429) return 'Te veel pogingen. Wacht even en probeer het opnieuw.'
    return error.message
  }
  return 'Er ging iets mis. Probeer het opnieuw.'
}
