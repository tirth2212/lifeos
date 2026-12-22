<script setup lang="ts">
import { ref, watch } from 'vue'
import type { CopyType } from './useSharing'

const props = defineProps<{ type: CopyType; id: string; partner: string; disabled?: boolean; copy: (type: CopyType, id: string) => Promise<string> }>()
const i18n = (window as unknown as { lifeOsI18n?: { t(key: string): string } }).lifeOsI18n
const t = (key: string) => i18n?.t(key) ?? key
const busy = ref(false), done = ref(false), problem = ref('')

watch(() => props.id, () => { done.value = false; problem.value = '' })

async function run() {
  const id = props.id
  busy.value = true
  problem.value = ''
  const error = await props.copy(props.type, id)
  busy.value = false
  if (id !== props.id) return
  done.value = !error
  problem.value = error
}
</script>

<template>
<span v-if="partner && id" class="copy-to-ours-wrap">
  <button type="button" class="copy-to-ours" :disabled="disabled || busy || done" @click="run">{{ done ? t('Copied to Ours') : t('Copy to Ours') }}</button>
  <span v-if="problem" role="alert" class="copy-to-ours-problem">{{ t(problem) }}</span>
</span>
</template>

<style>
.copy-to-ours-wrap{display:inline-flex;flex-wrap:wrap;align-items:center;gap:8px}
.copy-to-ours{min-height:44px;padding:6px 12px;border:1px solid var(--border);border-radius:999px;font-size:12px;color:var(--text-secondary);cursor:pointer}
.copy-to-ours:disabled{opacity:.6;cursor:default}
.copy-to-ours-problem{font-size:12px;color:var(--text-secondary)}
</style>
