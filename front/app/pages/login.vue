<script setup lang="ts">
useHead({ title: 'Connexion · Observations' })
const { login } = useAuth()
const username = ref('')
const password = ref('')
const remember = ref(false)
const pending = ref(false)
const error = ref('')

async function submit() {
  pending.value = true
  error.value = ''
  try {
    await login(username.value, password.value, remember.value)
  } catch (failure) {
    error.value = apiError(failure)
  } finally {
    pending.value = false
  }
}
</script>

<template>
  <section class="card auth-card">
    <h1>Connexion</h1>
    <form class="account-form" @submit.prevent="submit">
      <label>Nom d’utilisateur
        <input v-model.trim="username" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="40" required>
      </label>
      <PasswordField v-model="password" label="Mot de passe" autocomplete="current-password" />
      <div class="inline-checks"><label><input v-model="remember" type="checkbox"> Rester connecté</label></div>
      <button :disabled="pending">{{ pending ? 'Connexion…' : 'Se connecter' }}</button>
      <p v-if="error" class="error" role="alert">{{ error }}</p>
    </form>
    <p><NuxtLink to="/register">Créer un compte</NuxtLink></p>
  </section>
</template>
