# Auditoría · Plan de unificación, fase 3: main como único escritor (22 dic 2026)

Hecha por Claude. **Nada fusionado; no se cambió producción, credenciales ni servicios.**

Codex aprobó #250 y #279 en revisión estática. Falta su revisión de #80.

Contexto informado por el dueño: Codex confirmó la actualización real de Shopify desde main (465 cambios verificados, sin tocar precios). No se volvió a comprobar aquí.

## Qué auditar
| PR | Base | Commit |
|---|---|---|
| [Visor #250](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/pull/250) | `v2` `1322496` | `8ca629b` |
| [TABLASK #80](https://github.com/kinotracemaster-ux/TABLASK/pull/80) | `main` `5b09373` | `aa0021e` (antes `79c2b72`) |
| [Visor #279](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/pull/279) | `main` `2c38f0f` | código en `e380d57`; después solo este documento |

## Cambios
| PR | Qué |
|---|---|
| #250 (v2) | Se borra `ShopifySync::send` y toda `mutation` queda rechazada; `/admin/shopify` solo muestra historial (sin formularios); fuera del menú. `SheetWriter` se niega a escribir en la Hoja master real (sigue usando su copia) |
| TABLASK #80 | Master/Maestra en solo lectura; el conector rechaza toda `mutation` de Shopify; la pantalla principal solo compara; botones de escritura ocultos y avisos sin pedir aprobaciones |
| #279 (main) | Este documento; se borran `PriceImport::applyToVisor` y `sheetWriteNote` (sin uso desde #277) |

**Se conservan las credenciales y servicios de V2** (producción todavía depende de ellos): no quitar `SHOPIFY_*` ni apagar nada.

## Rutas, tareas y botones
| Entrada | Resultado |
|---|---|
| v2 `/admin/shopify` (POST) | Rechazado. No hay cron ni script que envíe |
| v2 cargas SYS, `/api/inventario/subir`, KYTE, Ubicación | Escriben solo en la base y la copia V2 |
| TablasK botones de envío (Flujos, Actualizar Maestra, Sync Maestra, modal Shopify) | **Ocultos** (queda un aviso «Solo comparación»); las vistas previas siguen |
| TablasK tarea automática (modo «auto») | No corre; el modo «review» solo calcula |
| TablasK `/api/intake/push`, carga por lotes | La escritura en Master se rechaza |
| TablasK aprobar una revisión | Con ambas restricciones se rechaza y queda pendiente; Telegram y la pantalla no piden aprobar |
| TablasK hojas hijas y canales API | Se conservan |
| main | Shopify solo por Admin → 🛍 Shopify (manual, sin cron). Hoja master: Admin → Inventario y Pedidos bodega (Ubicación) |

## PR obsoletos
- **#251: obsoleto**, integrado en #278. No fusionar; cerrar cuando el dueño lo decida.
- #252: ya cerrado.

## Pruebas puntuales
| Prueba | Resultado |
|---|---|
| TablasK `pytest` y compilación de la pantalla | 309 pasan; compila |
| Integral por la API con ambas restricciones: comparar funciona; aprobar, enviar y escribir Master se rechazan; nada se escribe | pasa |
| TablasK `npm run lint` | No corre: el repo no tiene configuración de ESLint (ya era así) |
| v2: `php -l`, `shopify_plan_test`, pantalla de historial renderizada sin formularios | pasan |
| v2: `SheetWriter` rechaza el ID de la Hoja master real; `sku_match_test` | pasan |
| v2: `inventory_sync_test`, `inventory_view_test` | **fallan igual en `v2` sin estos cambios** |
| main: `php -l`, `shopify_plan_test`, `inventory_load_test`, `sku_match_test` | pasan |

No se probó contra Shopify, Google ni Railway.

## Riesgos
- **Otra tienda en TablasK (p. ej. Shopi-Kino):** #80 también la frena y main solo cubre Poedagar. Confirmar antes de fusionar.
- v2 en Railway: si su `GOOGLE_SHEET_ID` fuera la Hoja master real, sus cargas fallarán con un aviso (debe ser la copia).
- TablasK aún escribe hojas hijas (Shopi-Poe/Kino) y puede enviar a canales API genéricos; no son Master ni Shopify.
- Las credenciales siguen activas: el bloqueo depende del código desplegado.
- main: `products.sys_price/sys_stock` no se actualizan desde #277, pero el precio público y el reporte KYTE los leen (decisión pendiente; no se tocó).
- Ediciones a mano en la Hoja master o en Shopify no se pueden bloquear.

## Reversión
- TablasK: `TABLASK_SHOPIFY_SOLO_LECTURA=0` y/o `TABLASK_MAESTRA_SOLO_LECTURA=0`.
- #250 y #279: `git revert -m 1 <merge>`. Sin migraciones ni cambios de datos.
