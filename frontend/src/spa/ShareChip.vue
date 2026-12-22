<script setup lang="ts">
defineProps<{ shared: boolean; partner: string; disabled?: boolean }>()
defineEmits<{ toggle: [] }>()
const i18n = (window as unknown as { lifeOsI18n?: { t(key: string, args?: Record<string, string>): string } }).lifeOsI18n
const t = (key: string, args?: Record<string, string>) => i18n?.t(key, args) ?? key
</script>

<template>
<button type="button" class="share-chip" :aria-pressed="shared" :disabled="disabled" @click.stop="$emit('toggle')" @keydown.enter.stop @keydown.space.stop>
  <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
    <path v-if="shared" d="M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 10v-2a5 5 0 0 1 5-5h4a5 5 0 0 1 5 5v2m0-18a4 4 0 0 1 0 8m2 3a5 5 0 0 1 4 5v2" />
    <path v-else d="M6 11V8a6 6 0 1 1 12 0v3M5 11h14v10H5Z" />
  </svg>
  <span data-i18n-skip>{{ shared ? t('Shared with {name}', { name: partner }) : t('Just me') }}</span>
</button>
</template>

<style>
.share-chip{display:inline-flex;align-items:center;gap:6px;min-height:36px;padding:6px 12px;border:1px solid var(--border);border-radius:999px;font-size:12px;color:var(--text-secondary);cursor:pointer}
.share-chip{max-width:100%;text-align:start}
.share-chip svg{width:14px;height:14px;flex:none}
.share-chip span{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.habit-main{display:grid;justify-items:start;gap:6px;min-width:0;flex:1}
.goal-share{margin-block-end:10px}
.share-chip[aria-pressed=true]{background:var(--accent-soft);border-color:transparent;color:var(--accent)}
</style>
