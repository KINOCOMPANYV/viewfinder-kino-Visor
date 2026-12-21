# KINO · Plan de unificación y registro de avance

**Versión 1.0 · 21 de diciembre de 2026 · Propuesta para revisión**  
Responsable de las reglas de negocio — Dirección KINO. Responsable técnico — equipo del Visor.  
Alcance — Visor de producción, V2 de pruebas, Master, SYS, KYTE, TABLASK, Shopify y Google Fotos.

> **Decisión central.** Master confirma las existencias de cada variante. El Visor de producción será el único sistema autorizado para cambiar Master y publicar a los canales. Cada integración nueva tendrá que pasar por la misma validación. Esta es la meta del plan. Hoy todavía hay caminos alternativos.

## 1. Resumen para dirección

| Pregunta | Situación y acción |
|---|---|
| ¿Qué ya funciona? | Se corrigió la comparación de mayúsculas en la sincronización del Visor. Cuatro ejecuciones de producción procesaron 6.983 códigos sin altas ni bajas falsas. |
| ¿Qué está pendiente? | Comprobar quién escribe hoy en cada destino, separar pruebas, verificar las facturas contra SYS y ensayar la recuperación antes de cambiar la operación. |
| ¿Qué puede afectar las ventas? | Publicar un vacío como cero, descontar dos veces una factura o permitir que dos sistemas sobrescriban el mismo producto. |
| ¿Qué se hace primero? | Probar con una copia aislada. Comparar el resultado propuesto con el actual sin enviar cambios. Conservar la operación vigente hasta validar el reemplazo. |
| ¿Qué queda por decidir? | Confirmar con Facturación el corte de SYS, con Comercial la reserva y el precio por tienda, y con Operaciones las excepciones de edición directa de Master. |

**Reglas propuestas hasta que se aprueben.** KYTE solo compara. Poedagar conserva como punto de partida una reserva de 3 unidades y un multiplicador de 2,8 sobre PRICE. Verificar los valores activos antes de publicar. Kino requiere configuración propia. La reserva comercial de Shopify nunca modifica el inventario físico.

## 2. Un solo camino de datos

```mermaid
flowchart TD
  S[SYS] --> V[Visor MAIN · validar y comparar]
  K[KYTE · solo comparar] -.-> V
  V --> A[Aprobación del lote SYS]
  A --> M[Master · existencias por SKU]
  M --> C[Visor MAIN · releer y confirmar]
  P[Pedidos y facturas conciliados] --> D[Disponibilidad por variante]
  C --> D
  D --> T[Catálogo y pedidos]
  D --> H[Shopify por tienda]
  D --> F[Google Fotos]
```

V2 trabaja con copias, usuarios de prueba y destinos simulados. TABLASK queda fuera del flujo final de escritura. Durante la transición puede comparar resultados. Cada tienda y cada operación tendrá un único emisor activo registrado.

### Qué sucede en una carga

1. **Recibir.** Guardar origen, identificador de lote, huella del archivo, usuario y fecha de corte con zona horaria. Distinguir el corte de la hora en que se subió el Excel. Repetir el mismo lote devuelve su resultado anterior.
2. **Comparar sin escribir.** Mostrar por SKU el saldo anterior, el propuesto, el cambio y el motivo de cualquier bloqueo. Si falta la columna de stock, falla la lectura o cambia masivamente el catálogo, detener el lote. Al inicio, cualquier modificación requiere revisión.
3. **Aprobar.** Solo el administrador de producción confirma el conjunto válido. Verificar que la versión leída de Master siga vigente. Si cambió una fila, volver a comparar. Una referencia nueva requiere alta explícita.
4. **Escribir y comprobar.** Escribir únicamente las celdas aprobadas. Releer Master por SKU y confirmar cada valor. Registrar por separado las filas confirmadas, fallidas y pendientes. Una respuesta incompleta de Google exige releer antes de reintentar.
5. **Conciliar.** Cruzar facturas, devoluciones y cancelaciones con el corte del lote. Congelar la publicación de las variantes dudosas. Mantener visibles para el equipo el último saldo confirmado y su antigüedad.
6. **Publicar.** Preparar una vista previa por destino, tienda y variante. Invalidarla si cambia Master, un compromiso, una regla o el destino. Verificar la respuesta y el saldo final del canal. Reintentar solo operaciones pendientes.
7. **Cerrar.** Mostrar quién aprobó, cantidades anteriores y nuevas, incidencias y hora del último éxito por destino. Una carga de Master puede estar confirmada mientras Shopify sigue pendiente.

## 3. Reglas que protegen el inventario

| Caso | Comportamiento esperado |
|---|---|
| Diferencias de mayúsculas o espacios exteriores | Comparar con una clave uniforme y conservar el código original. Mantener ceros iniciales, signos y sufijos. Una equivalencia adicional requiere correspondencia inequívoca y auditada. |
| Código duplicado o ambiguo | Aislar el SKU. Mostrar ambas filas para resolverlas. Nunca escoger automáticamente la última. |
| STOCK vacío, ilegible, negativo o SKU ausente | Marcar «Por verificar». Conservar el último valor confirmado para consulta. Bloquear cambios de esa variante y revisar ventas que dependan de un saldo incierto. No rellenar con cero. |
| Cero confirmado | Agotar únicamente esa variante. Mantener la familia mientras haya otra variante vendible. Si alguna variante tiene estado desconocido, impedir el retiro automático de la familia. |
| Precio vacío o inválido | Conservar el precio publicado. Revisar el precio de forma independiente del stock. |
| Master inaccesible o lote antiguo | Pausar escrituras externas, mostrar la hora de la última lectura y solicitar una nueva validación. |
| Cambio manual | Pasar por el Visor con usuario, motivo y valor anterior. Si se detecta una edición directa en la hoja, invalidar la vista previa y conciliar antes de continuar. |

### Facturación y disponibilidad

**El estado «Facturado» de bodega no acredita por sí solo una salida en SYS.** Al 19 de diciembre había 63 pedidos marcados como facturados y 812 celdas STOCK vacías. Son datos de referencia históricos. Recontar al comenzar y conservar las diferencias.

- Reunir el kárdex de SYS, corte del archivo, factura y línea, pedido KINO, SKU, cantidad facturada, fecha de movimiento y devoluciones. No incluir datos de clientes en el repositorio.
- Para cada línea, distinguir «ya incluida en Master», «posterior al corte y pendiente», «parcial», «revertida» o «sin evidencia». Soportar varias facturas por pedido y entregas parciales. Registrar cada movimiento una sola vez.
- Si una salida ya forma parte del saldo confirmado, liberar solo las unidades correspondientes. Si está pendiente y comprobada, descontarla una sola vez del disponible. Ante duda, impedir la publicación automática y solicitar revisión. Nunca liberar todo por la hora de subida.
- **Disponible** = máximo entre 0 y STOCK confirmado menos unidades pendientes comprobadas. **Publicable** = máximo entre 0 y disponible menos reserva del canal. Aplicar estas fórmulas solo con conciliación suficiente. Una devolución ya incluida en Master tampoco se suma de nuevo.

**Ejemplo.** Master registra 10 y hay 2 unidades facturadas después del corte. Quedan 8 disponibles y se publican 5 en Poedagar con reserva 3. El siguiente corte registra 8 e incluye ambas unidades. Se retira el compromiso de 2 y se siguen publicando 5. Si dos tiendas comparten esas 8 unidades, definir cupos o reserva central antes de habilitar la segunda.

## 4. Módulos y límites

| Módulo | Responsabilidad y salida | Prueba de aceptación |
|---|---|---|
| Identidad de producto | Clave de comparación compartida entre carga, sincronización, búsqueda, fotos y canales | Una misma variante mantiene identidad en dos ciclos. Dos sufijos distintos siguen separados. |
| Importadores SYS y KYTE | Convertir archivos a propuestas con errores por fila. KYTE carece de permiso para escribir stock. | Cargar dos veces produce una sola propuesta efectiva y cero cambios desde KYTE. |
| Acceso a Master | Única operación de escritura del Visor, con control de versión, bloqueo por lote y relectura | Una caída después de escribir admite recuperación sin duplicar el cambio. |
| Pedidos y conciliación | Mantener la relación entre movimientos de SYS y cantidades pendientes por SKU | Factura parcial, devolución y repetición del lote mantienen el saldo correcto. |
| Disponibilidad y precios | Calcular las reglas una vez por variante y destino. Versionar reserva, multiplicador y redondeo. | La vista previa y la publicación coinciden con la misma versión. |
| Publicadores | Adaptadores independientes para Shopify, catálogo y Fotos. Guardar la operación por lote, destino, SKU y versión. | El fallo de un canal no repite los envíos correctos de otro. |
| Administración y seguimiento | Permisos, historial, alarmas y recordatorios de las 08:00 y 15:00 de Colombia | Un aviso pendiente se cierra solo con evidencia de la tarea correspondiente. |

Para crecer, añadir un adaptador con pruebas, permisos y configuración propios. Reutilizar la validación y el cálculo de disponibilidad. Empezar dentro del Visor y su base de datos, con una cola persistente de envíos pendientes. Separar procesos solo cuando las mediciones de volumen o demoras lo justifiquen.

## 5. Qué hacer con los nueve PR abiertos al inicio

Cada fila es una recomendación. La posibilidad técnica de fusionar no certifica que las reglas comerciales sean correctas. No fusionar en bloque.

| PR | Situación en la revisión | Decisión propuesta |
|---|---|---|
| [Visor #249](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/pull/249) | Recordatorios. Conflicto en AVANCES. | Conservar ambos historiales. Integrar aparte, después de conectar los avisos con resultados confirmados de SYS y Shopify. |
| [Visor #250](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/pull/250) | Quita el envío de Shopify desde V2. Conflicto en AVANCES. | Priorizar el aislamiento de pruebas. Verificar que V2 no sea el único emisor operativo antes de retirar esa función. Bloquear envíos también en servidor y credenciales. |
| [Visor #251](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/pull/251) | Lee Master y propone reserva 3. Conflictos en ARQUITECTURA y AVANCES. | Base de la única pantalla de Shopify. Alimentarla con disponibilidad conciliada, confirmar por variante y registrar resultados. |
| [Visor #252](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/pull/252) | Otra implementación de Shopify. KYTE escribe STOCK y la reserva predeterminada es 0. Conflictos documentales. | Recuperar comparación KYTE e historial útil. Excluir la escritura automática y el segundo motor de publicación. Cerrar como sustituido cuando se verifique la cobertura. |
| [Visor #273](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/pull/273) | Inventario de producción. GitHub permite la fusión en el corte revisado. | Corregir la consulta de SKU en Agotados. Dividir esquema, lectura comparativa y activación de escritura. Ensayar migración 057, permisos y restauración. Conservar #275. |
| [Visor #274](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/pull/274) | Inventario de V2. GitHub permite la fusión en el corte revisado. | Usar como ensayo aislado. Corregir espacios en SKU de Shopify y sustituir la liberación de compromisos basada solo en la hora de importación. Evitar copiar esta rama completa a producción. |
| [TABLASK #80](https://github.com/kinotracemaster-ux/TABLASK/pull/80) | Protege Master y cambia la ejecución automática. Permite hojas hijas y mantiene funciones de Shopify. | Probar como transición. Antes del cambio, identificar tareas que se detendrán. Bloquear por separado los envíos externos al transferir cada destino. |
| [TABLASK #78](https://github.com/kinotracemaster-ux/TABLASK/pull/78) | Botones de actualización por tienda con entrada de SYS. | Trasladar la selección por tienda al Visor. No habilitar otra ruta de actualización. Archivar tras probar la alternativa. |
| [TABLASK #72](https://github.com/kinotracemaster-ux/TABLASK/pull/72) | Conexión de tiendas adicionales. GitHub marca conflicto. | Diferir hasta validar el piloto. Reutilizar el requisito de conectar tiendas por separado en el Visor. |

**Dependencia técnica.** #251 y #252 proponen el mismo archivo de migración de Shopify con número 042. En producción ya existe [042_agotados.sql](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/blob/e83bb85ef610a9a10563dc26399a4623860df2dd/migrations/042_agotados.sql). Revisar cómo registra las migraciones el ejecutor, elegir un identificador libre para Shopify y ensayar en una copia. Nunca renombrar una migración ya aplicada. Recalcular conflictos tras cada integración.

## 6. Proceso de implementación y avance

Estados permitidos — Pendiente, En curso, Bloqueado, Verificado, Revertido. Solo marcar **Verificado** con prueba reproducible y evidencia. Los responsables son roles propuestos.

| Etapa | Estado al 21 dic | Responsable | Depende de | Condición de salida |
|---|---|---|---|---|
| 0 · Estabilizar referencias | Verificado para sincronización completa | Desarrollo | #275 | Cuatro ejecuciones sin falsas altas ni bajas. Mantener la prueba como requisito para los PR siguientes. |
| 1 · Respaldo y mapa de permisos | En curso | Operaciones | 0 | Copia reciente de base, Master y pedidos. Restauración ensayada fuera de producción. Identificar los emisores reales, tareas programadas y tiendas. |
| 2 · Aislar V2 | Pendiente | Desarrollo y Operaciones | 1 | Base, hoja y credenciales separadas. Cero escrituras reales desde V2. Ensayar #250 y componentes de #274. |
| 3 · Comparar inventario | Pendiente | Inventario | 2 | Ejecutar #273 en copia y después en modo de comparación. Clasificar vacíos y duplicados. Dos ciclos sin diferencias inexplicadas. |
| 4 · Conciliar facturas | Bloqueado por falta de movimientos SYS | Facturación | Puede comenzar junto con 1 | Informe por pedido y variante con corte comprobado. Ningún SKU del piloto sin evidencia. Resolver o aislar el resto. |
| 5 · Transferir escritura de Master | Pendiente | Operaciones | 3 y 4 para los SKU habilitados | Pausar otros escritores, probar #80 y activar el Visor. Una carga controlada y una repetición sin duplicados. |
| 6 · Pilotar Shopify Poedagar | Pendiente | Comercial y Desarrollo | 5 | Validar #251 unificado, piloto aprobado y lectura posterior de Shopify. Cero envíos de V2 y TABLASK al mismo destino. |
| 7 · Ampliar y retirar rutas | Pendiente | Dirección y Operaciones | 6 | Validar Fotos, alertas y luego Kino. Dos ciclos completos por canal y un día de operación supervisada antes de retirar la ruta anterior. |

### Lista de control para cambiar de sistema

- [ ] Registrar quién escribe hoy en Master, Shopi-Poe, Shopi-Kino, Shopify y Fotos. Incluir procesos automáticos y accesos manuales. Verificar si el modo automático de TABLASK está activo.
- [ ] Guardar la versión desplegada, configuración sin secretos, exportaciones y hora de corte. Probar restauración en una base separada y comparar conteos y saldos de control.
- [ ] Usar un lote pequeño de variantes aprobadas. Incluir stock 0, 1, 3, 4, vacío, repetido y cambio de mayúsculas. Probar las entradas inválidas únicamente en copia.
- [ ] Ejecutar la vista previa con los envíos deshabilitados. Comparar contra el sistema vigente y anotar excepciones. Obtener aprobación del responsable del canal.
- [ ] Pausar el emisor anterior, esperar a que terminen sus envíos y registrar el último lote. Confirmar que no queden trabajos pendientes capaces de reanudarse. Activar un solo emisor para el piloto.
- [ ] Releer el destino, contrastar unidades y precios con la vista previa, repetir el lote y comprobar que haya cero escrituras adicionales. Ampliar por tienda solo si coincide.
- [ ] Conservar el sistema anterior deshabilitado y recuperable durante la observación. Retirar credenciales obsoletas y documentar el cierre tras la aceptación.

### Cuándo detenerse y cómo volver atrás

**Detener el canal afectado** si dos emisores están activos, cambia una variante ajena al lote, una celda vacía produce un agotado, una factura se descuenta dos veces o la lectura final difiere del envío. Ante dudas sobre Master, suspender todos los envíos dependientes.

1. Bloquear nuevos envíos, conservar la cola y registrar lote, errores, hora y último estado comprobado.
2. Validar qué se escribió realmente. Si hubo ventas posteriores, conciliar sus movimientos antes de corregir saldos. Evitar restaurar una base completa sobre pedidos nuevos.
3. Volver a la versión compatible anterior con las escrituras apagadas. Si cambió el esquema, validar compatibilidad o aplicar la reparación ensayada en copia.
4. Corregir solo los SKU afectados con aprobación. Releer Master y el destino. Restablecer un único emisor y repetir el piloto antes de ampliar.

## 7. Registro vivo

Actualizar esta sección en cada PR del proyecto. Añadir una fila por cambio, incluso si se revierte. Registrar datos agregados y enlaces internos, nunca claves, archivos de clientes ni datos personales.

| Fecha Colombia | Etapa | Resultado | Evidencia | Siguiente acción |
|---|---|---|---|---|
| 19 dic 2026 | 1 | Respaldos de Railway, Master de producción y 63 pedidos en Drive. Restauración pendiente. | Railway VISOR KINO y copia Pedidos_bodega_2026-12-19_13-12 | Renovar y ensayar la restauración antes del cambio. |
| 21 dic 2026 | 0 | Corrección de mayúsculas desplegada. 6.983 leídos, 6.982 sin cambios, 1 desactivado por administrador, 0 altas y 0 bajas en cada ciclo. | [Visor #275](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/pull/275) · Railway, registros de las 11:11, 12:14, 13:17 y 14:20 | Conservar como referencia para regresión. |
| 21 dic 2026 | Diseño | Nueve propuestas clasificadas. Sin integración ni despliegue por este documento. | Sección 5 | Completar etapa 1 y solicitar el kárdex de etapa 4. |

**Plantilla para la próxima actualización**

- Fecha, módulo, responsable y estado anterior → nuevo estado
- PR, versión, entorno, identificador de lote y corte SYS
- SKU procesados, confirmados, bloqueados y reintentos pendientes
- Diferencias de stock y precio, facturas conciliadas y casos sin evidencia
- Prueba realizada, enlace a evidencia, decisión de continuar o revertir y próximo responsable

### Referencias del corte técnico

- [Visor MAIN · importación actual](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/blob/e83bb85ef610a9a10563dc26399a4623860df2dd/src/controllers/admin_inventory.php) — actualmente aplica datos al Visor antes de confirmar la escritura en la hoja.
- [Visor V2 · compromisos](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/blob/13224960b018b472a468baecc799b38605d6371a/src/services/StockCommit.php) — revisar el criterio de liberación antes de reutilizarlo.
- [TABLASK · programador](https://github.com/kinotracemaster-ux/TABLASK/blob/5b09373b37602625e9121195a892a27c8228bd8f/backend/scheduler.py) y [reserva #79](https://github.com/kinotracemaster-ux/TABLASK/pull/79) — verificar la configuración real por destino.
