import { afterEach, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'
import UsOverview from '../src/spa/UsOverview.vue'
import ShareChip from '../src/spa/ShareChip.vue'
import { useSharing } from '../src/spa/useSharing'

let unmount: (() => void) | undefined
afterEach(() => {
  unmount?.()
  unmount = undefined
  document.body.replaceChildren()
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
})

const json = (data: unknown, status = 200) => new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } })
const settle = async () => { for (let i = 0; i < 30; i++) await Promise.resolve(); await nextTick() }
const button = (label: string) => Array.from(document.querySelectorAll('button')).find(item => item.textContent?.trim() === label) as HTMLButtonElement | undefined
const text = () => document.body.textContent ?? ''
const i18n = { t: (key: string, args?: Record<string, string>) => key.replace(/\{(\w+)\}/g, (_, name) => args?.[name] ?? ''), number: (value: number) => String(value) }

const together = (over: Record<string, unknown> = {}) => ({
  state: 'together', partner: 'Sam', departed: null,
  list: [{ title: 'Buy milk', due: '2026-03-11' }],
  goals: [{ title: 'Trip', owner: 'Sam', is_you: false, deadline: '2026-03-14', due_soon: true, percent: 50 }],
  habits: [{ name: 'Run', owner: 'Sam', is_you: false, days: [false, false, false, false, true, false, true] }],
  scores: [{ username: 'Alex', is_you: true, shares: false, score: null }, { username: 'Sam', is_you: false, shares: false, score: null }],
  ...over,
})

async function overview(us: unknown, options: { space?: string; fail?: boolean } = {}) {
  vi.stubGlobal('lifeOsI18n', i18n)
  vi.stubGlobal('lifeOsSpace', { current: () => options.space ?? 'mine', set: vi.fn(), reset: vi.fn() })
  const posts: Record<string, unknown>[] = []
  let failing = options.fail ?? false
  vi.stubGlobal('fetch', vi.fn(async (_path: string, init?: RequestInit) => {
    if (init?.method === 'POST') { posts.push(JSON.parse(String(init.body))); return json({ household: {} }) }
    if (failing) return json({ error: 'x' }, 503)
    return json({ us, csrf: 'fixture' })
  }))
  const main = document.createElement('main')
  main.id = 'dashboard'
  document.body.append(main)
  const app = createApp({ render: () => h(UsOverview, { active: true }) })
  app.mount(main)
  unmount = () => app.unmount()
  await settle()
  return { main, posts, recover: () => { failing = false }, fail: () => { failing = true } }
}
const open = async () => { button('Us')!.click(); await settle() }

it('shows no tabs without a household', async () => {
  await overview({ state: 'none' })
  expect(document.querySelector('.overview-tabs')).toBeNull()
})

it('starts on Mine and switches to Us', async () => {
  const { main } = await overview(together())
  expect(button('Mine')!.getAttribute('aria-pressed')).toBe('true')
  expect(document.querySelector('.us-panel')).toBeNull()
  await open()
  expect(main.getAttribute('data-overview')).toBe('us')
  expect(text()).toContain('Buy milk')
  expect(text()).toContain('Trip')
  expect(text()).toContain('Run')
  expect(document.querySelectorAll('.us-day.done')).toHaveLength(2)
  expect(text()).toContain('Keeps their score private')
  button('Mine')!.click()
  await settle()
  expect(main.hasAttribute('data-overview')).toBe(false)
})

it('explains a solo household and offers an invite', async () => {
  await overview({ state: 'solo', partner: null, departed: 'Sam', list: [], goals: [], habits: [], scores: [] })
  await open()
  expect(text()).toContain('Sam left your household.')
  expect(document.querySelector('.us-panel a[href="#/settings"]')?.textContent).toContain('Invite your partner')
})

it('says so when nothing is shared yet', async () => {
  await overview(together({ list: [], goals: [], habits: [] }))
  await open()
  expect(text()).toContain('Nothing shared yet. Share a goal or a habit.')
})

it('offers a retry when Us cannot load', async () => {
  const api = await overview(together())
  api.fail()
  await open()
  expect(text()).toContain("Couldn't load Us.")
  api.recover()
  button('Retry')!.click()
  await settle()
  expect(text()).toContain('Trip')
})

it('publishes nothing until the person opts in', async () => {
  const { posts } = await overview(together())
  window.dispatchEvent(new CustomEvent('lifeos-score', { detail: 71 }))
  await settle()
  expect(posts).toEqual([])
  await open()
  button('Share my score')!.click()
  await settle()
  expect(posts[0]).toEqual({ action: 'score_sharing', enabled: true })
})

it('publishes a changed score once for someone who shares it', async () => {
  const { posts } = await overview(together({ scores: [{ username: 'Alex', is_you: true, shares: true, score: null }] }))
  window.dispatchEvent(new CustomEvent('lifeos-score', { detail: 71 }))
  window.dispatchEvent(new CustomEvent('lifeos-score', { detail: 71 }))
  await settle()
  expect(posts).toEqual([{ action: 'score', score: 71 }])
})

it('never publishes a score worked out from the shared space', async () => {
  const { posts } = await overview(together({ scores: [{ username: 'Alex', is_you: true, shares: true, score: null }] }), { space: 'ours' })
  window.dispatchEvent(new CustomEvent('lifeos-score', { detail: 71 }))
  await settle()
  expect(posts).toEqual([])
})

it('labels the share chip in words and reports its state', async () => {
  vi.stubGlobal('lifeOsI18n', i18n)
  const toggled = vi.fn()
  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp({ render: () => [h(ShareChip, { shared: false, partner: 'Sam', onToggle: toggled }), h(ShareChip, { shared: true, partner: 'Sam' })] })
  app.mount(root)
  unmount = () => app.unmount()
  expect(button('Just me')!.getAttribute('aria-pressed')).toBe('false')
  expect(button('Shared with Sam')!.getAttribute('aria-pressed')).toBe('true')
  button('Just me')!.click()
  expect(toggled).toHaveBeenCalled()
})

async function sharing(options: { members?: number; space?: string } = {}) {
  vi.stubGlobal('lifeOsI18n', i18n)
  vi.stubGlobal('lifeOsSpace', { current: () => options.space ?? 'mine' })
  const members = [{ username: 'Alex', is_you: true }, { username: 'Sam', is_you: false }].slice(0, options.members ?? 2)
  const request = vi.fn(async (_path: string, init?: RequestInit) => init?.method === 'POST'
    ? json({ household: { members, share_key: 'k', shared_habits: [4] } })
    : json({ household: { members, share_key: 'k', shared_habits: [] }, csrf: 'fixture' }))
  vi.stubGlobal('fetch', request)
  let api!: ReturnType<typeof useSharing>
  const app = createApp({ setup() { api = useSharing(); return () => null } })
  app.mount(document.createElement('div'))
  unmount = () => app.unmount()
  await settle()
  return { api, request }
}

it('names the partner and shares a habit', async () => {
  const { api, request } = await sharing()
  expect(api.state.partner).toBe('Sam')
  await api.shareHabit(4, true)
  expect(api.state.sharedHabits).toEqual([4])
  expect(JSON.parse(String(request.mock.calls[1]![1]!.body))).toEqual({ action: 'share_habit', id: 4, shared: true })
})

it('offers no sharing when you are alone', async () => {
  const { api } = await sharing({ members: 1 })
  expect(api.state.partner).toBe('')
})

it('offers no sharing inside Ours, where everything is already shared', async () => {
  const { api, request } = await sharing({ space: 'ours' })
  expect(api.state.partner).toBe('')
  expect(request).not.toHaveBeenCalled()
})
