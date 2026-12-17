# Hoja master → Shopify Poedagar (solo v2, único camino)

Pantalla: **Admin → Configuraciones → Enviar a Shopify** (`/admin/shopify`). Nada se escribe sin vista previa y confirmación.

Decisión del dueño 2026-12-17: **todo unificado en el visor**. Este botón es el ÚNICO camino que escribe existencias y precios en la web Poedagar.
TablasK deja de escribir (su carga de las 7 a. m. se apaga). Flujo: subir SYS en 📦 Inventario (escribe la Hoja master) → aquí vista previa → aprobar.

## Reglas (confirmadas por Kino)
- **Fuente de verdad = Hoja master** (pestaña de `GOOGLE_SHEET_ID`/`GOOGLE_SHEET_GID`), leída en vivo al generar la vista previa. Nunca se escribe en la hoja desde aquí.
- SKU de Shopify = código. Precio = PRICE (precio SYS) × 2,8 (`SHOPIFY_PRICE_MULTIPLIER`), sin IVA, sin redondeo. PRICE vacío o 0 = no se toca el precio.
- Stock web por variante = máx(STOCK − 3, 0) (`SHOPIFY_STOCK_RESERVE`, por defecto 3). Solo la web Poedagar; Shopi-Kino y la Hoja master no cambian.
- Una variante en 0 sale agotada en Shopify y el modelo sigue a la venta. Modelo agotado solo si todas sus variantes tienen STOCK y quedan en 0 (la vista previa los lista).
- STOCK vacío (o SKU repetido en la hoja con datos distintos) = **pendiente de revisión**: no se escribe nada en esa variante.
- Variante con «Seguir vendiendo sin stock» activo se lista aparte (no se vería agotada).
- En Shopify y no en la hoja, sin SKU, código ambiguo o sin control de inventario: no se tocan, solo se listan.
- Prueba de aceptación (`php tests/shopify_plan_test.php`): P680-1 con 1 → 0 (agotado); P680-7 con 4 → 1; P680 sigue a la venta.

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
Vista previa (solo lee) → revisar conteos y listas → casilla de confirmación + «Confirmar y enviar». La vista previa caduca a la hora (la hoja puede cambiar). Cada envío guarda valores anteriores (tabla `shopify_pushes`, migración 048).
