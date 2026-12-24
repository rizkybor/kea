/**
 * Proxy same-origin ke Laravel (di produksi Nginx meneruskan /api dan /sanctum langsung ke PHP-FPM;
 * route ini tetap dipakai oleh SSR dan dev server). Lihat server/utils/proxyToApi.ts.
 */
export default defineEventHandler(event => proxyToApi(event))
