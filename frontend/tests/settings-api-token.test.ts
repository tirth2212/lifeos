import { afterEach, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, ref } from 'vue'
import SettingsApiToken from '../src/spa/SettingsApiToken.vue'

let unmount: (() => void) | undefined
afterEach(() => {
  unmount?.()
  unmount = undefined
  document.body.replaceChildren()
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
})

const TOKEN = 'lifeos_' + 'a'.repeat(64)
const json = (data: unknown, status = 200) => new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } })
const settle = async () => { for (let i = 0; i < 20; i++) await Promise.resolve(); await nextTick() }
const text = (selector: string) => document.querySelector(selector)?.textContent?.trim() ?? ''
const button = (label: string) => Array.from(document.querySelectorAll('button')).find(item => item.textContent?.trim() === label) as HTMLButtonElement | undefined
const field = (id: string) => document.getElementById(id) as HTMLInputElement | null

async function mounting(start: { created_at: number } | null, overrides: Record<string, () => Response> = {}) {
  vi.stubGlobal('lifeOsI18n', {
    t: (s: string, args: Record<string, string> = {}) => s.replace(/\{(.*?)\}/g, (match, key) => args[key] ?? match),
    date: (value: Date) => value.toISOString().slice(0, 10),
  })
  const request = vi.fn(async (path: string, opts?: RequestInit) => {
    if (path !== '/api-token.php') return new Response('', { status: 404 })
    const action = opts?.method === 'POST' ? JSON.parse(String(opts.body)).action : 'read'
    if (overrides[action]) return overrides[action]()
    if (action === 'create') return json({ token: TOKEN, created_at: 1_800_000_000 }, 201)
    if (action === 'revoke') return json({ token: null })
    return json({ token: start, csrf: 'fixture-csrf' })
  })
  vi.stubGlobal('fetch', request)
  const root = document.createElement('div')
  document.body.append(root)
  const active = ref(true)
  const app = createApp({ render: () => h(SettingsApiToken, { active: active.value }) })
  app.mount(root)
  unmount = () => app.unmount()
  await settle()
  return { request, active }
}
const posts = (request: ReturnType<typeof vi.fn>) => request.mock.calls.filter(([, opts]) => opts?.method === 'POST')
async function type(value: string) {
  const input = field('apiTokenPassword')!
  input.value = value
  input.dispatchEvent(new Event('input'))
  await settle()
}
async function press(label: string) {
  button(label)!.click()
  await settle()
}

it('offers to create a token and will not ask the server without a password', async () => {
  const { request } = await mounting(null)
  expect(text('#apiTokenState')).toBe('No token yet.')
  expect(button('Revoke token')).toBeUndefined()
  expect(button('Create token')!.disabled).toBe(true)
  expect(posts(request)).toHaveLength(0)
})

it('creates a token with the password and CSRF token, shows it once and clears the password', async () => {
  const { request } = await mounting(null)
  await type('a-long-fixture-password')
  await press('Create token')
  const [[, opts]] = posts(request)
  expect(JSON.parse(String(opts!.body))).toEqual({ action: 'create', current_password: 'a-long-fixture-password' })
  expect((opts!.headers as Record<string, string>)['X-CSRF-Token']).toBe('fixture-csrf')
  expect(field('apiToken')!.value).toBe(TOKEN)
  expect(field('apiToken')!.readOnly).toBe(true)
  expect(field('apiTokenPassword')!.value).toBe('')
  expect(text('#apiTokenState')).toBe('Token created 2027-01-15.')
  expect(button('Replace token')).toBeTruthy()
})

it('copies the token', async () => {
  const writeText = vi.fn(async () => {})
  vi.stubGlobal('navigator', { clipboard: { writeText } })
  await mounting(null)
  await type('a-long-fixture-password')
  await press('Create token')
  await press('Copy token')
  expect(writeText).toHaveBeenCalledWith(TOKEN)
  expect(text('#apiTokenMessage')).toBe('Token copied.')
})

it('forgets the token when the person leaves the Settings page', async () => {
  const { active } = await mounting(null)
  await type('a-long-fixture-password')
  await press('Create token')
  active.value = false
  await settle()
  expect(field('apiToken')).toBeNull()
  expect(field('apiTokenPassword')!.value).toBe('')
})

it('revokes after confirmation and not when it is declined', async () => {
  const confirm = vi.fn(() => false)
  vi.stubGlobal('confirm', confirm)
  const { request } = await mounting({ created_at: 1_800_000_000 })
  await type('a-long-fixture-password')
  await press('Revoke token')
  expect(posts(request)).toHaveLength(0)
  confirm.mockReturnValue(true)
  await press('Revoke token')
  expect(JSON.parse(String(posts(request)[0]![1]!.body)).action).toBe('revoke')
  expect(text('#apiTokenState')).toBe('No token yet.')
  expect(text('#apiTokenMessage')).toBe('Token revoked.')
})

it('shows the server error and keeps the current token state', async () => {
  vi.stubGlobal('confirm', vi.fn(() => true))
  await mounting({ created_at: 1_800_000_000 }, { create: () => json({ error: 'Your current password is incorrect.' }, 403) })
  await type('wrong-password')
  await press('Replace token')
  expect(text('#apiTokenMessage')).toBe('Your current password is incorrect.')
  expect(document.getElementById('apiTokenMessage')!.classList.contains('error')).toBe(true)
  expect(field('apiToken')).toBeNull()
  expect(text('#apiTokenState')).toContain('Token created')
})

it('lets the person retry when loading fails', async () => {
  const { request } = await mounting(null, { read: () => json({ error: 'Unable to manage the API token. Try again.' }, 503) })
  expect(button('Create token')).toBeUndefined()
  await press('Retry')
  expect(request.mock.calls.filter(([, opts]) => !opts?.method)).toHaveLength(2)
})
