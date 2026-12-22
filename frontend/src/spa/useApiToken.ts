import { computed, onBeforeUnmount, onMounted, reactive } from 'vue'

type Kind = '' | 'error' | 'success'
type Summary = { created_at: number } | null
type I18n = {
  t: (text: string, args?: Record<string, string>) => string
  date: (value: Date, options?: Intl.DateTimeFormatOptions) => string
}

/** The signed-in person's own API token: whether there is one, make or replace it, revoke it. */
export function useApiToken() {
  const i18n = (window as unknown as { lifeOsI18n: I18n }).lifeOsI18n
  const t = i18n.t
  const life = new AbortController()
  const state = reactive({ ready: false, busy: false, retry: false, current: null as Summary, secret: '', password: '' })
  const message = reactive({ text: '', kind: '' as Kind })
  let csrf = ''

  function say(text: string, kind: Kind = '') { message.text = text ? t(text) : ''; message.kind = kind }
  const failure = (error: unknown) => error instanceof Error ? error.message : String(error)
  const status = computed(() => state.current
    ? t('Token created {date}.', { date: i18n.date(new Date(state.current.created_at * 1000), { year: 'numeric', month: 'short', day: 'numeric' }) })
    : t('No token yet.'))

  async function request<T>(body?: Record<string, unknown>): Promise<T> {
    const response = await fetch('/api-token.php', {
      redirect: 'error', cache: 'no-store', signal: life.signal,
      headers: { Accept: 'application/json', ...(body ? { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf } : {}) },
      ...(body ? { method: 'POST', body: JSON.stringify(body) } : {}),
    })
    const data = await response.json().catch(() => { throw new Error(t('The server could not complete this request. Reload and try again.')) })
    if (!response.ok) throw new Error(typeof data.error === 'string' ? t(data.error) : t('Could not complete the request.'))
    return data
  }

  async function load() {
    state.retry = false
    say('')
    try {
      const data = await request<{ token: Summary; csrf: string }>()
      csrf = data.csrf
      state.current = data.token
      state.ready = true
    } catch (error) {
      if (life.signal.aborted) return
      state.retry = true
      say(failure(error), 'error')
    }
  }

  /** One request at a time; the password is dropped as soon as the server accepts it. */
  async function act<T>(action: 'create' | 'revoke', done: (data: T) => void, success: string) {
    if (state.busy || !state.password) return
    state.busy = true
    say('')
    try {
      done(await request<T>({ action, current_password: state.password }))
      state.password = ''
      say(success, 'success')
    } catch (error) {
      if (!life.signal.aborted) say(failure(error), 'error')
    } finally { state.busy = false }
  }

  const create = () => act<{ token: string; created_at: number }>('create', data => {
    state.secret = data.token
    state.current = { created_at: data.created_at }
  }, 'Token ready.')
  function revoke() {
    if (state.busy || !state.password || !confirm(t('Revoke your token? Apps using it stop working at once.'))) return
    void act('revoke', () => { state.current = null; state.secret = '' }, 'Token revoked.')
  }
  async function copy() {
    if (!state.secret) return
    try {
      await navigator.clipboard.writeText(state.secret)
      say('Token copied.', 'success')
    } catch { say('Could not copy. Select the token and copy it by hand.', 'error') }
  }
  /** The token is shown once: drop it, and the typed password, when the person leaves the page. */
  function forget() { state.secret = ''; state.password = '' }

  onMounted(load)
  onBeforeUnmount(() => life.abort())
  return { t, state, message, status, load, create, revoke, copy, forget }
}
