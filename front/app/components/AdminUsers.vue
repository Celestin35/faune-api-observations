<script setup lang="ts">
interface AdminUser {
  id: number
  username: string
  role: 'user' | 'admin'
  is_active: boolean
  approved_at: string | null
  must_change_password: boolean
}

interface UserPage {
  data: AdminUser[]
  current_page: number
  last_page: number
}

const api = useApi()
const page = ref<UserPage>()
const username = ref('')
const pending = ref(false)
const error = ref('')
const notice = ref('')
const temporary = ref<{ username: string, password: string }>()
const deleting = ref<AdminUser>()

async function load(number = 1) {
  page.value = await api<UserPage>('/admin/users', { query: { page: number } })
  if (page.value.current_page > page.value.last_page) {
    page.value = await api<UserPage>('/admin/users', { query: { page: page.value.last_page } })
  }
}

async function run(action: () => Promise<void>, success = '') {
  pending.value = true
  error.value = ''
  notice.value = ''
  try {
    await action()
    notice.value = success
  } catch (failure) {
    error.value = apiError(failure)
  } finally {
    pending.value = false
  }
}

function create() {
  return run(async () => {
    const data = await api<{ temporary_password: string }>('/admin/users', {
      method: 'POST', body: { username: username.value },
    })
    temporary.value = { username: username.value.toLowerCase(), password: data.temporary_password }
    username.value = ''
    await load(page.value?.last_page)
  }, 'Compte créé.')
}

function update(account: AdminUser, body: { role?: AdminUser['role'], approve?: true, is_active?: boolean }) {
  return run(async () => {
    await api(`/admin/users/${account.id}`, { method: 'PATCH', body })
    await load(page.value?.current_page)
  }, 'Compte mis à jour.')
}

function resetPassword(account: AdminUser) {
  return run(async () => {
    const data = await api<{ temporary_password: string }>(`/admin/users/${account.id}/password`, { method: 'POST' })
    temporary.value = { username: account.username, password: data.temporary_password }
    await load(page.value?.current_page)
  }, 'Mot de passe réinitialisé. Les sessions ont été révoquées.')
}

function revoke(account: AdminUser) {
  return run(async () => {
    await api(`/admin/users/${account.id}/sessions`, { method: 'DELETE' })
  }, 'Sessions révoquées.')
}

function remove(account: AdminUser) {
  return run(async () => {
    await api(`/admin/users/${account.id}`, { method: 'DELETE', body: { confirmed: true } })
    deleting.value = undefined
    await load(page.value?.current_page)
  }, 'Compte supprimé.')
}

onMounted(() => run(() => load()))
</script>

<template>
  <section class="card admin-users" aria-labelledby="users-heading">
    <h2 id="users-heading">Utilisateurs</h2>
    <form class="form-grid" @submit.prevent="create">
      <label>Nom du nouveau compte
        <input v-model.trim="username" autocomplete="off" autocapitalize="none" spellcheck="false"
          minlength="3" maxlength="40" pattern="[A-Za-z0-9][A-Za-z0-9_.\-]{2,39}" required>
      </label>
      <button :disabled="pending">Créer avec un mot de passe temporaire</button>
    </form>

    <div v-if="temporary" class="temporary-password" role="status">
      <strong>Mot de passe temporaire pour {{ temporary.username }}</strong>
      <code>{{ temporary.password }}</code>
      <p>Transmettez-le au titulaire du compte. Il devra le modifier à sa première connexion.</p>
      <button type="button" class="secondary" @click="temporary = undefined">Masquer le mot de passe</button>
    </div>

    <p v-if="error" class="error" role="alert">{{ error }}</p>
    <p v-if="notice" class="success" role="status">{{ notice }}</p>
    <p v-if="!page && pending">Chargement…</p>
    <button v-else-if="!page" type="button" class="secondary" @click="run(() => load())">Recharger les comptes</button>

    <ul v-if="page" class="account-list">
      <li v-for="account in page.data" :key="account.id">
        <div class="account-summary">
          <strong>{{ account.username }}</strong>
          <span class="muted">{{ account.role === 'admin' ? 'Administrateur' : 'Utilisateur' }}
            · {{ !account.is_active ? 'Désactivé' : account.approved_at ? 'Actif' : 'En attente d’approbation' }}
            <template v-if="account.must_change_password"> · Mot de passe temporaire</template>
          </span>
        </div>
        <div class="actions">
          <button v-if="!account.approved_at" :disabled="pending" @click="update(account, { approve: true })">Approuver</button>
          <button class="secondary" :disabled="pending" @click="update(account, { is_active: !account.is_active })">
            {{ account.is_active ? 'Désactiver' : 'Activer' }}
          </button>
          <button class="secondary" :disabled="pending" @click="update(account, { role: account.role === 'admin' ? 'user' : 'admin' })">
            {{ account.role === 'admin' ? 'Retirer le rôle administrateur' : 'Donner le rôle administrateur' }}
          </button>
          <button class="secondary" :disabled="pending" @click="resetPassword(account)">Réinitialiser le mot de passe</button>
          <button class="secondary" :disabled="pending" @click="revoke(account)">Révoquer les sessions</button>
          <button class="danger" :disabled="pending" @click="deleting = account">Supprimer</button>
        </div>
        <div v-if="deleting?.id === account.id" class="temporary-password" role="group" :aria-label="`Confirmer la suppression de ${account.username}`">
          <p>Supprimer définitivement {{ account.username }} et ses données personnelles ?</p>
          <div class="actions">
            <button class="danger" :disabled="pending" @click="remove(account)">Confirmer la suppression</button>
            <button class="secondary" :disabled="pending" @click="deleting = undefined">Annuler</button>
          </div>
        </div>
      </li>
    </ul>

    <div v-if="page && page.last_page > 1" class="actions">
      <button class="secondary" :disabled="pending || page.current_page === 1" @click="run(() => load(page!.current_page - 1))">Précédent</button>
      <button class="secondary" :disabled="pending || page.current_page === page.last_page" @click="run(() => load(page!.current_page + 1))">Suivant</button>
    </div>
  </section>
</template>

<style scoped>
.admin-users h2 { margin-top: 0; }
.account-list { padding: 0; list-style: none; }
.account-list > li { padding: 1rem 0; border-top: 1px solid #dde3dc; }
.account-summary { display: flex; flex-wrap: wrap; align-items: baseline; gap: .35rem .7rem; }
.account-list .actions { margin-top: .65rem; }
.temporary-password { margin-top: 1rem; padding: 1rem; background: #edf6f1; border-radius: 7px; }
.temporary-password code { display: block; margin-top: .5rem; overflow-wrap: anywhere; user-select: all; }
</style>
