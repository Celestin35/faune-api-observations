function xsrfToken() {
  const cookie = document.cookie.split('; ').find(part => part.startsWith('XSRF-TOKEN='))
  return cookie ? decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) : ''
}

export function useApi() {
  const fetchApi = useRequestFetch()
  const responseCookies = useResponseHeader('set-cookie')
  const nuxtApp = useNuxtApp()

  return async <T>(path: string, options: Parameters<typeof $fetch<T>>[1] = {}) => {
    const headers = new Headers(options.headers)
    const method = options.method?.toUpperCase() ?? 'GET'
    const mutates = !['GET', 'HEAD', 'OPTIONS'].includes(method)
    if (import.meta.client && mutates) {
      if (!xsrfToken()) await fetchApi('/api/auth/session')
      headers.set('X-XSRF-TOKEN', xsrfToken())
    }

    const request = () => fetchApi<T>(`/api${path}`, {
      ...options,
      headers,
      onResponse: import.meta.server && path === '/auth/session'
        ? ({ response }) => {
            const existing = responseCookies.value
            const cookies = Array.isArray(existing) ? existing : existing ? [String(existing)] : []
            responseCookies.value = [...cookies, ...response.headers.getSetCookie()]
          }
        : options.onResponse,
    })

    try {
      return await request().catch(async (failure) => {
        if (!import.meta.client || !mutates || failure.statusCode !== 419) throw failure
        await fetchApi('/api/auth/session')
        headers.set('X-XSRF-TOKEN', xsrfToken())
        return request()
      })
    } catch (failure) {
      const status = (failure as { statusCode?: number }).statusCode
      if (import.meta.client && status === 401 && path !== '/auth/login') {
        await nuxtApp.runWithContext(() => navigateTo('/login', { replace: true }))
      }
      throw failure
    }
  }
}
