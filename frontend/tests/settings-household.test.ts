import { afterEach, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, ref } from 'vue'
import SettingsHousehold from '../src/spa/SettingsHousehold.vue'

let unmount: (() => void) | undefined
afterEach(() => {
  unmount?.()
  unmount = undefined
  document.body.replaceChildren()
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
})

const TOKEN = 'a'.repeat(64)
const json = (data: unknown, status = 200) => new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } })
const settle = async () => { for (let i = 0; i < 20; i++) await Promise.resolve(); await nextTick() }
const text = (selector: string) => document.querySelector(selector)?.textContent?.trim() ?? ''
const button = (label: string) => Array.from(document.querySelectorAll('button')).find(item => item.textContent?.trim() === label) as HTMLButtonElement | undefined

type Household = { members: { username: string; is_you: boolean }[] } | null
const alone: Household = { members: [{ username: 'Sam', is_you: true }] }
const pair: Household = { members: [{ username: 'Sam', is_you: true }, { username: 'Alex', is_you: false }] }

async function mounting(start: Household, overrides: Record<string, () => Response> = {}) {
  vi.stubGlobal('lifeOsI18n', { t: (s: string, args: Record<string, string> = {}) => s.replace(/\{(.*?)\}/g, (match, key) => args[key] ?? match) })
  let current = start
  const request = vi.fn(async (path: string, opts?: RequestInit) => {
    if (path !== '/household.php') return new Response('', { status: 404 })
    const action = opts?.method === 'POST' ? JSON.parse(String(opts.body)).action : 'read'
    if (overrides[action]) return overrides[action]()
    if (action === 'create') { current = alone; return json({ household: current }, 201) }
    if (action === 'invite') return json({ link: '/join/' + TOKEN, expires_in: 604800 }, 201)
    if (action === 'leave') { current = null; return json({ household: null }) }
    return json({ household: current, csrf: 'fixture-csrf' })
  })
  vi.stubGlobal('fetch', request)
  const root = document.createElement('div')
  document.body.append(root)
  const active = ref(true)
  const app = createApp({ render: () => h(SettingsHousehold, { active: active.value }) })
  app.mount(root)
  unmount = () => app.unmount()
  await settle()
  return { request, active }
}
const posts = (request: ReturnType<typeof vi.fn>) => request.mock.calls.filter(([, opts]) => opts?.method === 'POST')

it('offers to create a household when the person has none', async () => {
  await mounting(null)
  expect(text('#householdEmpty')).toContain('not in a household yet')
  expect(button('Create household')).toBeTruthy()
  expect(button('Invite your partner')).toBeUndefined()
  expect(button('Leave household')).toBeUndefined()
})

it('creates a household with the CSRF token and then lists the person', async () => {
  const { request } = await mounting(null)
  button('Create household')!.click()
  await settle()
  const [[, opts]] = posts(request)
  expect(JSON.parse(String(opts!.body))).toEqual({ action: 'create' })
  expect((opts!.headers as Record<string, string>)['X-CSRF-Token']).toBe('fixture-csrf')
  expect(document.querySelectorAll('.household-member')).toHaveLength(1)
  expect(text('.household-member')).toContain('Sam')
  expect(text('.household-member .pill.you')).toBe('You')
  expect(text('#householdMessage')).toBe('Household created.')
})

it('shows the invite link once as a full URL and says how long it lasts', async () => {
  const { request } = await mounting(alone)
  button('Invite your partner')!.click()
  await settle()
  expect(JSON.parse(String(posts(request)[0]![1]!.body))).toEqual({ action: 'invite' })
  const field = document.getElementById('householdLink') as HTMLInputElement
  expect(field.value).toBe(location.origin + '/join/' + TOKEN)
  expect(field.readOnly).toBe(true)
  expect(text('#householdLinkNote')).toContain('7 days')
  expect(text('#householdLinkNote')).toContain('send it privately')
})

it('copies the link and reports it', async () => {
  const writeText = vi.fn(async () => {})
  vi.stubGlobal('navigator', { clipboard: { writeText } })
  await mounting(alone)
  button('Invite your partner')!.click()
  await settle()
  button('Copy link')!.click()
  await settle()
  expect(writeText).toHaveBeenCalledWith(location.origin + '/join/' + TOKEN)
  expect(text('#householdMessage')).toBe('Link copied.')
})

it('asks to copy by hand when the clipboard is unavailable', async () => {
  vi.stubGlobal('navigator', { clipboard: { writeText: vi.fn(async () => { throw new Error('denied') }) } })
  await mounting(alone)
  button('Invite your partner')!.click()
  await settle()
  button('Copy link')!.click()
  await settle()
  expect(text('#householdMessage')).toContain('copy it by hand')
  expect(document.getElementById('householdMessage')!.classList.contains('error')).toBe(true)
})

it('says the household is full and offers no invite when two people are in it', async () => {
  await mounting(pair)
  expect(document.querySelectorAll('.household-member')).toHaveLength(2)
  expect(button('Invite your partner')).toBeUndefined()
  expect(text('#householdFull')).toContain('full')
})

it('does not leave when the person declines the confirmation', async () => {
  vi.stubGlobal('confirm', vi.fn(() => false))
  const { request } = await mounting(pair)
  button('Leave household')!.click()
  await settle()
  expect(posts(request)).toHaveLength(0)
  expect(document.querySelectorAll('.household-member')).toHaveLength(2)
})

it('leaves after confirmation, drops the invite link and returns to the empty state', async () => {
  vi.stubGlobal('confirm', vi.fn(() => true))
  const { request } = await mounting(alone)
  button('Invite your partner')!.click()
  await settle()
  expect(document.getElementById('householdLink')).toBeTruthy()
  button('Leave household')!.click()
  await settle()
  expect(JSON.parse(String(posts(request).at(-1)![1]!.body))).toEqual({ action: 'leave' })
  expect(document.getElementById('householdLink')).toBeNull()
  expect(document.getElementById('householdEmpty')).toBeTruthy()
  expect(text('#householdMessage')).toBe('You left the household.')
})

it('shows the server error and lets the person retry when loading fails', async () => {
  const { request } = await mounting(null, { read: () => json({ error: 'Unable to reach your household. Try again.' }, 503) })
  expect(text('#householdMessage')).toBe('Unable to reach your household. Try again.')
  expect(document.getElementById('householdMessage')!.classList.contains('error')).toBe(true)
  expect(button('Create household')).toBeUndefined()
  expect(button('Retry')).toBeTruthy()
  button('Retry')!.click()
  await settle()
  expect(request.mock.calls.filter(([, opts]) => !opts?.method)).toHaveLength(2)
})

it('keeps a failed action on screen as an error and does not change the household', async () => {
  vi.stubGlobal('confirm', vi.fn(() => true))
  await mounting(pair, { leave: () => json({ error: 'You are not in a household.' }, 409) })
  button('Leave household')!.click()
  await settle()
  expect(text('#householdMessage')).toBe('You are not in a household.')
  expect(document.querySelectorAll('.household-member')).toHaveLength(2)
})

it('forgets the one-time invite link when the person leaves the Settings page', async () => {
  const { active } = await mounting(alone)
  button('Invite your partner')!.click()
  await settle()
  expect(document.getElementById('householdLink')).toBeTruthy()
  active.value = false
  await settle()
  expect(document.getElementById('householdLink')).toBeNull()
  expect(button('Invite your partner')).toBeTruthy()
})

it('does not send a second request while one is running', async () => {
  const { request } = await mounting(null)
  let release: (response: Response) => void = () => {}
  request.mockImplementationOnce(() => new Promise<Response>(resolve => { release = resolve }))
  const create = button('Create household')!
  create.click()
  create.click()
  await settle()
  expect(posts(request)).toHaveLength(1)
  release(json({ household: alone }, 201))
  await settle()
})
