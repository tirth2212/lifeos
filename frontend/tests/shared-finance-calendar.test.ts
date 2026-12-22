import { afterEach, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, provide } from 'vue'
import FinanceView from '../src/spa/FinanceView.vue'
import FinanceEditor from '../src/spa/FinanceEditor.vue'
import { createFinanceLedger, financeLedgerKey } from '../src/spa/finance-ledger'
import { useHouseholdMembers } from '../src/spa/useHouseholdMembers'
import { sharedEvents } from '../src/spa/calendar-shared'

let unmount: (() => void) | undefined
afterEach(() => {
  unmount?.()
  unmount = undefined
  document.body.replaceChildren()
  vi.unstubAllGlobals()
})

const t = (key: string, values?: Record<string, string>) => key.replace(/\{(\w+)\}/g, (_, name) => values?.[name] ?? '')
const i18n = () => vi.stubGlobal('lifeOsI18n', { t, number: String, date: () => 'Jan' })
const settle = async () => { for (let i = 0; i < 30; i++) await Promise.resolve(); await nextTick() }

function mount(component: object) {
  const root = document.createElement('div')
  document.body.append(root)
  const app = createApp(component)
  app.mount(root)
  unmount = () => app.unmount()
  return root
}

const ledgerState = {
  incomes: [],
  expenses: [
    { id: 'a', categoryId: 'food', desc: 'Groceries', amount: 10, paidBy: 'sam' },
    { id: 'b', categoryId: 'food', desc: 'Untagged', amount: 5 },
  ],
  categories: [{ id: 'food', label: 'Food', target: 100 }],
}

function view(space: string) {
  i18n()
  vi.stubGlobal('lifeOsSpace', { current: () => space })
  const ledger = createFinanceLedger()
  const root = mount({ setup() { provide(financeLedgerKey, ledger); return () => h(FinanceView) } })
  ledger.publish({ state: ledgerState, period: 'Current', periods: ['Current'], currency: 'Toman' })
  return root
}

it('shows who paid on tagged expenses only, and names the ledger by space', async () => {
  const root = view('ours')
  await nextTick()
  expect(root.querySelector('[data-expense-id="a"] .paid-by')?.textContent).toBe('Paid by sam')
  expect(root.querySelector('[data-expense-id="b"] .paid-by')).toBeNull()
  expect(root.querySelector('.eyebrow')?.textContent).toBe('Shared ledger')
})

it('keeps the personal ledger labelled private', async () => {
  const root = view('mine')
  await nextTick()
  expect(root.querySelector('.eyebrow')?.textContent).toBe('Private ledger')
})

function editor(members: string[], paidBy: string) {
  i18n()
  const draft = { kind: 'expense', base: {}, name: '', amount: '', date: '2026-01-01', category: '', description: '', icon: 'tag', unlimited: false, error: '', reading: false, fileName: '', sheets: [], paidBy }
  return { draft, root: mount({ render: () => h(FinanceEditor, { draft, members, state: ledgerState, currency: 'Toman', period: 'Current', theme: 'dark', today: '2026-01-02', saving: false, t } as never) }) }
}

it('offers both people as payer on an expense', async () => {
  const { draft, root } = editor(['alex', 'sam'], 'alex')
  await nextTick()
  const select = root.querySelector<HTMLSelectElement>('#expensePaidBy')!
  expect(Array.from(select.options).map(option => option.value)).toEqual(['', 'alex', 'sam'])
  expect(select.value).toBe('alex')
  select.value = 'sam'
  select.dispatchEvent(new Event('change'))
  await nextTick()
  expect(draft.paidBy).toBe('sam')
})

it('hides the payer field without a household', async () => {
  const { root } = editor([], '')
  await nextTick()
  expect(root.querySelector('#expensePaidBy')).toBeNull()
})

function members(space: string) {
  const fetch = vi.fn(async () => new Response(JSON.stringify({ household: { members: [{ username: 'alex', is_you: true }, { username: 'sam', is_you: false }] } })))
  vi.stubGlobal('fetch', fetch)
  vi.stubGlobal('lifeOsSpace', { current: () => space })
  let result!: ReturnType<typeof useHouseholdMembers>
  mount({ setup() { result = useHouseholdMembers(); return () => null } })
  return { fetch, result }
}

it('loads who can have paid, in Ours', async () => {
  const { result } = members('ours')
  await settle()
  expect(result).toEqual({ names: ['alex', 'sam'], you: 'alex' })
})

it('asks nothing in Mine', async () => {
  const { fetch, result } = members('mine')
  await settle()
  expect(fetch).not.toHaveBeenCalled()
  expect(result.names).toEqual([])
})

it('turns shared dated todos and goals into calendar events', () => {
  const events = sharedEvents({
    list: [{ title: 'Pay rent', due: '2026-01-05' }, { title: 'Someday', due: '' }],
    goals: [
      { title: 'Run 5k', owner: 'sam', is_you: false, deadline: '2026-01-09', percent: 40 },
      { title: 'Our trip', owner: null, is_you: false, deadline: '2026-01-07', percent: 100 },
      { title: 'No date', owner: null, is_you: false, deadline: null, percent: 0 },
    ],
  }, t)
  expect(events.map(e => [e.source, e.title, e.date, e.columnName, e.completed, e.target])).toEqual([
    ['todo', 'Pay rent', '2026-01-05', 'Shared list', false, 'todo'],
    ['goal', 'Run 5k', '2026-01-09', 'sam', false, 'dashboard'],
    ['goal', 'Our trip', '2026-01-07', 'Ours', true, 'goals'],
  ])
  expect(new Set(events.map(e => e.id)).size).toBe(3)
})

it('survives a household view with nothing in it', () => {
  expect(sharedEvents({ state: 'none' }, t)).toEqual([])
})
