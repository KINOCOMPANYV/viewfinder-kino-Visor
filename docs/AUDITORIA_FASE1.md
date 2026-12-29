# Auditoría · Plan de unificación, fase 1 (22 dic 2026, quinta versión)

Pedida y aprobada por el dueño. Hecha por Claude. PR #277, rama `claude/project-thread-lpzk7s`, base `main` (e83bb85). **Sin fusionar: producción, Hoja master real y Shopify no se tocaron.**

## Qué hace
| Antes (main) | Ahora |
|---|---|
| Admin → Inventario solo SYS; al subir aplicaba de una vez | SYS y KYTE (se reconocen solos). Vista previa y botón «Aplicar» |
| Sin fecha de corte | Obligatoria (Colombia). Un corte más viejo no pisa uno más nuevo |
| Visor primero, hoja después | Releer hoja → escribir → releer → solo lo confirmado pasa al visor |
| STOCK vacío = 0 | Vacío, ilegible o con fórmula = sin dato / «Por revisar» |
| SYS cambiaba PRICE y precio público | **Fase 1: solo stock. Ningún precio** |
| Solo Drive mostraba stock de SYS | **La Hoja master es la única fuente de stock** |
| Sin historial | Historial, vista completa con diferencia, Excel y «Revertir» |

Se conserva: negativo → 0, botón «Crear en la Hoja master» (ahora sin precio), cruce de códigos con el PR #275, comparación de precios KYTE en 💲 Precios (solo precio).

## Auditoría independiente de Codex (21 dic): 8 hallazgos
| # | Hallazgo | Corrección | Prueba de regresión |
|---|---|---|---|
| 1 | Una edición simultánea se sobrescribía | Lee y compara, respalda, deja constancia y **vuelve a leer justo antes de enviar**; candado obligatorio; webhook toma el candado antes de leer | Cambio ajeno al respaldar y antes de la última lectura: no escribe |
| 2 | Reversión incompleta informada como éxito | Restaura el contenido exacto de la celda; «completa» solo si no queda nada; si no, «revertida en parte» con la lista y reintento | 5 casos, incluida carga interrumpida |
| 3 | Solo Drive cambiaba sin Master | Las cargas solo tocan la Hoja master; `stockSql()` sin respaldo SYS | Solo Drive intacto |
| 4 | SYS modificaba precios | Se quitó todo precio de la carga y de «Crear» | PRICE, `sys_price` y precio público intactos |
| 5 | Dos vistas previas aplicables | Solo vale la más nueva; al aplicar se rechaza un archivo ya aplicado | 3 casos |
| 6 | Repetidos idénticos se aceptaban | Cualquier repetido → «Por revisar» | Repetido idéntico |
| 7 | Cargas pequeñas sin respaldo | Sin respaldo en Drive no se escribe, ni una celda | Falla el respaldo con 1 celda |
| 8 | Vista de 500 filas, sin diferencia | Filtro por resultado, páginas y columna «Diferencia» (pantalla y Excel) | Revisado en pantalla |

Pruebas: `tests/inventory_load_db_test.php` (hallazgos 1–7, base real + hoja simulada) y `tests/inventory_load_test.php`.

## Segunda auditoría de Codex (21 dic): 2 parciales, 5 casos nuevos y el precio
| Caso | Corrección | Prueba |
|---|---|---|
| A · Dos archivos con la misma fecha de corte | Si otra carga con el mismo corte dejó otra cantidad, la segunda no escribe | En los dos órdenes |
| B · La referencia cambia de mayúsculas | Los cortes se guardan y buscan sin distinguir mayúsculas ni espacios | Carga vieja tras renombrar |
| C · Más de 2.000 celdas | Un solo envío (antes por bloques) | 2.500 celdas = 1 envío |
| D · Revertir tras un envío fallido | Se relee en el acto; solo se revierte lo que la carga confirmó haber escrito. Sin confirmación: se avisa para revisar a mano | 3 casos |
| E · Duplicado nuevo con otras mayúsculas | El repetido se cuenta sin mayúsculas al releer la hoja | Duplicado agregado antes de aplicar |
| Ediciones simultáneas (parcial) | Se quitaron los bloques. **Queda** el instante entre la última lectura y el envío: Google Sheets no tiene escritura condicional ni bloqueo | No se puede cerrar desde el código |
| Reversión (parcial) | Caso D | — |
| Precio público prioriza SYS guardado sobre Master | **Pendiente de decisión del dueño** (hoy rige la regla del PR #124: SYS es la fuente de precio) | — |

## Tercera auditoría de Codex (21 dic): 3 casos
| Caso | Corrección |
|---|---|
| F · Interrupción antes del envío y cambio a mano | Si el envío no salió, no queda nada aplicado ni reversible. Solo se revierte solo lo de un envío que Google confirmó (un envío sin respuesta queda para revisar a mano) |
| G · Duplicado que aparece durante el envío | Al releer, no se da por bueno: carga «a medias», aviso y el visor no cambia |
| H · Código en la Hoja master y no en el visor | Se informa aparte («no está en el visor, sincroniza la hoja»); nunca «✅» |

Sobre precios, Codex propone para la fase de precios: manual del admin → PRICE de la Hoja master × multiplicador → si falta, revisar.

## Cuarta auditoría de Codex — 22 diciembre 2026

### Ejecutado de verdad por Codex (Railway PRUEBAS + Google Sheets reales, referencias ficticias, commit `6abdd79`)
OAuth con Drive; SYS aplicó 5 cambios y KYTE 8; precios intactos; duplicados y vacíos detectados; 4 respaldos automáticos; ambas cargas revertidas y la hoja quedó idéntica. Es el reporte de Codex; Claude no lo ejecutó.

**Las correcciones de esta ronda (`15f1e41`) solo están probadas en simulado** (MariaDB local + Hoja master simulada). Falta repetirlas en Railway.

### A · El reintento aparecía como exitoso (prioridad alta)
| Campo | Información |
|---|---|
| Hallazgo | Con un código duplicado aparecido durante la escritura, el primer intento quedaba incompleto, pero al reintentar salía «Aplicada» con el visor en 5 y la hoja contradictoria |
| Causa | `apply()` marcaba la fila como aplicada y guardaba el corte **antes** de revisar duplicado o fórmula; el reintento ya no la miraba |
| Corrección | Se valida primero. Lo enviado y ambiguo queda con `applied = 3` (sin corte, sin visor) y se revalida en cada reintento; la carga sigue «Incompleta». Mientras esté pendiente, un archivo igual o más viejo no la pisa. «Revertir» la devuelve sin tocar el corte anterior |
| Archivos | `src/services/InventoryLoad.php`: `apply()`, `revert()`, `preview()`, `withPending()` |
| Prueba | `tests/inventory_load_db_test.php`, casos I (dos variantes de duplicado), J y K |
| Resultado | Esperado: nunca «Aplicada» con inconsistencia; corte anterior conservado; al quitar el duplicado, reintentar completa sin reescribir. Obtenido: así (simulado). Con el código anterior el caso I falla |
| Estado | **Corregido** (simulado); pendiente repetir en Railway |
| Evidencia | Commit `15f1e41` |
| Reversión | `git revert 15f1e41` (no cambia el esquema) |

**Cómo recuperar en pantalla:** quitar la fila repetida (o la fórmula) en la Hoja master y volver a «Aplicar»; o «Revertir». Si se revierte con el duplicado todavía ahí, no toca nada, queda «Revertida en parte» y se repite «Revertir» al corregir.

### B · «Aplicada» sin nada confirmado en el visor
| Campo | Información |
|---|---|
| Hallazgo | La hoja se actualizó, las referencias no existían en MySQL y el historial mostró «Aplicada» con cero en el visor |
| Causa | El estado solo dependía de la Hoja master; la falta en el visor era un mensaje que se veía una vez |
| Corrección | Estados: «Por revisar (sin aplicar)», «Aplicada y sincronizada», «Aplicada en Master, pendiente de sincronización», «Incompleta», «Revertida» (y «Revertida en parte», «Interrumpida», «Descartada»). La pendiente pasa sola a sincronizada al abrir Inventario cuando las referencias ya están en el visor |
| Archivos | `InventoryLoad.php`: `apply()`, `syncState()`, `usedBy()`; `src/controllers/admin_inventory.php`; `scripts/preparar_hoja.php` |
| Prueba | Casos H y L. A mano: borrar una referencia del visor, aplicar, sincronizar la hoja y reabrir Inventario |
| Resultado | Esperado y obtenido (simulado, también por HTTP con una referencia borrada): queda «pendiente de sincronización» y no «✅» |
| Estado | **Corregido** (simulado). «Sincronizada» exige que la referencia esté en el visor y con la cantidad de la carga (ajuste B2) |
| Evidencia | Commit `15f1e41` |
| Reversión | `git revert 15f1e41` |

### B2 · Sincronizada con otra cantidad en el visor (revisión de Codex sobre `61be44f`)
| Campo | Información |
|---|---|
| Hallazgo | Master = 8 y visor = 3 aparecía como sincronizada |
| Causa | `syncState()` solo comprobaba que el código existiera |
| Corrección | Compara `products.stock` con `inventory_load_rows.new_stock`; si es distinto o NULL sigue pendiente |
| Archivos | `src/services/InventoryLoad.php`: `syncState()` |
| Prueba | Caso L (8 contra 3, y NULL) |
| Resultado | Esperado y obtenido: pendiente; con 8 pasa a sincronizada. 50 comprobaciones pasan (simulado). Codex informa que probó esta corrección en local |
| Estado | **Corregido** (simulado); pendiente en Railway |
| Evidencia | Commit `a7f3b42` |
| Reversión | `git revert a7f3b42` |

Límite: si una carga posterior cambia la cantidad de una referencia que aún estaba pendiente, la carga anterior se queda pendiente.

### C · Pruebas pedidas (todas simuladas)
| Escenario | Casos | Estado |
|---|---|---|
| Referencias en la Hoja master y en MySQL a la vez | 2, 4, I, M | Pasa |
| Archivo antiguo frente a carga reciente | Corte, A, B, I | Pasa |
| Repetir el mismo archivo | 5, D, L | Pasa |
| Interrupción durante la escritura | 2, D, D2, F | Pasa |
| Reversión con cambios posteriores | 2, D | Pasa |
| Variantes independientes | M | Pasa |
| Vacío distinto de cero | 2, M | Pasa |

Todas en `tests/inventory_load_db_test.php`, ahora con `products` en otra intercalación que las tablas nuevas. Además, por HTTP sobre la copia de la Hoja master (6.983 filas) con los archivos reales: aplicar SYS y KYTE y revertir ambas = 0 diferencias en la hoja. `php -l` y las demás pruebas sin fallas.

### Pendiente de esta ronda
- Repetir A, B y C en Railway PRUEBAS con la copia de la hoja.
- Una carga pendiente que otra **más nueva** reemplace se queda «Incompleta» (gana la nueva); no se cierra sola.
- Siguen iguales los límites de abajo y la decisión de precios.

## Prueba real pendiente (Google Sheets + MySQL), antes de fusionar
1. Copia de la Hoja master (la puede crear Claude con tu OK), acceso «Restringido».
2. En Railway, servicio **PRUEBAS**: confirmar que tiene **su propia base MySQL** (si usa la de producción, parar), rama `claude/project-thread-lpzk7s`, `GOOGLE_SHEET_ID` = la copia, sin variables `SHOPIFY_*`.
3. En ese servicio, conectar Google en Admin → Media con una cuenta que edite la copia.
4. Sincronizar → hoja. Luego: subir SYS (vista previa), aplicar, revisar 5 códigos, cambiar uno a mano, revertir, y repetir con KYTE.
5. Se aprueba si la copia vuelve a quedar como estaba (salvo el cambio a mano) y la Hoja master real no cambió.

## Archivos
`src/services/InventoryLoad.php`, `src/controllers/admin_inventory.php`, `src/services/{InventoryImport,SheetWriter,MasterSheet,PriceImport}.php`, `src/helpers.php`, `src/controllers/{product,webhook_sheets}.php`, `templates/admin/products.php`, `scripts/preparar_hoja.php`, `migrations/043_inventory_loads.sql`, `tests/`.

## Pruebas con archivos reales
Base MariaDB aislada, Hoja master **simulada** (copia del 21 dic: 6.983 filas, 812 STOCK vacíos), SYS de 10.314 líneas y KYTE de 6.067.

| Caso | Resultado |
|---|---|
| SYS: vista previa | 969 cambian · 4.611 igual · 4 por revisar |
| SYS: aplicar | 5.580 confirmados · 0 precios cambiados |
| KYTE más nuevo: aplicar | 2.010 confirmados |
| Revertir KYTE y luego SYS | Hoja y stock idénticos al inicio (0 diferencias) |
| `php -l`, `tests/*_test.php` | Sin fallas |

## Límites (no probado / pendiente)
- Claude no ha probado contra la API real de Google ni contra MySQL de Railway (usa MariaDB). Lo real es lo que reportó Codex sobre `6abdd79`; esta última ronda no.
- Google Sheets no tiene escritura condicional: queda una fracción de segundo entre la última lectura y el envío. Recomendación: no editar STOCK a mano mientras se aplica una carga.
- Si el servidor se cae justo al enviar y no alcanza a releer, esas celdas no se revierten solas.
- **Precio público:** `recomputePublicPrices()` usa el precio SYS guardado antes que PRICE de la Hoja master; como las cargas ya no lo actualizan, puede quedar viejo. Decisión pendiente.
- «Crear en la Hoja master» no se deshace con «Revertir» (agrega filas; no se borran). No se volvió a probar contra Google.
- **Precios SYS:** desde que se fusione, ninguna pantalla actualiza precios desde SYS. Se cambian en la Hoja master o a mano hasta la fase de precios.

## Efecto al fusionar (avisar al equipo)
- La migración 043 corre sola al desplegar.
- ~812 productos con STOCK vacío y todos los «Solo Drive» dejan de mostrar «In/Out stock» (tampoco entran en el filtro de stock ni en Agotados).

## Primera prueba real recomendada
1. Respaldo de la base en Railway. 2. Subir un archivo y **solo mirar la vista previa**. 3. Aplicar, comprobar 5 códigos en la hoja. 4. Si algo está mal, «Revertir esta carga».

## Volver atrás
- Una carga: «Revertir esta carga». La hoja queda además respaldada en Drive antes de cada escritura.
- Todo el código: revertir el PR en GitHub. La migración no borra datos.

## Precio público desde la Hoja master (29 dic 2026)
- Decisión del dueño (29 dic): el precio sale de la Hoja master. Reemplaza la regla del PR #124.
- Fusionar **no cambia ningún precio**. En Admin → 💲 Precios sale cuántos cambiarían, con ejemplos, y el botón «Aplicar precios de la Hoja master» (se puede volver).
- Regla: editado a mano → se respeta; si no, PRICE × multiplicador (se mantiene); PRICE vacío → «Sin precio en tabla» (ya no cae al Precio SYS guardado; incluye «Solo Drive»).
- Código: `wholesaleSql()`, `pricePreview()`, `recomputePublicPrices()` en `src/helpers.php`; `admin_prices.php`; `product.php` (mayorista).
- Probado solo en simulado: `tests/price_source_test.php` y la pantalla por HTTP. No probado en Railway.

