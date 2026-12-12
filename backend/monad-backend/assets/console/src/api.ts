// The one way the console talks to the server: /admin/api on the session cookie.
//
// Writes carry the session CSRF token (X-Console-Csrf). A 401 means the session ended: the
// shell shows a sign-in banner instead of a broken page. Nothing sensitive is cached here;
// a generated password lives only in the component that received it.
import { reactive } from 'vue'
import { withRange } from './range'

const root = document.getElementById('console')!
export const config = {
  base: root.dataset.base ?? '/admin/console',
  api: root.dataset.api ?? '/admin/api',
  timezone: root.dataset.timezone ?? 'Europe/Bratislava',
}

export interface Session {
  user: { id: string; name: string | null; email: string }
  timezone: string
  csrf: string
  logout: string
}

export const auth = reactive<{ session: Session | null; expired: boolean }>({ session: null, expired: false })

export class ApiError extends Error {
  constructor(public status: number, message: string, public body: unknown = null) {
    super(message)
  }
}

async function request<T>(method: string, path: string, body?: unknown): Promise<T> {
  // X-Requested-With keeps Symfony from saving an API URL as the post-login target.
  const headers: Record<string, string> = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
  if (method !== 'GET') {
    headers['Content-Type'] = 'application/json'
    headers['X-Console-Csrf'] = auth.session?.csrf ?? ''
  }
  const res = await fetch(config.api + path, {
    method,
    headers,
    credentials: 'same-origin',
    body: body === undefined ? undefined : JSON.stringify(body),
  })
  if (res.status === 401) {
    auth.expired = true
    throw new ApiError(401, 'Your session ended. Sign in again.')
  }
  const type = res.headers.get('Content-Type') ?? ''
  const data = type.includes('json') ? await res.json() : null
  if (!res.ok) {
    const msg = (data && typeof data === 'object' && 'message' in data && typeof data.message === 'string')
      ? data.message
      : res.status === 403 ? 'The server refused this action (403). Reload the console and try again.'
      : `The server answered ${res.status}.`
    throw new ApiError(res.status, msg, data)
  }
  return data as T
}

export const api = {
  get: <T>(path: string) => request<T>('GET', path),
  /** GET with the console's time range appended (see range.ts). */
  ranged: <T>(path: string) => request<T>('GET', withRange(path)),
  post: <T>(path: string, body: unknown = {}) => request<T>('POST', path, body),
}

export async function loadSession(): Promise<Session> {
  const s = await api.get<Session>('/session')
  auth.session = s
  return s
}
