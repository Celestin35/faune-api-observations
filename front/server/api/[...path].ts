import { isIP } from 'node:net'

export default defineEventHandler((event) => {
  const config = useRuntimeConfig(event)
  const segments = (event.context.params?.path ?? '').split('/')

  if (segments.some(segment => !/^[a-zA-Z0-9_-]+$/.test(segment)) || segments[0] === 'bot') {
    throw createError({ statusCode: 404 })
  }

  const target = `${config.apiBase.replace(/\/$/, '')}/${segments.join('/')}${getRequestURL(event).search}`
  const proxyAddress = config.trustProxy === true
    ? getRequestHeader(event, 'x-forwarded-for')?.split(',').at(-1)?.trim()
    : undefined
  const address = proxyAddress && isIP(proxyAddress) ? proxyAddress : getRequestIP(event)

  return proxyRequest(event, target, {
    streamRequest: true,
    fetch: (input, init) => {
      const incoming = new Headers(init?.headers)
      const headers = new Headers({ accept: 'application/json' })
      for (const name of ['cookie', 'content-type', 'user-agent', 'x-xsrf-token', 'x-csrf-token']) {
        const value = incoming.get(name)
        if (value) headers.set(name, value)
      }
      if (segments.join('/') === 'biodiversity/faune-france/occurrences') {
        for (const name of ['authorization', 'x-faune-france-token']) {
          const value = incoming.get(name)
          if (value) headers.set(name, value)
        }
      }
      if (address) headers.set('x-forwarded-for', address)

      return fetch(input, { ...init, headers, redirect: 'manual' })
    },
  })
})
