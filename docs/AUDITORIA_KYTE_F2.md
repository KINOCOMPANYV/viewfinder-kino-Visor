# Auditoría — plan unificado, fase 2 (inventario por ubicaciones y conteo)

Plan: `docs/PLAN_KINO_UNIFICADO.md` v1.1 (§2, §3 y §7). Sin fusionar V2, sin tocar producción ni la Hoja master real.

## Encender y revertir (Railway, servicio de main)
| Variable | Efecto |
|---|---|
| (ninguna nueva) | Todo apagado: `/api/inventario`, `/inventario/contar` y `/inventario/conteos` dan 404. La migración 045 solo crea tablas vacías |
| `KINO_KYTE=1` + `KINO_KYTE_INVENTARIO=1` | Inventario real para admin: ubicaciones, traslados, conteos y aprobación. **No escribe STOCK** |
| `KINO_CONTEO_APLICAR=1` (después del piloto) | Permite «Aplicar» una carga CONT en Admin → Inventario (escribe STOCK con respaldo) |

**Cambio que aplica aunque las variables estén apagadas:** Admin → Inventario ya no deja aplicar una carga KYTE (botón oculto y rechazo
en `InventoryLoad::apply`, incluso para vistas previas viejas o a medias). Las cargas KYTE ya aplicadas se pueden revertir igual que antes.

Revertir: quitar las variables. Para borrar los datos de prueba: vaciar las 5 tablas de la migración 045 (no las lee nada más).
Un conteo ya escrito en Master se revierte en Admin → Inventario → carga CONT → «Revertir» (misma reversión de SYS: solo celdas que nadie cambió).
Para revertir el código: revertir el PR; las tablas pueden quedarse.

## Reglas implementadas
- **Fuentes de existencias:** `InventoryLoad::canApply()` = SYS siempre; CONT solo con `KINO_CONTEO_APLICAR=1`; KYTE nunca (comparar sí).
- **Principal = UBICACION de Master** (mismo `SheetWriter::writeColumns` del alistado; si la hoja falla no se guarda nada). Extras en `inventory_locations`.
  Editar, renombrar o trasladar no cambia STOCK. Una fila por SKU y estante (mayúsculas/espacios no duplican). Buscar un estante devuelve el código una vez.
- **Cantidades por estante** solo con reparto verificado (conteo aprobado o traslado). «Por distribuir» = Master − suma, solo si todos los estantes tienen cantidad.
- **Traslados:** bloquean saldo insuficiente, mismo estante, origen o destino sin verificar; quitar un estante con saldo está bloqueado.
- **Sin duplicados:** cada operación lleva `op_id` único (doble toque, reintento o reconexión = una vez). `version` por fila → conflicto si otra persona cambió el dato.
- **Conteo:** zona + responsable + hora de corte (Colombia). No muestra la cifra esperada. Cero solo con «Confirmar cero». Sin etiqueta, variante dudosa
  y dañado quedan para revisión. Código desconocido no crea producto. Sin señal → cola local «pendiente de sincronizar».
- **Aprobación** (con el conteo cerrado), por SKU, bloquea: estantes conocidos sin contar, marcas de revisión, Master cambió desde la 1.ª captura,
  traslado durante el conteo, Master vacío, fuera de la Hoja master, y con diferencia exige segundo conteo igual por estante + motivo.
  Aprobar guarda el reparto y crea la carga CONT (vista previa). Aplicar relee Master, respalda en Drive, escribe solo STOCK, relee y luego actualiza el visor.
- **Conciliación con SYS:** un SYS anterior al conteo se omite (corte); uno posterior con otra cantidad queda «por revisar»; si trae la misma, se concilia solo al aplicarla;
  también «Marcar conciliado» con nota. Los demás códigos siguen normales.
  La conciliación automática ocurre **solo al aplicar** y confirmar la carga SYS; ver la vista previa no concilia.
- Historial por código (`inventory_moves`) y CSV del conteo (capturas, diferencias y bloqueos) para el responsable de SYS.

## Auditoría de Codex al PR #283 (2026-12-23): 4 hallazgos corregidos
| Hallazgo | Corrección | Prueba |
|---|---|---|
| La aprobación no comparaba la Hoja master actual con la cantidad original del conteo (solo el visor) | La carga CONT lleva esa cantidad; si Master ya no la tiene, el código no se aprueba («volver a contar») | H1 |
| Aprobación y carga se guardaban por separado | Carga, decisión, reparto e historial en una sola transacción | H2 |
| Dos aprobaciones simultáneas podían duplicar | La decisión solo se toma si sigue vacía (con bloqueo de fila); si no, se deshace todo, incluida la carga | H3 |
| SYS se conciliaba con solo ver la vista previa | Se concilia solo lo aplicado y confirmado; aplicar también respeta un conteo sin conciliar, aunque la vista previa fuera anterior | H4 (2 casos) |

Si al aplicar SYS algún código choca con un conteo sin conciliar no se escribe nada de esa carga: volver a subir el archivo deja ese código «por revisar» y aplica el resto.

## Segunda revisión de Codex (2026-12-23): 2 puntos
| Punto | Corrección | Prueba |
|---|---|---|
| Un traslado podía colarse mientras se aprobaba | Dentro de la transacción se bloquean las ubicaciones del código y se revalidan traslados y estantes; si algo cambió no se aprueba nada. Un traslado simultáneo espera | I1 |
| Una carga CONT podía casar un código parecido o aplicar filas no aprobadas | CONT exige el SKU exactamente igual al de la Hoja master; al aplicar solo pasan códigos aprobados de esa carga con la cantidad aprobada | I2 |

## Pruebas (MariaDB local de prueba, Hoja master simulada, Chromium)
- `php tests/inventario_ubicaciones_test.php`: 28 casos de reglas puras (estantes, traslados, por distribuir, consolidación).
- `KINO_TEST_DB=1 … php tests/inventario_fase2_db_test.php`: 47 casos: KYTE rechazado (también reintento de carga vieja); extra no escribe Master;
  estante repetido; reintento con el mismo `op_id`; principal escribe UBICACION y no STOCK; conflictos; ejemplo del plan (12 → 7 + 3 → aprobar 10 con
  segundo conteo y motivo; 312-3 intacto); sin la variable no escribe; aplicar dos veces no duplica; traslado 8 + 4 → 6 + 6 con Master igual;
  saldo insuficiente; SYS posterior 12 por revisar, anterior omitido, igual concilia; cobertura parcial, variante dudosa y Master cambiado = cero escrituras; revertir CONT exacto.
- `tests/inventory_load_db_test.php` (existente): ahora aplica con archivos SYS, porque KYTE ya no aplica. Todo en verde, igual que el resto de `tests/`.
- Navegador (php -S + MariaDB, datos inventados): buscar B-07 → 312-2 una vez; agregar extra; repetido rechazado; trasladar 2 (6 + 6, «total igual»);
  principal sin Google → «No se cambió nada» + Reintentar; filtros con extra, sin contar y color; celular: abrir conteo, A-03 = 7, sin señal queda
  1 pendiente y se envía al reconectar; revisión muestra 10 frente a 12 y pide segundo conteo. Capturas en la carpeta del proyecto `inventario-fase2/`.

## No hecho o sin probar
- Piloto real en dos estantes (condición del plan para avanzar) y Hoja master real: no se tocaron.
- Escaneo con cámara: el campo acepta lectores tipo teclado; no se agregó lectura de código con la cámara del celular.
- Alistar con primera y segunda ubicación en la tarjeta del pedido (§3 «Para alistar») queda para la fase 3.
- La columna `UBICACION_EXTRA` en la hoja no se proyecta (el plan lo deja para después de validar lectores).
- Cambios de la principal hechos desde el alistado (`/pedido-bodega`) no mueven el saldo del estante; desde Inventario sí.
