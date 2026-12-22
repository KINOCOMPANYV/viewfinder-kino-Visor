# Auditoría · Plan de unificación, fase 3: main como único escritor (22 dic 2026)

Hecha por Claude, base `main` (2c38f0f). **Nada fusionado ni desactivado. No se llamó a Shopify, a Google ni a producción.**

## Qué auditar (commits)
| PR | Base | Commit a revisar |
|---|---|---|
| [Visor #279](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/pull/279) | `main` `2c38f0f` | `e380d57` (después solo cambia este documento) |
| [Visor #250](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/pull/250) | `v2` `1322496` | `27d63aa` |
| [TABLASK #80](https://github.com/kinotracemaster-ux/TABLASK/pull/80) | `main` `5b09373` | `79c2b72` |

Puntos a comprobar: 1) no queda ninguna escritura a Shopify en TablasK ni en v2; 2) v2 y TablasK no pueden escribir en la Hoja master real; 3) el código borrado en main no tenía llamadas.
Dónde mirar: TablasK `backend/connectors/shopify.py` y `backend/maestra_protegida.py`; v2 `src/controllers/admin_shopify.php` y `src/services/SheetWriter.php`.

## Cambios
| PR | Qué |
|---|---|
| [TABLASK #80](https://github.com/kinotracemaster-ux/TABLASK/pull/80) | Hoja master en solo lectura (ya estaba) **y ahora Shopify también**: ninguna `mutation` sale del conector; la pantalla solo compara. Se le unió `main` (reserva de stock #79) |
| [Visor #250](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/pull/250) (v2) | «Enviar a Shopify» apagado; conflicto con `v2` resuelto; `SheetWriter` de v2 se niega a escribir en la Hoja master real |
| Este PR (main) | Este documento; se borran `PriceImport::applyToVisor` y `sheetWriteNote` (sin uso desde #277) |

## Quién escribe después de fusionar
| Destino | Único escritor | Se conserva |
|---|---|---|
| Hoja master (stock, altas, ubicación) | main: Admin → 📦 Inventario y Pedidos bodega | v2 escribe solo en su copia «V2»; TablasK y v2 leen |
| Shopify | main: Admin → 🛍 Shopify (Poedagar) | TablasK compara; v2 muestra su historial |

## Duplicados y código reemplazado
| Qué | Estado | Recomendación |
|---|---|---|
| #251 y #252 | Reemplazados por #278. Lo útil (reserva, avisos de modelos agotados y «vender sin stock», KYTE «Controlar stock = N») ya está en main | Cerrar tras el piloto |
| `ShopifySync` de v2 (vista previa y envío con existencias SYS, sin reserva) y migración 048 | Apagado por #250; se conserva el historial | Borrar cuando v2 se ponga al día con main |
| Envío y «Actualizar» de TablasK (Fuente → Maestra → Shopify, modo auto) | Frenado por #80 | Apagar el servicio tras un día supervisado |
| Cargas a mano de KYTE/SYS en Hoja master y Shopify con conectores (como las de dic.) | Las reemplaza Admin → Inventario + Shopify | No volver a usarlas tras el piloto |
| `PriceImport::applyToVisor`, `sheetWriteNote` | Sin llamadas | Borrados aquí |
| #273 / #274 (Master como única fuente) | Fase 4; se cruzan con #277 | Revisar antes de fusionar |

**Datos viejos que todavía se leen (no se tocó, requiere decisión):** desde #277 nada actualiza `products.sys_price`, `sys_stock` ni `sys_at`. El precio público sigue prefiriendo `sys_price` (`helpers.php`) y el reporte KYTE de Admin → Precios compara contra ese SYS congelado, así que sus «discrepancias» de stock pueden ser falsas.

## Pruebas críticas
| Prueba | Resultado |
|---|---|
| TablasK `pytest` (incluye la nueva: ninguna escritura sale a Shopify) y compilación de la pantalla | 308 pasan; compila |
| v2: `php -l`, `shopify_plan_test`, `sku_match_test`, y `SheetWriter` rechaza la Hoja master real | pasan |
| v2: `inventory_sync_test` e `inventory_view_test` | **fallan, igual que en `v2` sin estos cambios** |
| main: `php -l`, `shopify_plan_test`, `inventory_load_test`, `sku_match_test` | pasan |

## Antes de fusionar (en este orden)
1. Piloto del envío a Shopify en main (fase 2 sin probar contra la tienda real). Si #80 se fusiona antes, nadie envía a Shopify salvo a mano.
2. Confirmar si TablasK alimenta otra tienda además de Poedagar: #80 la frena también y main no la cubre.
3. Fusionar #80 y #250; un día supervisado; cerrar #251 y #252.
4. Seguridad: quitar `SHOPIFY_*` del servicio v2 y revocar el acceso de Shopify de TablasK, para que el bloqueo no dependa solo del código.

## Límites y reversión
- TablasK: `TABLASK_SHOPIFY_SOLO_LECTURA=0` y `TABLASK_MAESTRA_SOLO_LECTURA=0` vuelven al modo viejo.
- v2 y main: `git revert` del merge.
- Ediciones a mano en la Hoja master o en Shopify no se pueden bloquear desde el código.
- Se buscaron escritores en INVENTARIO-RAPIDO-K, kino-catalogo-control, Kino-Trace-Master, EXTRATOR-KINO y Auto-Catalogo-K (por nombre de las llamadas): no se hallaron. Los demás repositorios no se revisaron.
