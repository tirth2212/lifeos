import { onBeforeUnmount, onMounted, reactive } from 'vue'

type Member = { username: string; is_you: boolean }

/** Who can have paid for something in the shared ledger. Stays empty in Mine, where nothing is shared. */
export function useHouseholdMembers() {
  const browser = window as unknown as { lifeOsSpace?: { current(): string } }
  const life = new AbortController()
  const state = reactive({ names: [] as string[], you: '' })

  async function load() {
    if (browser.lifeOsSpace?.current() !== 'ours') return
    try {
      const response = await fetch('/household.php', { headers: { Accept: 'application/json' }, cache: 'no-store', redirect: 'error', signal: life.signal })
      if (!response.ok) return
      const data = await response.json() as { household?: { members?: Member[] } | null }
      const members = data.household?.members ?? []
      state.names = members.map(member => member.username)
      state.you = members.find(member => member.is_you)?.username ?? ''
    } catch { /* Without a readable household the expense is simply saved untagged. */ }
  }

  onMounted(load)
  onBeforeUnmount(() => life.abort())
  return state
}
