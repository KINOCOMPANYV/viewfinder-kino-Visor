# Auditoría · Plan de unificación, fase 1 (21 dic 2026)

Pedida y aprobada por el dueño. Hecha por Claude. PR #277, rama `claude/project-thread-lpzk7s`, base `main` (e83bb85). **Sin fusionar: producción, Hoja master real y Shopify no se tocaron.**

## Qué cambia
| Antes | Ahora |
|---|---|
| Admin → Inventario solo SYS; al subir aplicaba de una vez | Acepta SYS y KYTE (se reconoce solo). Primero vista previa; se aplica con un botón |
| Sin fecha de corte | Obligatoria (hora de Colombia). Un corte más viejo no pisa uno más nuevo |
| Visor primero, hoja después | Releer hoja → escribir → releer → solo lo confirmado pasa al visor |
| STOCK vacío = 0 (agotado) | Vacío o ilegible = sin dato; en la carga, «Por revisar» |
| Repetidos se sumaban o se escogía uno | Si no coinciden, «Por revisar» |
| Sin historial | Historial (quién, cuándo, corte, estado), Excel por carga y «Revertir» |
| KYTE en esta pantalla: no existía | KYTE solo stock; «Controlar stock = N» y filas sin código no entran |

Se conserva: SYS actualiza precio (PRICE y precio SYS), negativo → 0, botón «Crear en la Hoja master», respaldo en Drive antes de escribir, cruce de códigos con la corrección del PR #275. La comparación de precios KYTE sigue en 💲 Precios.
Se quitó: las descargas «columna para pegar» y la casilla «Negativos → 0» (pegar a mano se saltaba la revisión).

## Archivos
`src/services/InventoryLoad.php` (nuevo), `src/controllers/admin_inventory.php`, `src/services/{InventoryImport,SheetWriter,MasterSheet}.php`, `templates/admin/products.php`, `scripts/preparar_hoja.php` (lee la última carga de las tablas nuevas), `migrations/043_inventory_loads.sql`, `tests/inventory_load_test.php`.
Reutilizado: cruce único de códigos (#252); lectura estricta de STOCK y `stock` nulo (#273).
`SheetWriter::$transport` existe solo para pruebas; en producción es `null`.

## Pruebas
Base MariaDB aislada, Hoja master **simulada** con una copia leída el 21 dic (6.983 filas, 812 STOCK vacíos) y archivos reales ya subidos al proyecto (SYS 10.314 líneas, KYTE 6.067).

| Caso | Resultado |
|---|---|
| Vista previa SYS | 969 cambian · 4.611 igual · 3 por revisar; no escribió |
| Google falla al escribir | Hoja y visor intactos |
| La hoja cambia entre vista previa y aplicar | No escribe nada y muestra la diferencia |
| Aplicar SYS | 5.580 códigos confirmados (2,5 s en local) |
| Mismo archivo otra vez | Muestra la carga ya aplicada; sin carga nueva |
| KYTE con corte más viejo | 1.894 «Por revisar» (ya hay corte más nuevo) |
| Aplicar KYTE más nuevo | 2.012 confirmados, 0 cambios de precio |
| Escritura que llega a medias y reintento | «Aplicada a medias» (1 de 21) → reintento 21 de 21 |
| Revertir KYTE y luego SYS | Hoja y productos idénticos al punto de partida (0 diferencias) |
| Cambio a mano y luego revertir | Ese código no se toca; el resto sí |
| Fecha futura, sin fecha, archivo ajeno, sin sesión | Rechazados |
| `php tests/*_test.php`, `php -l` | Sin fallas |

## Límites (no probado)
- No se probó contra la API real de Google ni con las cuentas de producción.
- No se volvió a probar el botón «Crear en la Hoja master» (casi sin cambios) ni dos personas aplicando a la vez.
- Si la base falla justo después de escribir la hoja, la carga queda «Sin aplicar»: volver a aplicar la completa.

## Efecto al fusionar (avisar al equipo)
- La migración 043 corre sola al desplegar.
- Los ~812 productos con STOCK vacío dejarán de salir como «Out stock»: no mostrarán estado y no entrarán en el filtro «sin stock» ni en Agotados, hasta que tengan un número.

## Primera prueba real recomendada
1. Respaldo de la base en Railway. 2. Subir un archivo y **solo mirar la vista previa**. 3. Aplicar, comprobar 5 códigos en la hoja. 4. Si algo está mal, «Revertir esta carga».

## Volver atrás
- Una carga: botón «Revertir esta carga» (solo donde nadie cambió después). La hoja además queda respaldada en Drive antes de cada escritura grande.
- Todo el código: revertir el PR en GitHub. La migración no borra nada y puede quedarse.
