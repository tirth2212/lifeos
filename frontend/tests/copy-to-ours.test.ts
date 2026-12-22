import { afterEach, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, reactive } from 'vue'
import CopyToOurs from '../src/spa/CopyToOurs.vue'
import NotesSticky from '../src/spa/knowledge/NotesSticky.vue'
import { useSharing } from '../src/spa/useSharing'

let unmount: (() => void) | undefined
afterEach(() => {
  unmount?.()
  unmount = undefined
  document.body.replaceChildren()
  vi.unstubAllGlobals()
})

const json = (data: unknown, status = 200) => new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } })
const settle = async () => { for (let i = 0; i < 30; i++) await Promise.resolve(); await nextTick() }
const button = () => document.querySelector<HTMLButtonElement>('button.copy-to-ours')
const text = () => document.body.textContent ?? ''

function mount(props: Record<string, unknown>) {
  const root = document.createElement('div')
  document.body.append(root)
  const state = reactive(props)
  const app = createApp({ render: () => h(CopyToOurs, state as never) })
  app.mount(root)
  unmount = () => app.unmount()
  return state
}

async function sharing(answer: () => Response) {
  vi.stubGlobal('lifeOsSpace', { current: () => 'mine' })
  const posts: { body: unknown; token: string | null }[] = []
  vi.stubGlobal('fetch', vi.fn(async (_path: string, init?: RequestInit) => {
    if (init?.method !== 'POST') return json({ csrf: 'fixture', household: { members: [{ username: 'Alex', is_you: true }, { username: 'Sam', is_you: false }] } })
    posts.push({ body: JSON.parse(String(init.body)), token: new Headers(init.headers).get('X-CSRF-Token') })
    return answer()
  }))
  let api!: ReturnType<typeof useSharing>
  const app = createApp({ setup() { api = useSharing(); return () => null } })
  app.mount(document.createElement('div'))
  unmount = () => app.unmount()
  await settle()
  return { api, posts }
}

it('posts the copy and answers with no error', async () => {
  const { api, posts } = await sharing(() => json({ copied: true }, 201))
  expect(await api.copy('board', 'b1')).toBe('')
  expect(posts).toEqual([{ body: { action: 'copy', type: 'board', id: 'b1' }, token: 'fixture' }])
})

it("answers with the server's reason, or a plain one", async () => {
  const refused = await sharing(() => json({ error: 'This is already in Ours.' }, 409))
  expect(await refused.api.copy('note', 'n1')).toBe('This is already in Ours.')
  unmount!()
  const broken = await sharing(() => new Response('<html>', { status: 502 }))
  expect(await broken.api.copy('note', 'n1')).toBe("Couldn't copy. Retry")
})

it('is hidden without a partner or an item', async () => {
  const state = mount({ type: 'board', id: 'b1', partner: '', copy: vi.fn() })
  expect(button()).toBeNull()
  Object.assign(state, { partner: 'Sam', id: '' })
  await nextTick()
  expect(button()).toBeNull()
})

it('copies once, says so, and starts over for another item', async () => {
  const copy = vi.fn(async () => '')
  const state = mount({ type: 'board', id: 'b1', partner: 'Sam', copy })
  button()!.click()
  await settle()
  expect(copy).toHaveBeenCalledWith('board', 'b1')
  expect(button()!.textContent).toContain('Copied to Ours')
  expect(button()!.disabled).toBe(true)
  state.id = 'b2'
  await nextTick()
  expect(button()!.textContent).toContain('Copy to Ours')
  expect(button()!.disabled).toBe(false)
})

it('shows why a copy was refused and stays usable', async () => {
  mount({ type: 'page', id: 'p1', partner: 'Sam', copy: vi.fn(async () => 'This is already in Ours.') })
  button()!.click()
  await settle()
  expect(document.querySelector('[role=alert]')!.textContent).toContain('This is already in Ours.')
  expect(button()!.disabled).toBe(false)
})

it('offers the copy on a sticky note, never on a secret one', async () => {
  const note = reactive({ id: 'n1', title: 'T', body: '', color: 'yellow', fontFace: 'sans', fontSize: 14, secret: false, updated: 1, x: 0, y: 0, w: 220, h: 200, z: 1 })
  const copied = vi.fn()
  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp({ render: () => h(NotesSticky, {
    note, editing: false, active: true, dimmed: false, connected: false, connecting: false, boardMode: true, spaceToPan: false, scale: 1,
    nextZ: () => 2, t: (key: string) => key, locale: 'en', number: String, canCopy: true, onCopy: copied,
  } as never) })
  app.mount(root)
  unmount = () => app.unmount()
  const offer = () => document.querySelector<HTMLButtonElement>('button.copy-note')
  offer()!.click()
  expect(copied).toHaveBeenCalledOnce()
  note.secret = true
  await nextTick()
  expect(offer()).toBeNull()
})

it('cannot copy while unsaved', async () => {
  const copy = vi.fn(async () => '')
  mount({ type: 'page', id: 'p1', partner: 'Sam', copy, disabled: true })
  expect(button()!.disabled).toBe(true)
  expect(text()).toContain('Copy to Ours')
})
