import type { MapBackground } from '~/utils/map-backgrounds'

export interface AccountProfile {
  id: number
  username: string
  role: 'user' | 'admin'
  must_change_password: boolean
  map_background: MapBackground
}

export function useAuth() {
  const api = useApi()
  const user = useState<AccountProfile | null>('account-user', () => null)
  const checked = useState('account-checked', () => false)

  async function refresh() {
    user.value = (await api<{ user: AccountProfile | null }>('/auth/session')).user
    checked.value = true
  }

  async function login(username: string, password: string, remember: boolean) {
    user.value = (await api<{ user: AccountProfile }>('/auth/login', {
      method: 'POST', body: { username, password, remember },
    })).user
    clearNuxtData()
    await navigateTo(user.value.must_change_password ? '/compte' : '/dashboard', { replace: true })
  }

  async function logout() {
    await api('/auth/logout', { method: 'POST' })
    user.value = null
    clearNuxtData()
    await navigateTo('/login', { replace: true })
  }

  return { user, checked, refresh, login, logout }
}
