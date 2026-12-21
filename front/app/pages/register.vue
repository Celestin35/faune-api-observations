<script setup lang="ts">
useHead({ title: 'Créer un compte · Observations' })
const api = useApi()
const username = ref('')
const password = ref('')
const confirmation = ref('')
const pending = ref(false)
const error = ref('')
const message = ref('')

async function submit() {
  pending.value = true
  error.value = ''
  try {
    const response = await api<{ message: string }>('/auth/register', {
      method: 'POST',
      body: { username: username.value, password: password.value, password_confirmation: confirmation.value },
    })
    message.value = response.message
    password.value = ''
    confirmation.value = ''
  } catch (failure) {
    error.value = apiError(failure)
  } finally {
    pending.value = false
  }
}
</script>

<template>
  <section class="card auth-card">
    <h1>Créer un compte</h1>
    <p v-if="message" class="success" role="status">{{ message }}</p>
    <form v-else class="account-form" @submit.prevent="submit">
      <label>Nom d’utilisateur
        <input v-model.trim="username" autocomplete="username" autocapitalize="none" spellcheck="false"
          minlength="3" maxlength="40" pattern="[A-Za-z0-9][A-Za-z0-9_.\-]{2,39}" required>
      </label>
      <p class="field-help">De 3 à 40 caractères. Lettres, chiffres, points, tirets et tirets bas.</p>
      <PasswordField v-model="password" label="Mot de passe" autocomplete="new-password" :minimum="15" generate @generated="confirmation = $event" />
      <p class="field-help">Au moins 15 caractères.</p>
      <PasswordField v-model="confirmation" label="Confirmer le mot de passe" autocomplete="new-password" :minimum="15" />
      <button :disabled="pending">{{ pending ? 'Inscription…' : 'Créer le compte' }}</button>
      <p v-if="error" class="error" role="alert">{{ error }}</p>
    </form>
    <p><NuxtLink to="/login">Se connecter</NuxtLink></p>
  </section>
</template>
