> **Apagado en v2 desde 2026-12-17** (decisión del dueño): el envío a Shopify Poedagar se hace solo desde el visor main (Admin → 🛍 Shopify; reglas en `docs/SHOPIFY.md` de main). Aquí la pantalla solo muestra el historial.

# Enviar inventario SYS a Shopify Poedagar (solo v2)

Pantalla: **Admin → Configuraciones → Enviar a Shopify** (`/admin/shopify`). Nada se escribe sin vista previa y confirmación.

## Reglas (confirmadas por Kino)
- SKU de Shopify = código. Precio = `sys_price` × 2,8 (`SHOPIFY_PRICE_MULTIPLIER`), sin IVA, sin redondeo.
- Existencias = `sys_stock`; 0 o negativo → 0 (agotado, no se despublica). Shopify no muestra la cantidad.
- Sin dato SYS, sin SKU, código ambiguo o sin control de inventario: no se tocan, solo se listan.

## Variables en Railway (servicio v2) — nunca en el chat
- `SHOPIFY_SHOP` = subdominio `xxxx` de `xxxx.myshopify.com`.
- `SHOPIFY_CLIENT_ID` y `SHOPIFY_CLIENT_SECRET` (app del Dev Dashboard) **o** `SHOPIFY_ACCESS_TOKEN` (token `shpat_…` de una app personalizada ya existente).
- Opcional: `SHOPIFY_LOCATION_ID` (si la tienda tiene más de una ubicación activa), `SHOPIFY_PRICE_MULTIPLIER`.

## Crear la clave (Dev Dashboard, misma organización de la tienda)
1. dev.shopify.com/dashboard → **Apps → Create app** (nombre: «KINO inventario»).
2. En la versión de la app, permisos (scopes): `read_products`, `write_products`, `read_inventory`, `write_inventory`, `read_locations`. Publicar la versión.
3. **Install app** en la tienda Poedagar Colombia Oficial. Si dice «shop_not_permitted», la tienda no está en la misma organización: usar una app personalizada de la tienda (Admin → Configuración → Apps → Desarrollar apps) y su `SHOPIFY_ACCESS_TOKEN`.
4. App → **Settings**: copiar Client ID y Client secret → pegarlos en Railway (v2) → redeploy.

## Flujo
Vista previa (solo lee) → revisar conteos y listas → casilla de confirmación + «Confirmar y enviar». La vista previa caduca a las 6 h o si entra una carga SYS nueva. Cada envío guarda valores anteriores (tabla `shopify_pushes`, migración 048).
