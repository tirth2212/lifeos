<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'

type Goal = { title: string; owner: string | null; is_you: boolean; deadline: string | null; due_soon: boolean; percent: number | null }
type Habit = { name: string; owner: string | null; is_you: boolean; days: boolean[] }
type Score = { username: string; is_you: boolean; shares: boolean; score: number | null }
type Us = {
  state: 'none' | 'solo' | 'together'; partner: string | null; departed: string | null
  list: { title: string; due: string }[]; goals: Goal[]; habits: Habit[]; scores: Score[]
}

const props = defineProps<{ active: boolean }>()
const browser = window as unknown as {
  lifeOsI18n?: { t(key: string, args?: Record<string, string>): string; number?(value: number): string }
  lifeOsSpace?: { current(): string }
}
const t = (key: string, args?: Record<string, string>) => browser.lifeOsI18n?.t(key, args) ?? key
const number = (value: number) => browser.lifeOsI18n?.number?.(value) ?? String(value)

const us = ref<Us | null>(null)
const tab = ref<'mine' | 'us'>('mine')
const failed = ref(false)
const busy = ref(false)
const household = ref(false)
const root = ref<HTMLElement | null>(null)
const life = new AbortController()
let csrf = ''
let score: number | null = null
let published: number | null = null

const me = computed(() => us.value?.scores?.find(item => item.is_you))
const nothing = computed(() => !us.value?.list.length && !us.value?.goals.length && !us.value?.habits.length)
const owner = (item: { owner: string | null; is_you: boolean }) => item.owner === null ? t('Ours') : item.is_you ? t('You') : item.owner

async function load() {
  failed.value = false
  try {
    const response = await fetch('/household.php?view=us', { headers: { Accept: 'application/json' }, cache: 'no-store', redirect: 'error', signal: life.signal })
    if (!response.ok) throw new Error('Us unavailable')
    const data = await response.json() as { us: Us; csrf: string }
    csrf = data.csrf
    us.value = data.us
    household.value = data.us.state !== 'none'
    if (!household.value) tab.value = 'mine'
    void publish()
  } catch {
    if (!life.signal.aborted) failed.value = true
  }
}

async function send(body: Record<string, unknown>) {
  const response = await fetch('/household.php', {
    method: 'POST', redirect: 'error', signal: life.signal,
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
    body: JSON.stringify(body),
  })
  if (!response.ok) throw new Error('Request failed')
}

/** The score shown to a partner is your own space's, and only once you have opted in. */
async function publish() {
  if (!me.value?.shares || score === null || score === published || browser.lifeOsSpace?.current() === 'ours') return
  published = score
  try { await send({ action: 'score', score }) } catch { published = null }
}

async function change(body: Record<string, unknown>) {
  if (busy.value) return
  busy.value = true
  try {
    await send(body)
    published = null
    await load()
  } catch {
    failed.value = true
  } finally { busy.value = false }
}

function select(next: 'mine' | 'us') {
  tab.value = next
  if (next === 'us') void load()
}
function scored(event: Event) {
  const value = (event as CustomEvent<number>).detail
  if (!Number.isInteger(value)) return
  score = value
  void publish()
}
// The rest of the Overview is Mine; it is hidden, not unmounted, while Us is open.
watch(tab, value => {
  const main = root.value?.closest('main')
  if (value === 'us') main?.setAttribute('data-overview', 'us')
  else main?.removeAttribute('data-overview')
})
watch(() => props.active, active => { if (active) void load() })
window.addEventListener('lifeos-score', scored, { signal: life.signal })
onMounted(load)
onBeforeUnmount(() => life.abort())
</script>

<template>
<div ref="root" class="overview-us">
  <div v-if="household" class="overview-tabs" role="group" :aria-label="t('Overview')">
    <button type="button" :aria-pressed="tab === 'mine'" @click="select('mine')">{{ t('Mine') }}</button>
    <button type="button" :aria-pressed="tab === 'us'" @click="select('us')">{{ t('Us') }}</button>
  </div>
  <section v-if="tab === 'us'" class="us-panel" aria-live="polite">
    <p v-if="failed" class="us-note">{{ t("Couldn't load Us.") }} <button type="button" class="us-action" @click="load">{{ t('Retry') }}</button></p>
    <template v-else-if="us">
      <p v-if="us.departed" class="us-note">
        <span data-i18n-skip>{{ t('{name} left your household.', { name: us.departed }) }}</span>
        {{ t('Nothing was deleted.') }}
        <button type="button" class="us-action" :disabled="busy" @click="change({ action: 'dismiss_departed' })">{{ t('Dismiss') }}</button>
      </p>
      <div v-if="us.state === 'solo'" class="us-block">
        <h2>{{ t('Just you so far') }}</h2>
        <p>{{ t('Us shows what you and your partner choose to share. Everything else stays private.') }}</p>
        <a class="us-action" href="#/settings">{{ t('Invite your partner') }}</a>
      </div>
      <template v-else>
        <p v-if="nothing" class="us-note">{{ t('Nothing shared yet. Share a goal or a habit.') }}</p>
        <div v-if="us.list.length || us.goals.length" class="us-block">
          <h2>{{ t('Shared list and goals') }}</h2>
          <ul>
            <li v-for="(item, index) in us.list" :key="'task' + index">
              <span dir="auto" data-i18n-skip>{{ item.title }}</span><small data-i18n-skip>{{ item.due }}</small>
            </li>
            <li v-for="(goal, index) in us.goals" :key="'goal' + index" :class="{ soon: goal.due_soon }">
              <span dir="auto" data-i18n-skip>{{ goal.title }}</span>
              <small data-i18n-skip>{{ owner(goal) }}<template v-if="goal.percent !== null"> · {{ number(goal.percent) }}%</template><template v-if="goal.deadline"> · {{ goal.deadline }}</template></small>
            </li>
          </ul>
        </div>
        <div v-if="us.habits.length" class="us-block">
          <h2>{{ t('Shared habits') }}</h2>
          <ul>
            <li v-for="(habit, index) in us.habits" :key="index">
              <span dir="auto" data-i18n-skip>{{ habit.name }}</span><small data-i18n-skip>{{ owner(habit) }}</small>
              <span class="us-days" role="img" :aria-label="t('{count} of the last 7 days', { count: number(habit.days.filter(Boolean).length) })">
                <i v-for="(done, day) in habit.days" :key="day" class="us-day" :class="{ done }"></i>
              </span>
            </li>
          </ul>
        </div>
        <div class="us-block">
          <h2>{{ t('Daily scores') }}</h2>
          <ul>
            <li v-for="person in us.scores" :key="person.username">
              <span dir="auto" data-i18n-skip>{{ person.is_you ? t('You') : person.username }}</span>
              <small>{{ person.shares ? person.score === null ? t('No score yet today') : number(person.score) : person.is_you ? t('Private') : t('Keeps their score private') }}</small>
            </li>
          </ul>
          <button v-if="me" type="button" class="us-action" :disabled="busy" @click="change({ action: 'score_sharing', enabled: !me.shares })">
            {{ me.shares ? t('Stop sharing my score') : t('Share my score') }}
          </button>
        </div>
      </template>
    </template>
    <div v-else class="us-block us-loading" :aria-label="t('Loading')"><i></i><i></i><i></i></div>
  </section>
</div>
</template>

<style>
#dashboard[data-overview=us] > :not(header):not(.overview-us){display:none !important}
.overview-tabs{display:inline-flex;gap:2px;padding:3px;border:1px solid var(--border);border-radius:9px;margin-block:0 12px}
.overview-tabs button{min-height:44px;min-width:72px;padding:6px 14px;border-radius:6px;font-size:13px;color:var(--text-secondary);cursor:pointer}
.overview-tabs button[aria-pressed=true]{background:var(--accent-soft);color:var(--accent)}
.us-panel{display:grid;gap:12px}
.us-block{border:1px solid var(--border);border-radius:12px;padding:16px}
.us-block h2{font-size:14px;margin:0 0 10px}
.us-block ul{list-style:none;margin:0;padding:0;display:grid;gap:10px}
.us-block li{display:flex;flex-wrap:wrap;align-items:center;gap:8px}
.us-block li > span:first-child{flex:1;min-width:0;overflow-wrap:anywhere}
.us-block li small{color:var(--text-secondary)}
.us-block li.soon > span:first-child{font-weight:600}
.us-days{display:inline-flex;gap:4px}
.us-day{width:14px;height:14px;border-radius:4px;border:1px solid var(--border)}
.us-day.done{background:var(--accent);border-color:var(--accent)}
.us-note{color:var(--text-secondary);margin:0}
.us-action{display:inline-flex;align-items:center;min-height:44px;color:var(--accent);cursor:pointer}
.us-loading{display:grid;gap:10px}
.us-loading i{height:14px;border-radius:6px;background:var(--accent-soft)}
</style>
