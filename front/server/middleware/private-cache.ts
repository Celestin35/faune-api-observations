export default defineEventHandler((event) => {
  if (!event.path.startsWith('/_nuxt/')) {
    setResponseHeader(event, 'Cache-Control', 'private, no-store')
  }
})
