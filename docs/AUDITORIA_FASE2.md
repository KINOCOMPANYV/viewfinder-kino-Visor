# Auditoría · Plan de unificación, fase 2: Shopify en main (22 dic 2026)

Hecha por Claude, base `main` (0f07b02). **Sin fusionar. No se llamó a Shopify, a Google ni a producción: nada real cambió.**

## Cambios
| Archivo | Qué |
|---|---|
| `src/services/ShopifyApi.php` | Llamadas a Shopify (ubicación, variantes, existencias, precios). El token no se guarda en disco |
| `src/services/ShopifySync.php` | Plan, vista previa, envío, comprobación, reversión |
| `src/services/InventoryLoad.php` | `sheetMap()` devuelve además PRICE (no cambia las cargas) |
| `migrations/044_shopify_sends.sql` | Historial |
| `src/controllers/admin_shopify.php`, `templates/admin/shopify.php`, `index.php`, menú | Admin → 🛍 Shopify |
| `tests/shopify_plan_test.php`, `tests/shopify_send_db_test.php` | Pruebas |

## Qué se tomó de #251 y #252
- #251 (base): lee la Hoja master, reserva 3, ×2,8, vista previa, comprobación `changeFromQuantity`, lotes e idempotencia.
- #252: solo la regla «vale la vista previa más nueva». Se descarta leer existencias de MySQL/SYS y la escritura de stock KYTE (ya la hace la carga de la fase 1).
- Nuevo: reutiliza `InventoryLoad`/`SheetWriter` para leer la hoja; relee hoja antes y Shopify después; comprobar y revertir; piloto; `SHOPIFY_ENVIO`; SKU duplicado en Shopify no se publica; precios opcionales.
- #251 y #252 quedan reemplazados: cerrarlos al aprobar este.

## Pruebas (MariaDB local, Hoja master y Shopify simulados)
| Prueba | Resultado |
|---|---|
| `shopify_plan_test.php`: reserva, vacío/fórmula/ilegible ≠ 0, repetidos, precio, piloto | pasa |
| `shopify_send_db_test.php`: vista previa sin escrituras, envío y relectura, sin doble envío, reversión, venta intermedia, caída, respuesta perdida, hoja cambiada, carga sin confirmar, envío apagado | pasa |
| `inventory_load_test`, `inventory_load_db_test`, `sku_match_test` | pasan |
| Pantalla renderizada con datos de prueba | sin errores PHP |

## Sin probar
- Shopify real y Google real: falta el piloto (plan: pocas variantes, releer y comparar) en la tienda, con OK del dueño.
- El esquema GraphQL se tomó de #251/#252 y de las escrituras manuales de diciembre; no se ejecutó desde este código.

## Límites
- Sheets no bloquea ediciones a mano: queda el instante entre releer la hoja y enviar.
- Los precios no tienen comprobación atómica en Shopify: la reversión lee y luego escribe.
- Un lote de existencias rechazado no se reintenta solo.

## Puesta en marcha
Variables en `docs/SHOPIFY.md`. Vista previa sin `SHOPIFY_ENVIO`; luego `SHOPIFY_ENVIO=1` y piloto. Apagar TABLASK y V2 (fase 3) solo después.

## Reversión
- Un envío: botón «Revertir» del historial.
- La función: quitar `SHOPIFY_ENVIO` (apaga escrituras al instante) o `git revert -m 1 <merge>`. La tabla `shopify_sends` puede quedarse.

## Auditoría de Codex sobre `c036672`: 5 hallazgos corregidos (22 dic)
| # | Hallazgo | Corrección en `ShopifySync.php` | Prueba de regresión (`shopify_send_db_test.php`) |
|---|---|---|---|
| 1 | Envío interrumpido podía salir como exitoso | Todo lo que va a enviarse queda «pendiente» antes de empezar; con pendientes nunca es «Enviado» | Caída de red y luego «Comprobar» |
| 2 | Sin revalidar identidad | Antes de enviar relee variantes: SKU, variante, producto, inventario, ambigüedad y ubicación | SKU cambiado, SKU duplicado, ubicación cambiada |
| 3 | Reversión antigua pisaba envíos posteriores | No revierte lo que un envío posterior escribió o pudo escribir, ni lo que alguna vez se vio con otro valor | Tres envíos; venta y regreso al mismo valor |
| 4 | El piloto escondía ambigüedades | Cruza el catálogo completo y filtra después | `A-1` y `A1` con piloto `A-1` |
| 5 | Precio no se releía | Si el precio de Shopify cambió desde la vista previa, se omite con su motivo | Precio cambiado |

Las 8 comprobaciones nuevas fallan con el código de `c036672` y pasan ahora (27 de 27). Todo simulado: no se escribió en Shopify.
Fuera de `ShopifySync.php` solo cambió el texto en pantalla (estado «sin procesar» y motivo de cada omitido).

**Límites que quedan:** un precio cambiado mientras el envío ya está en curso no se detecta, y un movimiento que nadie llegó a leer (cambia y vuelve entre dos lecturas) tampoco.
