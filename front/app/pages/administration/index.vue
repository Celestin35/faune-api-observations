<script setup lang="ts">
const sources = [
  ['faune-france', 'Faune-France'],
  ['gbif', 'GBIF'],
  ['inaturalist', 'iNaturalist'],
  ['obis', 'OBIS'],
  ['ign', 'IGN'],
  ['geo-api', 'API Géo'],
] as const

type Source = typeof sources[number][0]

interface Probe {
  available: boolean
  ip: string | null
  country: string | null
  error: string | null
  checked_at: string
}

interface Settings {
  sources: Record<Source, boolean>
  probe: Probe | null
}

const api = useApi()
const inputToken = ref('')
const adminToken = ref('')
const settings = ref<Settings>()
const draft = ref<Settings['sources']>()
const pending = ref<'connect' | 'save' | 'test'>()
const error = ref('')
const notice = ref('')
const countryNames = new Intl.DisplayNames(['fr'], { type: 'region' })
const dateFormat = new Intl.DateTimeFormat('fr-FR', { dateStyle: 'medium', timeStyle: 'short' })
const changes = computed(() => Object.fromEntries(
  sources.filter(([id]) => draft.value?.[id] !== settings.value?.sources[id])
    .map(([id]) => [id, draft.value?.[id]]),
))
const dirty = computed(() => Object.keys(changes.value).length > 0)

const authorization = () => ({ Authorization: `Bearer ${adminToken.value}` })

function lock() {
  adminToken.value = ''
  inputToken.value = ''
  settings.value = undefined
  draft.value = undefined
  notice.value = ''
  error.value = ''
}

async function perform(action: NonNullable<typeof pending.value>, callback: () => Promise<void>) {
  pending.value = action
  error.value = ''
  notice.value = ''
  try {
    await callback()
  } catch (failure) {
    const response = failure as { statusCode?: number, data?: { message?: string } } | undefined
    if (response?.statusCode === 401) lock()
    error.value = response?.data?.message || 'Laravel est inaccessible. Réessayez dans un instant.'
  } finally {
    pending.value = undefined
  }
}

function connect() {
  return perform('connect', async () => {
    adminToken.value = inputToken.value.trim()
    inputToken.value = ''
    settings.value = await api<Settings>('/admin/vpn', { headers: authorization() })
    draft.value = { ...settings.value.sources }
  })
}

function save() {
  return perform('save', async () => {
    settings.value = await api<Settings>('/admin/vpn', {
      method: 'PATCH',
      headers: authorization(),
      body: { sources: changes.value },
    })
    draft.value = { ...settings.value.sources }
    notice.value = 'Routage enregistré.'
  })
}

function testConnection() {
  return perform('test', async () => {
    const result = await api<{ probe: Probe }>('/admin/vpn/test', {
      method: 'POST',
      headers: authorization(),
    })
    if (settings.value) settings.value.probe = result.probe
  })
}
</script>

<template>
  <div class="admin-vpn">
    <div class="page-heading">
      <h1>Administration</h1>
      <button v-if="settings" type="button" class="secondary" :disabled="!!pending" @click="lock">
        Verrouiller
      </button>
    </div>

    <section class="card vpn-section" aria-labelledby="vpn-heading">
      <h2 id="vpn-heading">Réseau et VPN</h2>

      <form v-if="!settings" class="admin-access" @submit.prevent="connect">
        <label>
          Jeton administrateur
          <input v-model="inputToken" type="password" autocomplete="off" required :disabled="!!pending">
        </label>
        <div class="actions">
          <button :disabled="!!pending">{{ pending === 'connect' ? 'Vérification…' : 'Ouvrir les paramètres' }}</button>
        </div>
      </form>

      <template v-else>
        <div class="vpn-connection">
          <h3>Connexion VPN</h3>
          <dl class="vpn-details">
            <div>
              <dt>Proxy</dt>
              <dd
                :class="settings.probe ? (settings.probe.available ? 'status-completed' : 'status-failed') : 'muted'"
                aria-live="polite"
              >
                {{ settings.probe ? (settings.probe.available ? 'Disponible' : 'Indisponible') : 'Non vérifié' }}
              </dd>
            </div>
            <div>
              <dt>IP publique de sortie</dt>
              <dd>{{ settings.probe?.ip || '—' }}</dd>
            </div>
            <div>
              <dt>Pays de sortie</dt>
              <dd>{{ settings.probe?.country ? countryNames.of(settings.probe.country) : '—' }}</dd>
            </div>
            <div>
              <dt>Dernière vérification</dt>
              <dd>
                <time v-if="settings.probe" :datetime="settings.probe.checked_at">{{ dateFormat.format(new Date(settings.probe.checked_at)) }}</time>
                <span v-else>Jamais</span>
              </dd>
            </div>
          </dl>
          <p v-if="settings.probe?.error" class="error" role="alert">{{ settings.probe.error }}</p>
          <button type="button" class="secondary" :disabled="!!pending" @click="testConnection">
            {{ pending === 'test' ? 'Test en cours…' : 'Tester la connexion' }}
          </button>
        </div>

        <form v-if="draft" @submit.prevent="save">
          <fieldset class="form-section" :disabled="!!pending">
            <legend>Sources passant par le VPN</legend>
            <div class="inline-checks vpn-sources">
              <label v-for="[id, label] in sources" :key="id">
                <input v-model="draft[id]" type="checkbox">
                {{ label }}
              </label>
            </div>
            <p class="field-help">Les modifications s’appliquent aux prochaines requêtes et tâches. Une source activée échoue si le VPN est indisponible.</p>
          </fieldset>
          <div class="actions">
            <button :disabled="!!pending || !dirty">{{ pending === 'save' ? 'Enregistrement…' : 'Enregistrer' }}</button>
            <button v-if="dirty" type="button" class="secondary" :disabled="!!pending" @click="draft = { ...settings.sources }">
              Annuler
            </button>
          </div>
        </form>
      </template>

      <p v-if="error" class="error" role="alert">{{ error }}</p>
      <p v-if="notice" class="success" role="status">{{ notice }}</p>
    </section>
  </div>
</template>

<style scoped>
.admin-vpn { max-width: 860px; }
.admin-vpn > .page-heading { margin-bottom: 1rem; }
.admin-vpn h1 { margin-bottom: 0; }
.vpn-section h2, .vpn-connection h3 { margin-top: 0; }
.admin-access { max-width: 25rem; }
.vpn-connection { margin: 1.5rem 0; }
.vpn-details { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 8rem), 1fr)); gap: .75rem; }
.vpn-details dt { color: #607067; font-size: .85rem; }
.vpn-details dd { margin: .25rem 0 0; font-weight: 650; overflow-wrap: anywhere; }
.vpn-sources { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .5rem; }
.vpn-sources label { min-height: 2.5rem; }
.vpn-sources input { accent-color: #146b51; }
@media (max-width: 600px) {
  .vpn-sources { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
.vpn-section button:disabled { cursor: default; }
</style>
