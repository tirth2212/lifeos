<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'

type Space = 'mine' | 'ours'
type Spaces = { current(): Space; set(next: Space): void; reset(): void }
const browser = window as unknown as { lifeOsSpace?: Spaces; lifeOsI18n?: { t(key: string): string } }
const t = (key: string) => browser.lifeOsI18n?.t(key) ?? key
const spaces = browser.lifeOsSpace
const current = ref<Space>(spaces?.current() ?? 'mine')
const available = ref(false)
const life = new AbortController()

onMounted(async () => {
  if (!spaces) return
  try {
    const response = await fetch('/household.php', { headers: { Accept: 'application/json' }, cache: 'no-store', redirect: 'error', signal: life.signal })
    if (!response.ok) return
    const data = await response.json() as { household?: unknown }
    available.value = Boolean(data.household)
    // Left in Ours after the household ended: your own space is the only one that is still yours.
    if (!available.value && current.value === 'ours') spaces.reset()
  } catch { /* Without a readable household the switcher stays hidden. */ }
})
onBeforeUnmount(() => life.abort())
</script>

<template>
<div v-if="available" class="space-switcher-wrap">
  <div class="space-switcher" role="group" :aria-label="t('Workspace')">
    <button type="button" :aria-pressed="current === 'mine'" @click="spaces?.set('mine')">{{ t('Mine') }}</button>
    <button type="button" :aria-pressed="current === 'ours'" @click="spaces?.set('ours')">{{ t('Ours') }}</button>
  </div>
  <p v-if="current === 'ours'" class="space-note">{{ t('Shared with your partner') }}</p>
</div>
</template>

<style>
.space-switcher{display:flex;padding:3px;border:1px solid var(--border);border-radius:9px;gap:2px}
.space-switcher button{flex:1;padding:7px 10px;border-radius:6px;font-size:12px;color:var(--text-secondary);cursor:pointer}
.space-switcher button[aria-pressed=true]{background:var(--accent-soft);color:var(--accent)}
.space-note{margin:6px 2px 0;font-size:11px;color:var(--accent)}
/* A phone's top bar has no room for the switcher next to the other controls, so it takes its own row. */
@media(max-width:520px){header.os-nav{flex-wrap:wrap;height:auto}header.os-nav .space-switcher-wrap{order:1;flex-basis:100%}.space-switcher button{min-height:44px}}
html[data-space=ours] body::before{content:'';position:fixed;inset:0 0 auto 0;height:3px;background:var(--accent);z-index:1000;pointer-events:none}
</style>
