<script setup lang="ts">
import type { AccountProfile } from '~/composables/useAuth'

useHead({ title: 'Mon compte · Observations' })
const api = useApi()
const { user, logout } = useAuth()
const username = ref(user.value?.username ?? '')
const background = ref(user.value?.map_background ?? 'standard')
const current = ref('')
const password = ref('')
const confirmation = ref('')
const sessionPassword = ref('')
const pending = ref(false)
const notice = ref('')
const error = ref('')

async function run(action: () => Promise<void>, success = '') {
  pending.value = true
  notice.value = ''
  error.value = ''
  try {
    await action()
    notice.value = success
  } catch (failure) {
    error.value = apiError(failure)
  } finally {
    pending.value = false
  }
}

function updateProfile() {
  return run(async () => {
    user.value = (await api<{ user: AccountProfile }>('/account', {
      method: 'PATCH', body: { username: username.value, map_background: background.value },
    })).user
    username.value = user.value.username
  }, 'Profil enregistré.')
}

function changePassword() {
  return run(async () => {
    user.value = (await api<{ user: AccountProfile }>('/account/password', {
      method: 'PATCH',
      body: { current_password: current.value, password: password.value, password_confirmation: confirmation.value },
    })).user
    current.value = ''
    password.value = ''
    confirmation.value = ''
  }, 'Mot de passe modifié. Les autres sessions ont été révoquées.')
}

function revokeSessions() {
  return run(async () => {
    await api('/account/other-sessions', { method: 'DELETE', body: { current_password: sessionPassword.value } })
    sessionPassword.value = ''
  }, 'Les autres sessions ont été révoquées.')
}
</script>

<template>
  <div v-if="user" class="account-page">
    <div class="page-heading">
      <h1>Mon compte</h1>
      <button class="secondary" :disabled="pending" @click="run(logout)">Se déconnecter</button>
    </div>
    <p v-if="user.must_change_password">Choisissez un nouveau mot de passe avant d’accéder à l’application.</p>
    <p v-if="error" class="error" role="alert">{{ error }}</p>
    <p v-if="notice" class="success" role="status">{{ notice }}</p>

    <section v-if="!user.must_change_password" class="card">
      <h2>Profil</h2>
      <form class="account-form" @submit.prevent="updateProfile">
        <label>Nom d’utilisateur
          <input v-model.trim="username" autocomplete="username" autocapitalize="none" spellcheck="false"
            minlength="3" maxlength="40" pattern="[A-Za-z0-9][A-Za-z0-9_.\-]{2,39}" required>
        </label>
        <label>Fond de carte par défaut
          <select v-model="background">
            <option value="standard">Standard</option>
            <option value="relief">Relief</option>
          </select>
        </label>
        <button :disabled="pending">Enregistrer le profil</button>
      </form>
    </section>

    <section class="card">
      <h2>Mot de passe</h2>
      <form class="account-form" @submit.prevent="changePassword">
        <PasswordField v-model="current" label="Mot de passe actuel" autocomplete="current-password" />
        <PasswordField v-model="password" label="Nouveau mot de passe" autocomplete="new-password" :minimum="15" generate @generated="confirmation = $event" />
        <p class="field-help">Au moins 15 caractères.</p>
        <PasswordField v-model="confirmation" label="Confirmer le mot de passe" autocomplete="new-password" :minimum="15" />
        <button :disabled="pending">Modifier le mot de passe</button>
      </form>
    </section>

    <section v-if="!user.must_change_password" class="card">
      <h2>Sessions</h2>
      <form class="account-form" @submit.prevent="revokeSessions">
        <PasswordField v-model="sessionPassword" label="Mot de passe actuel" autocomplete="current-password" />
        <button class="secondary" :disabled="pending">Révoquer les autres sessions</button>
      </form>
    </section>
  </div>
</template>
