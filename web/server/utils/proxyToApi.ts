import type { H3Event } from 'h3'

/**
 * Proxy same-origin ke Laravel supaya cookie sesi Sanctum + CSRF bekerja seperti di produksi.
 *
 * - `Accept` diteruskan apa adanya: proxyRequest h3 membuangnya, dan tanpa `application/json`
 *   Laravel menganggap request bukan API (tamu jadi 500, bukan 401).
 * - IP pemanggil ditambahkan ke X-Forwarded-For seperti proxy pada umumnya, supaya rate limit
 *   Laravel dihitung per klien, bukan per server Nuxt. Laravel hanya mempercayai header ini
 *   dari proxy di `app.trusted_proxies`.
 */
export function proxyToApi(event: H3Event) {
  const { apiOrigin } = useRuntimeConfig(event)
  const forwardedFor = [getRequestHeader(event, 'x-forwarded-for'), event.node.req.socket?.remoteAddress]
    .filter(Boolean)
    .join(', ')

  return proxyRequest(event, apiOrigin + event.path, {
    headers: {
      accept: getRequestHeader(event, 'accept') ?? 'application/json',
      ...(forwardedFor ? { 'x-forwarded-for': forwardedFor } : {}),
    },
  })
}
