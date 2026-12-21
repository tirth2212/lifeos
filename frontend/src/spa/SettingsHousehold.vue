<script setup lang="ts">
import { watch } from 'vue'
import { HOUSEHOLD_MAX_MEMBERS, useHousehold } from './useHousehold'

const props = defineProps<{ active: boolean }>()
const { t, state, message, initials, days, load, create, invite, leave, copy, forget } = useHousehold()
watch(() => props.active, on => { if (!on) forget() })
</script>

<template>
<section class="settings-card" id="household" aria-labelledby="householdTitle">
  <header class="section-heading"><span class="section-number" aria-hidden="true">04</span><div><h2 id="householdTitle">Household</h2><p>Share a space with your partner. Your own workspace stays private to you.</p></div></header>
  <p v-if="!state.ready && !state.retry" class="hint">{{ t('Loading household…') }}</p>
  <div v-else-if="state.retry" class="household-actions"><button type="button" class="secondary" :disabled="state.loading" @click="load">{{ t('Retry') }}</button></div>
  <div v-else-if="!state.household" id="householdEmpty">
    <p class="hint">{{ t('You are not in a household yet. Create one, then invite your partner with a link.') }}</p>
    <div class="household-actions"><button type="button" class="primary" :disabled="state.busy" @click="create">{{ t('Create household') }}</button></div>
  </div>
  <template v-else>
    <div class="users-list" role="list" :aria-label="t('Household members')">
      <div v-for="member in state.household.members" :key="member.username" class="user-row household-member" role="listitem"><span class="avatar" aria-hidden="true">{{ initials(member.username) }}</span><div class="user-info"><div class="user-name">{{ member.username }} <span v-if="member.is_you" class="pill you">{{ t('You') }}</span></div></div></div>
    </div>
    <p v-if="state.household.members.length >= HOUSEHOLD_MAX_MEMBERS" id="householdFull" class="hint">{{ t('Your household is full. Two people is the limit.') }}</p>
    <template v-else>
      <div v-if="!state.invite" class="household-actions"><button type="button" class="primary" :disabled="state.busy" @click="invite">{{ t('Invite your partner') }}</button></div>
      <div v-else>
        <label for="householdLink">{{ t('Invite link') }}</label>
        <div class="invite-link"><input id="householdLink" :value="state.invite.url" readonly dir="ltr" spellcheck="false" @focus="($event.target as HTMLInputElement).select()"><button type="button" class="secondary" @click="copy">{{ t('Copy link') }}</button></div>
        <p id="householdLinkNote" class="hint">{{ t('This link is shown once and works for {days} days. Anyone who opens it can join as a member, so send it privately.', { days: days(state.invite.days) }) }}</p>
      </div>
    </template>
    <div class="household-actions"><button type="button" class="secondary" :disabled="state.busy" @click="leave">{{ t('Leave household') }}</button></div>
  </template>
  <p class="status" id="householdMessage" :class="message.kind" role="status" aria-live="polite">{{ message.text }}</p>
</section>
</template>
