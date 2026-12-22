import { onBeforeUnmount, onMounted, reactive } from 'vue'

export type CopyType = 'note' | 'page' | 'board'
type Member ={ username: string; is_you: boolean }
type Summary = { household?: { members?: Member[]; share_key?: string; shared_habits?: number[] } | null; csrf?: string }

/**
 * What the person can show their partner. `partner` stays empty, and every share control stays hidden, unless
 * there are two people and the tab is in Mine: Ours is already shared.
 */
export function useSharing() {
  const browser = window as unknown as { lifeOsSpace?: { current(): string } }
  const life = new AbortController()
  const state = reactive({ partner: '', shareKey: '', sharedHabits: [] as number[], busy: false, failed: false })
  let csrf = ''

  function apply(data: Summary) {
    const members = data.household?.members ?? []
    state.partner = members.length > 1 ? members.find(member => !member.is_you)?.username ?? '' : ''
    state.shareKey = data.household?.share_key ?? ''
    state.sharedHabits = data.household?.shared_habits ?? []
  }

  async function load() {
    if (browser.lifeOsSpace?.current() === 'ours') return
    try {
      const response = await fetch('/household.php', { headers: { Accept: 'application/json' }, cache: 'no-store', redirect: 'error', signal: life.signal })
      if (!response.ok) return
      const data = await response.json() as Summary
      csrf = data.csrf ?? ''
      state.failed = false
      apply(data)
    } catch { /* Without a readable household there is nothing to share with. */ }
  }

  async function shareHabit(id: number, shared: boolean) {
    if (state.busy) return
    state.busy = true
    state.failed = false
    try {
      const response = await fetch('/household.php', {
        method: 'POST', redirect: 'error', signal: life.signal,
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
        body: JSON.stringify({ action: 'share_habit', id, shared }),
      })
      if (!response.ok) throw new Error('Not shared')
      apply(await response.json() as Summary)
    } catch {
      state.failed = true
    } finally { state.busy = false }
  }

  /** Puts a copy of a saved item into Ours. Answers with the reason when it could not. */
  async function copy(type: CopyType, id: string): Promise<string> {
    const failed = "Couldn't copy. Retry"
    try {
      const response = await fetch('/household.php', {
        method: 'POST', redirect: 'error', signal: life.signal,
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
        body: JSON.stringify({ action: 'copy', type, id }),
      })
      if (response.ok) return ''
      const data = await response.json() as { error?: string }
      return data.error || failed
    } catch { return failed }
  }

  onMounted(load)
  onBeforeUnmount(() => life.abort())
  return { state, load, shareHabit, copy }
}
