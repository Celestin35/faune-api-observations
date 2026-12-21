export default defineNuxtRouteMiddleware(async (to) => {
  const { user, checked, refresh } = useAuth()
  const nuxt = useNuxtApp()
  if (!checked.value || !nuxt.isHydrating) await refresh()

  const publicPage = to.path === '/login' || to.path === '/register'
  if (!user.value) {
    if (!publicPage) return navigateTo('/login', { replace: true })
    return
  }
  if (user.value.must_change_password && to.path !== '/compte') {
    return navigateTo('/compte', { replace: true })
  }
  if (publicPage) return navigateTo('/dashboard', { replace: true })
  if (to.path.startsWith('/administration') && user.value.role !== 'admin') {
    return navigateTo('/dashboard', { replace: true })
  }
})
