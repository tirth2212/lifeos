import { afterEach, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'
import SpaceSwitcher from '../src/spa/SpaceSwitcher.vue'

let unmount: (() => void) | undefined
afterEach(() => {
  unmount?.()
  unmount = undefined
  document.body.replaceChildren()
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
})

const json = (data: unknown, status = 200) => new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } })
const settle = async () => { for (let i = 0; i < 20; i++) await Promise.resolve(); await nextTick() }
const button = (label: string) => Array.from(document.querySelectorAll('button')).find(item => item.textContent?.trim() === label) as HTMLButtonElement | undefined

async function mounting(options: { space?: 'mine' | 'ours'; reply?: () => Response | Promise<Response>; noSpace?: boolean } = {}) {
  const space = { current: vi.fn(() => options.space ?? 'mine'), set: vi.fn(), reset: vi.fn() }
  vi.stubGlobal('lifeOsI18n', { t: (text: string) => text })
  if (!options.noSpace) vi.stubGlobal('lifeOsSpace', space)
  const request = vi.fn(async (path: string) => path === '/household.php'
    ? (options.reply?.() ?? json({ household: { members: [{ username: 'Sam', is_you: true }] }, csrf: 'fixture' }))
    : new Response('', { status: 404 }))
  vi.stubGlobal('fetch', request)
  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp({ render: () => h(SpaceSwitcher) })
  app.mount(root)
  unmount = () => app.unmount()
  await settle()
  return { space, request }
}

it('shows nothing until the person has a household', async () => {
  await mounting({ reply: () => json({ household: null, csrf: 'fixture' }) })
  expect(document.querySelector('.space-switcher')).toBeNull()
})

it('stays hidden when the household cannot be read', async () => {
  await mounting({ reply: () => json({ error: 'Unable to reach your household. Try again.' }, 503) })
  expect(document.querySelector('.space-switcher')).toBeNull()
})

it('stays hidden when the network fails', async () => {
  await mounting({ reply: () => { throw new Error('offline') } })
  expect(document.querySelector('.space-switcher')).toBeNull()
})

it('does nothing when the space script is not loaded', async () => {
  const { request } = await mounting({ noSpace: true })
  expect(document.querySelector('.space-switcher')).toBeNull()
  expect(request).not.toHaveBeenCalled()
})

it('offers Mine and Ours, with Mine pressed by default', async () => {
  await mounting()
  expect(document.querySelector('.space-switcher')?.getAttribute('role')).toBe('group')
  expect(button('Mine')!.getAttribute('aria-pressed')).toBe('true')
  expect(button('Ours')!.getAttribute('aria-pressed')).toBe('false')
  expect(document.querySelector('.space-note')).toBeNull()
})

it('switches to Ours when asked', async () => {
  const { space } = await mounting()
  button('Ours')!.click()
  expect(space.set).toHaveBeenCalledWith('ours')
})

it('marks Ours as pressed and says it is shared', async () => {
  const { space } = await mounting({ space: 'ours' })
  expect(button('Ours')!.getAttribute('aria-pressed')).toBe('true')
  expect(button('Mine')!.getAttribute('aria-pressed')).toBe('false')
  expect(document.querySelector('.space-note')?.textContent).toContain('Shared with your partner')
  button('Mine')!.click()
  expect(space.set).toHaveBeenCalledWith('mine')
})

it('returns a tab left in Ours to your own space once the household is gone', async () => {
  const { space } = await mounting({ space: 'ours', reply: () => json({ household: null, csrf: 'fixture' }) })
  expect(space.reset).toHaveBeenCalledTimes(1)
  expect(document.querySelector('.space-switcher')).toBeNull()
})

it('does not reset a tab in Ours just because the household could not be read', async () => {
  const { space } = await mounting({ space: 'ours', reply: () => json({ error: 'Unable to reach your household. Try again.' }, 503) })
  expect(space.reset).not.toHaveBeenCalled()
})
