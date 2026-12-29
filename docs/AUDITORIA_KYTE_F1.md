# Auditoría — plan unificado, fase 1 (tipo KYTE, demostración)

Plan: `docs/PLAN_KINO_UNIFICADO.md` v1.1 (§2 y §7). No fusiona V2, sin migraciones, sin escrituras reales.

## Encender y revertir (Railway, servicio de main)
| Variable | Efecto |
|---|---|
| (ninguna) | Todo apagado: `/vender` y `/api/vender` dan 404 y no aparece el botón. Fusionar no cambia nada visible |
| `KINO_KYTE=1` | Vender, Productos, Pedidos y Clientes |
| `KINO_KYTE_INVENTARIO=1` (además) | Modo Inventario (solo admin) |

Revertir = quitar la variable. No hay datos del servidor que deshacer.

## Qué es demostración
Carrito, pedidos, clientes y ubicaciones editadas viven en `localStorage` (`kinoDemo*`) de cada navegador. No llegan a bodega,
Hoja master ni stock. No se comparten entre equipos. `/api/vender` solo lee.

## Reutilización de V2
| PR | En main |
|---|---|
| #145 menú lateral | Recreado para `/vender`, más barra inferior en celular |
| #144 Productos, #230–#232 Vender | Reescritos sobre la búsqueda y filtros de main |
| #226–#228 pedidos | Solo el recorrido (resumen, confirmar, reabrir carrito). El código depende de las tablas `orders` de V2: fase 3 |

De main: `catalogWordsSql`, `catalogFilterSql`, `searchFilterOptions`, `stockSql`, ficha `/producto/{sku}`, tema claro/oscuro.

## Correcciones tras la revisión de Codex
- Producto sin precio: se puede poner en el carrito, el total sale como «parcial» con los códigos, y no deja confirmar hasta quitarlo.
- Error al guardar en el navegador: el cambio no se aplica y se avisa; si falla guardar el pedido, el carrito queda intacto.

## Seguridad
- Desde 2026-12-29 `/vender` y `/api/vender` piden usuario (antes la demostración era pública). Inventario exige permiso; límite 120/min.
- Descuento máximo 10 % sin sesión admin (regla de V2). Es un control de pantalla: la fase 3 debe validarlo en el servidor.

## Prueba de aceptación (MariaDB local, datos inventados, Chromium 1366 px y 390 px)
Buscar 312 → agregar 312-2 y 312-3 → 3 unidades de 312-2 → cliente → Productos → Vender: **2 variantes, 4 unidades**, búsqueda y
cliente conservados. Además: confirmar una vez, editar sin duplicar, B-07 encuentra 312-2 una vez, estante repetido rechazado,
tocar foto en Inventario solo amplía, sin escrituras al servidor ni cambios en la base. Con teclado: probado sumar con Enter (no el
recorrido completo). La prueba usa campos y botones estándar.

**Pasos hasta el resumen en computador:** 1 búsqueda, 2 toques de foto, 1 cantidad, 1 cliente, 1 «Revisar», 1 «Confirmar».

## No hecho o sin probar
- Comparación de pasos y tiempo contra V2 en marcha.
- Datos, fotos y celular reales.
- Las ubicaciones extra de prueba se filtran con un máximo de 200 códigos.
- «Sin ubicación» mira la ubicación de la Hoja master, no la editada en la demostración.
- Al volver se recargan como máximo 10 páginas (480 productos).
