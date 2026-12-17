# Visor → Shopify Poedagar (producción, desde 2026-12-17)

Pantalla: **Admin → Configuraciones → Enviar a Shopify** (`/admin/shopify`, menú 🛍 Shopify). Nada se escribe sin vista previa y confirmación.

Decisión del dueño 2026-12-17: **todo pasa por el visor**. El visor es la única puerta de la Hoja master (archivos SYS en 📦 Inventario y KYTE en 💲 Precios) y la única salida a Shopify; TablasK queda apagado.

## Reglas (confirmadas por Kino)
- SKU de Shopify = código. Precio = precio mayorista (`sys_price`; si falta, PRICE de la Hoja master) × 2,8 (`SHOPIFY_PRICE_MULTIPLIER`), sin IVA, sin redondeo.
- Existencias = las del visor (última carga SYS o KYTE; si no hay, STOCK de la Hoja master) menos `SHOPIFY_STOCK_RESERVE` (0 por defecto; Poedagar usaba 3 en TablasK); 0 o negativo → 0 (agotado, no se despublica). Shopify no muestra la cantidad.
- Sin dato en el visor, sin SKU, código ambiguo o sin control de inventario: no se tocan, solo se listan.

## Variables en Railway (servicio de producción (las mismas que tenía el servicio v2)) — nunca en el chat
- `SHOPIFY_SHOP` = subdominio `xxxx` de `xxxx.myshopify.com`.
- `SHOPIFY_CLIENT_ID` y `SHOPIFY_CLIENT_SECRET` (app del Dev Dashboard) **o** `SHOPIFY_ACCESS_TOKEN` (token `shpat_…` de una app personalizada ya existente).
- Opcional: `SHOPIFY_LOCATION_ID` (si la tienda tiene más de una ubicación activa), `SHOPIFY_PRICE_MULTIPLIER`.

## Crear la clave (Dev Dashboard, misma organización de la tienda)
1. dev.shopify.com/dashboard → **Apps → Create app** (nombre: «KINO inventario»).
2. En la versión de la app, permisos (scopes): `read_products`, `write_products`, `read_inventory`, `write_inventory`, `read_locations`. Publicar la versión.
3. **Install app** en la tienda Poedagar Colombia Oficial. Si dice «shop_not_permitted», la tienda no está en la misma organización: usar una app personalizada de la tienda (Admin → Configuración → Apps → Desarrollar apps) y su `SHOPIFY_ACCESS_TOKEN`.
4. App → **Settings**: copiar Client ID y Client secret → pegarlos en Railway (v2) → redeploy.

## Flujo
Vista previa (solo lee) → revisar conteos y listas → casilla de confirmación + «Confirmar y enviar». La vista previa caduca a las 6 h o si se genera otra más nueva. Cada envío guarda valores anteriores (tabla `shopify_pushes`, migración 042).
