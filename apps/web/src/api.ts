export type Workspace = { id: string; name: string; role: string }
export type User = { id: string; name: string; email: string; workspaces: Workspace[] }

export class ApiError extends Error {
  status: number
  errors: Record<string, string[]>

  constructor(status: number, message: string, errors: Record<string, string[]> = {}) {
    super(message)
    this.status = status
    this.errors = errors
  }
}

const xsrf = () => decodeURIComponent(document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/)?.[1] ?? '')

/** Full JSON body of a call to /api/v1 with Sanctum cookie auth, or null on 204. */
async function call(path: string, method: string, body: unknown, retry: boolean): Promise<any> {
  if (method !== 'GET' && !xsrf()) await fetch('/sanctum/csrf-cookie')
  const res = await fetch(`/api/v1${path}`, {
    method,
    headers: {
      Accept: 'application/json',
      ...(body ? { 'Content-Type': 'application/json' } : {}),
      ...(method !== 'GET' ? { 'X-XSRF-TOKEN': xsrf() } : {}),
    },
    body: body ? JSON.stringify(body) : undefined,
  })
  if (res.status === 419 && retry) {
    // Stale XSRF cookie (e.g. session store reset): fetch a fresh one and retry once.
    await fetch('/sanctum/csrf-cookie')
    return call(path, method, body, false)
  }
  if (res.status === 204) return null
  const json = await res.json().catch(() => ({}))
  if (!res.ok) throw new ApiError(res.status, json.message ?? res.statusText, json.errors)
  return json
}

/** JSON call to /api/v1 with Sanctum cookie auth. Returns `data`, or null on 204. */
export async function api<T>(path: string, method = 'GET', body?: unknown): Promise<T | null> {
  const json = await call(path, method, body, true)
  return json ? (json.data as T) : null
}

/** Cursor-paged GET: `data` plus `meta.next_cursor` / `meta.prev_cursor` (null at the ends). */
export async function apiPage<T>(path: string): Promise<{ data: T[]; meta: { next_cursor: string | null; prev_cursor: string | null } }> {
  return call(path, 'GET', undefined, true)
}
