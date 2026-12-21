import { onBeforeUnmount, onMounted, reactive } from 'vue'

type Kind = '' | 'error' | 'success'
type Member = { username: string; is_you: boolean }
type Household = { members: Member[] } | null
type Invite = { url: string; days: number }
type I18n = { t: (text: string, args?: Record<string, string>) => string; number?: (value: number) => string }

export const HOUSEHOLD_MAX_MEMBERS = 2
const SECONDS_PER_DAY = 86400

/**
 * The signed-in person's household panel: look, create, invite, leave.
 * The server never exposes the hidden shared account, only the people in it.
 */
export function useHousehold() {
  const i18n = (window as unknown as { lifeOsI18n: I18n }).lifeOsI18n
  const t = i18n.t
  const life = new AbortController()
  const state = reactive({ ready: false, loading: false, busy: false, retry: false, household: null as Household, invite: null as Invite | null })
  const message = reactive({ text: '', kind: '' as Kind })
  let csrf = ''

  function say(text: string, kind: Kind = '') { message.text = text ? t(text) : ''; message.kind = kind }
  const failure = (error: unknown) => error instanceof Error ? error.message : String(error)
  const initials = (name: string) => Array.from(name || '?').slice(0, 2).join('').toUpperCase()

  async function request<T>(body?: Record<string, unknown>): Promise<T> {
    const response = await fetch('/household.php', {
      redirect: 'error', cache: 'no-store', signal: life.signal,
      headers: { Accept: 'application/json', ...(body ? { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf } : {}) },
      ...(body ? { method: 'POST', body: JSON.stringify(body) } : {}),
    })
    const data = await response.json().catch(() => { throw new Error(t('The server could not complete this request. Reload and try again.')) })
    if (!response.ok) throw new Error(typeof data.error === 'string' ? t(data.error) : t('Could not complete the request.'))
    return data
  }

  async function load() {
    if (state.loading) return
    state.loading = true
    state.retry = false
    say('')
    try {
      const data = await request<{ household: Household; csrf: string }>()
      csrf = data.csrf
      state.household = data.household
      state.ready = true
    } catch (error) {
      if (life.signal.aborted) return
      state.retry = true
      say(failure(error), 'error')
    } finally { state.loading = false }
  }

  /** One request at a time: a second click while one is running does nothing. */
  async function act(action: string, done: (data: Record<string, unknown>) => void, success: string) {
    if (state.busy) return
    state.busy = true
    say('')
    try {
      done(await request<Record<string, unknown>>({ action }))
      say(success, 'success')
    } catch (error) {
      if (!life.signal.aborted) say(failure(error), 'error')
    } finally { state.busy = false }
  }

  const create = () => act('create', data => { state.household = data.household as Household }, 'Household created.')
  const invite = () => act('invite', data => {
    state.invite = { url: location.origin + String(data.link), days: Math.round(Number(data.expires_in) / SECONDS_PER_DAY) }
  }, 'Invite link ready.')
  function leave() {
    if (state.busy || !confirm(t('Leave your household? You lose access to the shared space. Nothing is deleted, and your partner keeps what is there.'))) return
    void act('leave', data => { state.household = data.household as Household; state.invite = null }, 'You left the household.')
  }
  async function copy() {
    if (!state.invite) return
    try {
      await navigator.clipboard.writeText(state.invite.url)
      say('Link copied.', 'success')
    } catch { say('Could not copy. Select the link and copy it by hand.', 'error') }
  }
  /** The invite link is a one-time secret: drop it when the person leaves the page. */
  function forget() { state.invite = null }
  const days = (value: number) => i18n.number?.(value) ?? String(value)

  onMounted(load)
  onBeforeUnmount(() => life.abort())
  return { t, state, message, initials, days, load, create, invite, leave, copy, forget }
}
