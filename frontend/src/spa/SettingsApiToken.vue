<script setup lang="ts">
import { watch } from 'vue'
import { useApiToken } from './useApiToken'

const props = defineProps<{ active: boolean }>()
const { t, state, message, status, load, create, revoke, copy, forget } = useApiToken()
watch(() => props.active, on => { if (!on) forget() })
</script>

<template>
<div id="apiAccess" class="confirmation">
  <h3>{{ t('API token') }}</h3>
  <p class="hint">{{ t('Lets an app or assistant, such as the LifeOS MCP server, use your workspace and your shared space. Treat it like a password.') }}</p>
  <div v-if="state.retry" class="household-actions"><button type="button" class="secondary" @click="load">{{ t('Retry') }}</button></div>
  <form v-else-if="state.ready" @submit.prevent="create">
    <p id="apiTokenState" class="hint">{{ status }}</p>
    <template v-if="state.secret">
      <label for="apiToken">{{ t('New token') }}</label>
      <div class="invite-link"><input id="apiToken" :value="state.secret" readonly dir="ltr" spellcheck="false" autocomplete="off" @focus="($event.target as HTMLInputElement).select()"><button type="button" class="secondary" @click="copy">{{ t('Copy token') }}</button></div>
      <p class="hint">{{ t('This token is shown once. Store it somewhere private.') }}</p>
    </template>
    <label for="apiTokenPassword">{{ t('Current password') }}</label>
    <input id="apiTokenPassword" v-model="state.password" type="password" autocomplete="current-password">
    <div class="household-actions">
      <button type="submit" class="secondary" :disabled="state.busy || !state.password">{{ t(state.current ? 'Replace token' : 'Create token') }}</button>
      <button v-if="state.current" type="button" class="secondary" :disabled="state.busy || !state.password" @click="revoke">{{ t('Revoke token') }}</button>
    </div>
  </form>
  <p class="status" id="apiTokenMessage" :class="message.kind" role="status" aria-live="polite">{{ message.text }}</p>
</div>
</template>
