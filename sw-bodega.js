/**
 * Service worker de Pedido de bodega (Etapa 4, 2026-12-09): deja abrir /pedido-bodega sin señal.
 * Solo guarda (en el celular) la página del pedido, los archivos /assets/ y las fotos /enviar-catalogo/foto/.
 * NO toca POST ni la API de pedidos (el avance sin señal lo guarda warehouse_order.js en localStorage).
 * Con señal siempre pide primero a internet; la copia solo se usa si no hay conexión.
 */
const CACHE = 'kino-bodega-v1';
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil((async () => {
    for (const k of await caches.keys()) if (k.startsWith('kino-bodega-') && k !== CACHE) await caches.delete(k);
    await self.clients.claim();
})()));
self.addEventListener('fetch', (e) => {
    const r = e.request;
    if (r.method !== 'GET') return;
    const u = new URL(r.url);
    if (u.origin !== location.origin) return;
    const photo = u.pathname.startsWith('/enviar-catalogo/foto/');
    if (!(photo || u.pathname === '/pedido-bodega' || u.pathname.startsWith('/assets/'))) return;
    e.respondWith((async () => {
        const c = await caches.open(CACHE);
        if (photo) { // la foto de un código no cambia: primero la copia
            const hit = await c.match(r, { ignoreVary: true });
            if (hit) return hit;
            const res = await fetch(r);
            if (res.ok) c.put(r, res.clone());
            return res;
        }
        try { // página y archivos: primero internet; la copia solo si no hay señal
            const res = await fetch(r);
            if (res.ok) c.put(r, res.clone());
            return res;
        } catch (err) {
            const hit = await c.match(r, { ignoreVary: true });
            if (hit) return hit;
            throw err;
        }
    })());
});
