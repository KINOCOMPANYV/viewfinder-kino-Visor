# Auditoría — experiencia tipo KYTE en main (fase 1)

## Qué se revisó de V2
| PR | Qué traía | En main |
|---|---|---|
| #145 | Menú lateral oscuro | Recreado solo para `/vender` (sin módulos «Pronto») |
| #144 | Productos estilo KYTE | Buscador, filtros y lista. No: interruptor «Catálogo», restaurar respaldo, Drive solo lectura |
| #230, #231, #232 | Vender: tarjetas, 1 toque suma, carrito, vista lista | Reescrito sobre los filtros y datos de main |
| #226, #227, #228 | Editar/filtrar/detalle de pedidos | **No portados**: dependen de las tablas `orders` de V2, que main no tiene |

No se fusionó V2. No hay migraciones.

## Qué se reutiliza de main (sin duplicar)
- Búsqueda y filtros: `catalogWordsSql`, `catalogFilterSql`, `searchFilterOptions`, `stockSql`.
- El carrito **no crea pedidos**: entrega el listado a `/lista-pedido` (PDF, Cotización, Pedidos bodega).
- Ubicación: `location_edit.js` y `POST /pedidos-alistar/api/ubicacion` (Hoja master).

## Seguridad y datos
- `/api/vender`: solo lectura, límite 120/min. El público no recibe la cantidad de stock ni la ubicación.
- `modo=inventario` exige admin (401 en la API).
- Stock: no se escribe en ninguna parte. El carrito no descuenta existencias.
- La edición de ubicación conserva la regla vigente del endpoint (abierto a quien tenga el enlace mientras no exista `PEDIDOS_CLAVE`).

## Pruebas (MariaDB local con datos inventados, fotos simuladas)
- PC 1366 px y celular 390 px: sin scroll horizontal ni errores de JS; filtro en la URL; recarga conserva filtro y posición; el carrito llega a Lista Bodega con el cliente.
- Ubicación: sin Google el campo vuelve a su valor; con respuesta simulada guarda sin recargar la lista.
- `php -l`, `node --check` y pruebas de `tests/` sin fallos (las `*_db_test.php` no se corrieron).
- **Sin probar:** datos reales, Hoja master real, fotos reales, celular físico.

## Límites conocidos
- Al volver se recargan como máximo 10 páginas (480 productos).
- El inicio público (`/`) no cambia; `/vender` se abre desde el botón «Vender».
- El buscador de `/vender` no busca por nombre de archivo de Drive (`/buscar` sí).
- Tras iniciar sesión desde el enlace de inventario se llega a `/admin`; hay que volver a entrar por el menú.

## Fase 2 (propuesta, por aprobar; nada creado)
- `product_locations` (sku, ubicación, cantidad, orden): principal = la de la Hoja master; secundaria y más.
- Traslados: restan en una ubicación y suman en otra en una sola transacción; el total no cambia.
- Conteo físico: borrador → aprobado por admin → escribe STOCK con el mismo camino seguro que Admin → Inventario (respaldo, relectura, historial). Solo SYS y el conteo aprobado escriben stock.
- **Pendiente de decidir:** hoy KYTE también actualiza el stock (decisión 2026-12-16). El pedido nuevo dice «solo SYS y conteo aprobado»: habría que quitar KYTE de Admin → Inventario.
