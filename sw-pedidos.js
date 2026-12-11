/**
 * Service worker del pedido v2 (/pedidos/{id}): deja abrir el alistamiento sin señal.
 * Guarda en el celular solo la página del pedido, los archivos /assets/ y las fotos de los productos.
 * NO toca POST ni la API (el avance sin señal lo guarda v2_alistar.js en localStorage).
 * Con señal la página y los archivos se piden primero a internet; la copia solo se usa sin conexión.
 * Al cerrar sesión la página de entrada borra esta copia (templates/admin/login.php).
 */
const CACHE = 'kino-pedidos-v1', MAX_FOTOS = 400;
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil((async () => {
    for (const k of await caches.keys()) if (k.startsWith('kino-pedidos-') && k !== CACHE) await caches.delete(k);
    await self.clients.claim();
})()));
async function trim(c) { // no dejar crecer las fotos sin límite
    const keys = (await c.keys()).filter((k) => !k.url.startsWith(self.location.origin));
    for (let i = 0; i < keys.length - MAX_FOTOS; i++) await c.delete(keys[i]);
}
self.addEventListener('fetch', (e) => {
    const r = e.request;
    if (r.method !== 'GET') return;
    const u = new URL(r.url);
    const foto = r.destination === 'image' && u.hostname === 'lh3.googleusercontent.com';
    const page = u.origin === location.origin && /^\/pedidos\/\d+$/.test(u.pathname);
    const asset = u.origin === location.origin && u.pathname.startsWith('/assets/');
    if (!(foto || page || asset)) return;
    e.respondWith((async () => {
        const c = await caches.open(CACHE);
        if (foto) { // la foto de un código no cambia: primero la copia
            const hit = await c.match(r.url, { ignoreVary: true });
            if (hit) return hit;
            const res = await fetch(r);
            if (res.ok || res.type === 'opaque') { await c.put(r.url, res.clone()); trim(c); }
            return res;
        }
        try {
            const res = await fetch(r);
            if (res.ok && !res.redirected) c.put(page ? u.origin + u.pathname : r.url, res.clone());
            return res;
        } catch (err) {
            const hit = await c.match(page ? u.origin + u.pathname : r.url, { ignoreVary: true });
            if (hit) return hit;
            throw err;
        }
    })());
});
