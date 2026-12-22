# Auditoría · Plan de unificación, fase 4: Master manda + modo comparación (22 dic 2026)

Hecha por Claude desde `main` (5f789d3, con la fase 3 ya fusionada). **Sin fusionar. No se escribió en MySQL, Hoja master, Shopify, Google Fotos ni precios de producción.**
Reemplaza al PR #273 (desactualizado: su migración 057 y `MasterStock.php` ya no hacen falta).

## Qué se recuperó de #273 y qué no
| #273 | En `main` |
|---|---|
| Master única fuente, STOCK vacío = NULL | Ya estaba (fase 1: `stockSql()`, `MasterSheet::stockValue`, migración 043) |
| Publicar en el visor lo confirmado por la hoja | Ya estaba (`InventoryLoad`: escribe, relee, publica) |
| Releer la hoja antes de enviar a Google Fotos | **Recuperado**, con `InventoryLoad::sheetMap` + `SheetWriter::read` (sin servicio nuevo de lectura) |
| Error de mayúsculas que Codex marcó en esa relectura | Corregido (cruce por código exacto, sin contar mayúsculas ni espacios) |
| Historial por triggers (migración 057) | No se trae: no lo pide ninguna prioridad. Sin migraciones nuevas |

## Cambios
| Archivo | Qué |
|---|---|
| `src/services/MasterCompare.php` | Comparación por SKU, solo lectura (hoja ↔ visor ↔ Google Fotos), 2 ciclos |
| `src/services/Agotados.php` | Relee la hoja antes de retirar o devolver; lo que no coincide queda «revisar» |
| `src/services/MasterSheet.php` | `815b-2` y `815B-2` cuentan como repetido (antes se quedaba con el último) |
| `scripts/cli_sync.php`, `sync_loop.sh` | Paso `comparar`, cada hora, solo al registro |
| Admin → Agotados, alistado | Botón «Comparar ahora (2 ciclos)» y aviso de lo no enviado |

## Revisión pedida
- **Agotados:** retirar exige STOCK ≤ 0 en la hoja; devolver, STOCK > 0. Sin lectura de la hoja no se envía nada (queda pendiente).
- **Google Fotos:** un envío rechazado no llega al robot y no cuenta como último movimiento. El comparador solo conoce lo que el visor anotó; no lee los álbumes.
- **Variantes:** cada código por separado; sin cruce por raíz o familia.
- **Existencias vacías / fórmulas / repetidos:** «revisar», nunca 0.
- **Descuentos dobles:** «Facturado» solo pone `invoiced_at`; no toca existencias. Cargas y Shopify escriben valores absolutos (no restan). No hay ningún descuento por pedido en `main`.

## Segunda revisión de Codex (confirmado por el dueño: la Hoja master siempre manda)
| Punto | Corrección |
|---|---|
| Master contradice al alistador | Queda registrado (`revisar`) y **la cantidad del pedido no cambia**. Solo pasa a 0 si la hoja confirma el agotado (`confirmed`); si no se puede leer, tampoco cambia |
| Faltante físico | Botón «📋 Reportar faltante»: fila `faltante` en `agotados`, sin tocar cantidad, stock ni Google Fotos. Se ve en el historial del admin |
| Resultado por solicitud | Cada pedido envía y recibe solo sus filas (`results`, por código); los pendientes de otros pedidos no cuentan |
| Releer antes de cada lote | `flushAll` ya no reutiliza la lectura: `flush` lee la hoja en cada lote de 500 |
| Solicitudes ≠ estado real | «enviado» = el panel recibió la solicitud. Pantallas dicen «solicitud enviada (sin confirmar)»; el visor no recibe confirmación de Google Fotos |

Una foto rechazada no se retira: se corrige la Hoja master y se vuelve a mandar.

## Pruebas
| Prueba | Resultado |
|---|---|
| `master_compare_test.php` | pasa |
| `agotados_flush_db_test.php` (MariaDB local, hoja y panel simulados): contradicción, faltante, relectura en el 2.º lote, pedidos distintos pendientes, SQL de reversión, 2 ciclos sin escrituras | pasa |
| `inventory_load*`, `shopify*`, `sku_match`, `master_sku_case`, `php -l` | pasan |

## Sin probar
- **Dos ciclos con datos reales:** el código no está desplegado. Tras fusionar: `php scripts/cli_sync.php comparar 2 600`, o el botón. Cada diferencia debe quedar explicada antes de mandar fotos.
- Google Sheets y panel de Google Fotos reales; las pantallas y botones en un navegador (JS solo revisado con `node --check`).
- Confirmación real del retiro: no existe en el visor; queda fuera de esta fase.

## Límites
- Entre releer la hoja y enviar queda un instante en el que alguien puede editarla.
- Una diferencia «visor ≠ hoja» justo después de editar la hoja es normal hasta el siguiente sync.

## Reversión
1. Antes: en Admin → Agotados revisar que no queden pendientes (el código anterior los envía **sin** releer la hoja).
2. Revertir el PR (`git revert -m 1 <merge>`) y desplegar. No hay migraciones ni variables nuevas.
3. Enseguida, antes de usar Admin → Agotados: el código anterior tomaría las filas «revisar» como último movimiento. Se **archivan** (no se borran) los faltantes y revisiones:

```sql
CREATE TABLE IF NOT EXISTS agotados_revision LIKE agotados;
INSERT IGNORE INTO agotados_revision SELECT * FROM agotados WHERE status = 'revisar';
DELETE FROM agotados WHERE status = 'revisar' AND id IN (SELECT id FROM agotados_revision);
```

4. Fotos retiradas o devueltas se corrigen desde el panel de Google Fotos (nada se borra).
