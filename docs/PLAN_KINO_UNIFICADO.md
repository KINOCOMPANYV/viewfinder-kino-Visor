# KINO · Una aplicación para vender, contar y despachar

Propuesta para dirección y desarrollo · 22 de diciembre de 2026 · Versión 1.1

**Decisión central.** Conservar main como base de producción e incorporar por módulos las pantallas más completas de V2. Mantener un único pedido desde que el vendedor lo crea hasta que el cliente lo recibe. La Hoja master sigue siendo la referencia del stock por variante.

## 1. Qué cambia y qué se conserva

| Operación | Responsable | Efecto sobre STOCK en Master |
|---|---|---|
| Cargar existencias de SYS | Inventario autorizado | Actualiza cantidades absolutas después de validar el corte y las excepciones |
| Aprobar conteo físico | Supervisor autorizado | Única excepción a SYS. Sustituye el total del SKU con evidencia y respaldo |
| Importar KYTE | Equipo comercial | Solo compara. Bloquear la aplicación también en servidor, cargas antiguas y reintentos |
| Tomar, apartar, facturar, empacar o despachar | Ventas, facturación, bodega | Registra estados y reservas por separado. Ninguna etapa resta stock en Master |
| Reportar faltante o daño | Bodega | Crea una incidencia y solicita conteo. No cambia automáticamente stock ni fotos |
| Shopify y catálogo de fotos | Visor principal | Consumen datos verificados. Mantener controles actuales y la reserva web de tres por variante |

La restricción aplica a existencias. Ubicaciones, pedidos y clientes necesitan sus propios permisos de edición. Proteger la columna STOCK frente a cambios manuales ordinarios y revisar los accesos de integraciones. Registrar cualquier cambio ajeno al flujo. Mantener el mecanismo de recuperación como reversión de una operación identificada y aprobada, sin campo de ajuste libre.

## 2. Cuatro fases de migración con experiencia tipo KYTE

| Etapa | Trabajo concreto | Condición para avanzar |
|---|---|---|
| 1. Estilo y uso tipo KYTE | Adaptar el menú, Productos y Vender desde V2 con identidad KINO. Probar búsqueda, carrito, edición y resumen en celular y computador con datos de prueba | Completar la venta simulada descrita abajo sin perder filtros, carrito ni variante |
| 2. Inventario editable desde Admin | Agregar ubicación extra, filtros, captura de conteo y traslados desde la fila. Restringir KYTE a comparación antes de habilitar conteos reales | Piloto en dos estantes. Se encuentra el producto por ambos, se guarda la ubicación sin cambiar stock y se aprueba un conteo completo una sola vez |
| 3. Ventas y pedido único | Conectar las pantallas de la fase 1 al flujo real de Clientes, Vender, Pedidos, recibos y bodega con permisos y reservas | Probar pedido normal, faltante, última unidad, cancelación y despacho parcial sin volver a digitar |
| 4. Despacho y transición | Verificar empaque, guía y entrega. Habilitar por grupos. Pasar V2 a consulta y retirar duplicados cuando sea seguro | Un ciclo comercial y un corte de SYS conciliados. Mismos totales y pedidos abiertos. Dependencias migradas y regreso probado |

**Preparación común.** Respaldar base, Master, pedidos abiertos y configuración. Ensayar restauración aislada. Inventariar usuarios, roles, clientes, pedidos, imágenes, enlaces, migraciones y dependencias de V2. Separar datos reales de pruebas. Verificar que importar dos veces no duplique pedidos.

### Fase 1 · Cómo tiene que sentirse la aplicación

- **Navegación.** Menú lateral en computador y barra inferior en celular. Vender, Pedidos, Productos y Clientes siempre a un toque según permisos. En Productos, un administrador puede cambiar entre Catálogo e Inventario sin salir del buscador. Conservar la marca y colores KINO.
- **Vender.** Buscador fijo, filtros visibles y cambio entre lista y cuadrícula. Tocar la foto en Vender suma una unidad y muestra un contador. El botón Detalle abre la ficha. Usar controles − y + o escribir la cantidad directamente. Carrito a la derecha en computador y barra inferior con unidades y total en celular.
- **Inventario.** En esta vista tocar la foto solo la amplía. El modo activo debe verse en el encabezado para evitar agregar productos por accidente. Mantener el estante, los filtros y la posición al guardar o volver.
- **Pedidos.** Elegir cliente, ver subtotal y descuento permitido, revisar el resumen y confirmar una vez. Al editar un pedido recibido, reabrir el carrito con las líneas y observaciones anteriores. Reutilizar las pantallas de V2 y mantener las reglas de main.
- **Prueba de aceptación.** En móvil y computador buscar 312, seleccionar 312-2 y 312-3, cambiar la primera a tres unidades, elegir cliente, volver a Productos y regresar al carrito. Deben quedar dos variantes y cuatro unidades. Comparar pasos y tiempo frente a V2. Probar también sin ratón.

**Reglas de transición.** Crear ramas cortas desde main. Activar cada módulo con una opción de configuración independiente. Mantener un solo sistema que escriba en cada momento. La versión de pruebas debe usar copias aisladas. Conservar la identidad KINO y la facilidad de uso de KYTE.

- Antes de importar información de V2, identificar registros reales y mapear cada ID de origen a un ID único de destino. Comparar clientes, líneas, descuentos, pagos, estados y totales. Importar dos veces en la copia debe producir el mismo resultado. Evitar unir homónimos por nombre.
- Mantener los números históricos. Si se repiten, conservar el origen. Migrar solo lo necesario y dejar el resto en archivo consultable con acceso restringido.
- Verificar las referencias de Railway a las credenciales Shopify de V2 antes de retirar el servicio. Cambiarlas por credenciales administradas por el visor principal y probarlas. Nunca incluir secretos en GitHub.
- Ante errores, desactivar el módulo nuevo, conservar las operaciones ya registradas y conciliar las pendientes. Evitar restaurar una copia vieja sobre pedidos nuevos.

## 3. Conteo físico rápido por foto, variante y ubicación

### Fase 2 · Admin → Inventario → Buscar y editar

Buscar por código completo o parcial, nombre, marca o cualquier ubicación. Dar prioridad al código exacto. Filtrar por categoría, color, disponibilidad, sin ubicación, con ubicación extra, sin foto, sin contar y con diferencias. Permitir combinar filtros, limpiar con un toque y cambiar entre tabla y tarjetas. Los ejemplos siguientes son ilustrativos.

| Foto | Código y variante | Master | Ubicación principal ✎ | Ubicación extra ✎ | Acción |
|---|---|---:|---|---|---|
| Miniatura ampliable | 312-2 · Dorado | 12 | A-03 · 8 uds. | B-07 · 4 uds. | Contar · Trasladar |
| Miniatura ampliable | 312-3 · Plata | 5 | A-04 · 5 uds. | + Agregar | Contar |

**Edición directa.** Tocar el lápiz, buscar o escanear el estante, guardar con Enter o ✓ y avanzar sin recargar. Mostrar Guardando, Guardado o Reintentar en la misma fila. Cancelar conserva el valor anterior. Ante cambios simultáneos mostrar el conflicto. Mostrar las unidades por lugar solo cuando exista un reparto verificado, con fecha del último conteo.

**Dos columnas visibles y más ubicaciones cuando se necesiten.** Conservar UBICACION de Master como principal. Guardar las adicionales en una tabla del visor con una fila única por variante y ubicación. En «Ubicación extra» mostrar la segunda y un botón «+ otra» para las demás. El filtro por B-07 debe encontrar 312-2 una sola vez. Si se necesita consultar la segunda ubicación en la hoja, proyectar una columna UBICACION_EXTRA desde el visor tras validar los lectores. No duplicar filas de Master. Una sincronización normal de SYS o de la ubicación principal debe conservar los estantes adicionales.

**Separar tres operaciones.** Editar el nombre o asignar un estante cambia la ubicación. Trasladar dos unidades de A-03 a B-07 cambia el reparto de 8 + 4 a 6 + 6 y conserva 12 en Master. Contar permite capturar la cantidad directamente en la fila y abre la revisión si hay diferencia. Nunca sumar las ubicaciones a las 12 unidades de Master. Bloquear traslados con saldo insuficiente, estantes repetidos y eliminación de ubicaciones con saldo. Si SYS cambia el total y se desconoce el reparto, marcar «Por distribuir» sin inventar cantidades.

**Para alistar.** Mostrar primera y segunda ubicación en la tarjeta del pedido. Si se solicitan diez unidades con ocho en A-03 y cuatro en B-07, sugerir recoger ocho y dos respectivamente. Registrar lo encontrado por estante y conservar la cantidad pedida.

### Pantalla para celular

**Contar → Escanear estante → Escanear o buscar SKU → Confirmar foto y color → Ingresar unidades → Guardar y siguiente.**

Una tarjeta grande muestra foto ampliable, código completo, variante, ubicación y botones −1, +1, +5, cantidad directa y «Confirmar cero». Escanear el código de producto abre la tarjeta. Un modo separado de conteo por unidad suma uno por lectura con sonido, vibración y deshacer. La foto orienta y el SKU identifica. Una coincidencia visual nunca autoriza una actualización automática.

- Contar sin mostrar la cifra esperada al inicio. Mostrar progreso, pendientes y última captura guardada. Permitir pausar y reanudar. Si se pierde conexión, señalar «pendiente de sincronizar» y evitar duplicados al reconectar.
- Separar «sin contar», «cero confirmado», «sin etiqueta», «variante dudosa» y «dañado». Un artículo nuevo o sin código queda para identificación. No crear productos ni asumir cero automáticamente.
- Una sesión por zona con responsable y hora de corte. Evitar movimientos durante el conteo del estante. Si entra o sale mercancía, registrar el movimiento y exigir recuento del SKU afectado.
- Contar todas las ubicaciones del SKU, incluidas cajas de alistamiento. Definir previamente si SYS conserva en existencias unidades separadas, facturadas, dañadas o en devolución. No sumar dos veces la misma unidad. Si la cobertura es parcial, guardar el conteo sin reemplazar el total.

### Aprobación y conciliación

1. Al abrir, guardar stock original, SKU, ubicaciones, fecha y hora de corte en Colombia. Cada captura conserva usuario, ubicación, unidades y un identificador irrepetible.
2. Consolidar por SKU. Si hay diferencia, pedir segundo conteo y motivo. El supervisor ve foto, cifra anterior, total contado, diferencia y evidencia. Puede aprobar por lote las líneas verificadas y separar las dudosas.
3. Antes de aplicar, releer Master por código. Si cambió la cantidad, el corte o las ubicaciones, detener esa línea. Bloquear códigos repetidos, fórmulas y datos ilegibles. Un vacío requiere verificación explícita antes de asignar una primera cifra.
4. Guardar respaldo descargable. Usar la misma exclusión de cargas que SYS. Escribir solo STOCK de líneas aprobadas, releer y luego actualizar el visor. Un error incierto queda pendiente de comprobación. Reintentar nunca suma ni duplica. Si se revierte, verificar que nadie hizo un cambio posterior y registrar la reversión.
5. Generar un listado de diferencias para el responsable de SYS. Mientras no quede conciliado, todo archivo anterior se omite y uno posterior contradictorio se aparta para revisión. Un corte más reciente por sí solo no demuestra que SYS incorporó el ajuste. Si hubo ventas intermedias, conciliar documentos y movimientos antes de aceptar el nuevo saldo. Sin evidencia suficiente, revisión manual. No congelar los otros códigos.
6. Conservar el flujo de publicación independiente. Un conteo no dispara cambios masivos en Shopify ni en Google Fotos.

**Ejemplo ilustrativo.** Master indica 12 de 312-2. El estante A tiene 7 y el B tiene 3. Guardar 7 en A no cambia Master. Tras completar B, comprobar que no hay más ubicaciones ni movimientos y confirmar el segundo conteo, el supervisor aprueba 10. Se guarda el ajuste de −2. Un SYS que vuelva a decir 12 queda en revisión hasta explicar la diferencia. La variante 312-3 permanece intacta.

### Prueba mínima de aceptación

| Caso | Resultado esperado |
|---|---|
| SKU repetido, sin etiqueta, variante parecida o ubicación omitida | Registro para revisión, cero escrituras |
| Confirmar cero frente a saltar tarjeta | Solo el cero explícito y aprobado puede publicarse |
| Dos personas, reintento o conexión interrumpida | Un único resultado por operación. Ninguna cantidad duplicada |
| Venta, traslado o carga SYS durante el conteo | Invalidar línea afectada y volver a contar |
| SYS desactualizado o reciente sin conciliar | Mantener el ajuste y explicar la excepción |
| Google no responde al guardar | Releer antes de reintentar y no declarar éxito sin confirmación |

## 4. Toma de pedidos

**Vendedor.** Buscar cliente por nombre o teléfono, repetir último pedido o pegar una lista de WhatsApp. Mostrar una fila por variante con foto, SKU, cantidad, precio y subtotal. Marcar ambigüedades y agotados antes de confirmar. Conservar el borrador si se cierra el navegador. Ofrecer cuadrícula, lista y filtros por varias categorías.

**Cliente.** Enviar un resumen con referencias, cantidades, descuento, envío, anticipo y saldo. Registrar aceptación. Cambios de precio excepcionales requieren permiso y motivo. Un artículo sin registrar queda en cotización hasta asignarle SKU. Proteger enlaces con vencimiento y limitar datos visibles.

**Disponibilidad.** Reservar al confirmar, con plazo de vencimiento propuesto y visible. Volver a verificar al guardar para que dos vendedores no comprometan la última unidad. Una reserva es un compromiso comercial independiente del stock físico. Al facturar, mantenerla pendiente de conciliación hasta confirmar que SYS refleja el movimiento. No liberar por el mero paso del tiempo una reserva ya facturada. Si el saldo es ambiguo, pedir verificación antes de volver a ofrecer esa unidad. No restar de nuevo la reserva web de Shopify.

## 5. Alistamiento y despacho

| Paso | Pantalla y control |
|---|---|
| Recibido | Asignar vendedor y responsable. Alertar posibles duplicados de pedidos importados |
| Confirmado | Validar datos, dirección, ciudad, transportadora, forma de pago y promesa de despacho |
| En alistamiento | Ordenar por recorrido de bodega. Escanear ubicación y variante, mostrar foto y progreso. Diferenciar unidades pedidas de las encontradas |
| Con novedad | Reportar faltante, daño o cambio de variante. Ofrecer sustitución, espera o envío parcial con autorización registrada |
| Empacado | Segundo escaneo por caja. Impedir variantes incorrectas, excesos y faltantes sin resolver. Etiqueta con pedido y número de paquete |
| Listo para despacho | Verificar factura, saldo o crédito autorizado, dirección, peso, paquetes, transportadora y guía |
| Despachado | Registrar entrega física a la transportadora, hora y responsable. Generar mensaje de seguimiento para WhatsApp. Crear una guía no equivale a entregar el paquete |
| Entregado o devuelto | Registrar comprobante o incidencia. Inspeccionar devoluciones antes de reincorporarlas mediante SYS o conteo aprobado |

Cada pedido puede tener varias cajas y despachos parciales. Vincular las cantidades a cada envío. Ejemplo: si se pidieron 10 y se enviaron 8, la guía cubre 8 y las otras 2 siguen pendientes. No cerrar el pedido completo ni duplicar la factura. Mantener separados el estado logístico, el pago y la facturación.

## 6. Mejoras que vale la pena medir

| Prioridad | Mejora | Medición |
|---|---|---|
| Alta | Bandeja diaria por responsable con excepciones y antigüedad | Faltantes pendientes, ajustes sin conciliar y pedidos vencidos |
| Alta | Etiquetas con código de barras por variante y QR por ubicación | Minutos por 100 variantes y porcentaje con diferencia al recontar |
| Alta | Pedido único y verificación antes de empacar | Tiempo desde confirmación hasta guía, errores por cada 100 despachos |
| Media | Historial por cliente, recompra, favoritos y cotización a pedido | Tiempo de toma de pedido y porcentaje de cotizaciones aceptadas |
| Media | Alertas de reposición por rotación y existencias confirmadas | Días sin existencias de las referencias más vendidas |

Tomar una semana de referencia antes de fijar metas de rapidez. Para autorizar el piloto exigir cero escrituras sin aprobación, cero descuentos dobles y trazabilidad de todos los ajustes.

## 7. Primer encargo para Claude

Preparar desde main un PR acotado de fase 1 con navegación tipo KYTE y el recorrido Productos → Vender → Carrito → Pedido de prueba. Reutilizar #144, #145, #226–228 y #230–232. Incluir el acceso a Inventario con tabla, fotos y dos columnas de ubicación en modo demostración. Entregar capturas en celular y computador, prueba de cuatro unidades y mecanismo para desactivar la vista. Sin escrituras reales.

En la fase 2 conectar la edición de ubicaciones y los conteos. Probar filtros, segunda ubicación, traslado, conteo parcial y corte de SYS. Separar la restricción de KYTE a comparación en servidor y pantalla, incluyendo cargas previas. Probar en copia y habilitar escritura de conteos solo después de validar el piloto. No fusionar V2 completa ni tocar producción durante el desarrollo.

## 8. Qué haría un responsable de operaciones antes de pedir más desarrollo

**Primero mediría dónde se pierde una venta, un minuto o una unidad.** Seguir diez pedidos reales desde WhatsApp hasta la entrega. Incluir uno con faltante, uno parcial y una devolución. Registrar esperas, veces que se vuelve a escribir un dato y motivo de cada corrección. Observar el trabajo real junto a un vendedor y un alistador. Eliminar un paso redundante antes de automatizarlo.

### Prioridad 1 · Evitar errores costosos

| Oportunidad | Acción y responsable | Cómo verificarla |
|---|---|---|
| Cantidad vendible por canal | Inventario define por variante qué está físicamente, qué está comprometido, qué está bloqueado y qué se puede prometer. Mostrar fecha de última actualización. Si la información está vencida, pedir verificación para las últimas unidades | Dos vendedores intentan confirmar la última unidad. Solo uno la obtiene. Una reserva de seguridad no se resta dos veces |
| Recepción de mercancía | Bodega compara unidades esperadas, recibidas, con daño y reubicadas. Registrar diferencia por proveedor y foto de evidencia. SYS da la entrada oficial. Evitar sumar de nuevo lo recibido desde el visor | Recepción parcial seguida de carga SYS sin duplicación |
| Exactitud por ubicación | Clasificar variantes por ventas, valor y frecuencia de error. Contar primero referencias de alto movimiento y diferencias repetidas. Acercar las más vendidas al empaque y separar colores fáciles de confundir | Medir exactitud del primer conteo y minutos de recorrido. El recuento no debe maquillar el primer resultado |
| Calidad del catálogo | Catálogo revisa a diario tres listas separadas. Disponible sin publicación, publicado sin disponibilidad y variante con foto o precio dudoso. Respetar exclusiones intencionales. Confirmar cada canal con evidencia, marcar como desconocido si no hay lectura real | Comprobar un modelo con tres colores, uno agotado. Los otros dos permanecen visibles. Medir tiempo desde ingreso a publicación |
| Control de pedidos | El sistema guarda un identificador de origen por pedido y detecta posibles duplicados de WhatsApp, tienda y vendedor. Mostrar coincidencias para revisión humana | Reenviar el mismo mensaje no crea otra venta. Un cliente puede repetir una compra legítima |

### Prioridad 2 · Recuperar ventas y margen

- **Demanda perdida.** Registrar SKU, unidades solicitadas y no atendidas, motivo y sustituto aceptado desde la misma línea del pedido. Incluir búsquedas sin resultado. Separar demanda no satisfecha de ventas cobradas. Ofrecer avisos de reposición con permiso del cliente.
- **Compra inteligente.** Calcular punto de reposición = demanda diaria estimada × días reales de entrega del proveedor + reserva de seguridad. Considerar existencias utilizables y compras confirmadas en tránsito. Distinguir días sin oferta de días sin interés. Empezar con sugerencias, sin órdenes automáticas.
- **Rentabilidad por pedido.** Antes de conceder un descuento mostrar venta neta menos costo de mercancía, comisiones, empaque y flete asumido. Ocultar costos a quien no corresponda. Si falta un dato, señalar margen sin verificar. Medir devoluciones, reenvíos y descuentos por separado.
- **Catálogos por cliente.** Generar enlaces de mayorista o detalle con precios autorizados, carrito recuperable y vigencia. Usar un mismo registro del producto y evitar copias por canal. Volver a validar al confirmar. Nunca incluir costo interno en el enlace público.
- **Recuperar cotizaciones.** Cada cotización guarda responsable, fecha de seguimiento y razón de pérdida. Sugerir sustitutos disponibles de precio y estilo parecidos. El vendedor y el cliente autorizan cualquier cambio de variante.

### Prioridad 3 · Mejorar capacidad y cumplimiento

- **Hora límite por transportadora.** Ordenar la cola por hora prometida, duración estimada de preparación y recogida. Si faltan 30 minutos y un pedido tiene una incidencia, asignar responsable y mostrar el motivo. Confirmar retiro real mediante manifiesto de paquetes.
- **Preparación agrupada.** Cuando haya volumen, probar recoger varios pedidos en un recorrido con una canasta identificada por pedido. Escanear producto y canasta. Comparar contra el método actual y detener si aumentan los errores.
- **Devoluciones y garantías.** Asignar número de caso vinculado a variante, proveedor, venta y paquete. Separar físicamente la mercancía en evaluación. Clasificar motivo, costo y resolución. Los daños repetidos orientan compras y control de proveedor.
- **Continuidad.** Designar responsable y suplente por proceso. Probar cómo seguir operando si falla internet o Google. Guardar borradores locales con identificador, prohibir confirmar stock desactualizado y reconciliar al volver. Ensayar restauración en copia.
- **Control de accesos.** Una cuenta por persona, permisos por tarea, recuperación por correo y registro de cambios. Permitir trabajo diario sin pedir la clave en cada paso. Reservar la aprobación adicional para ajustes, cancelaciones sensibles y descuentos excepcionales.

### Tablero de dirección propuesto

| Indicador | Cálculo | Decisión |
|---|---|---|
| Pedidos completos a tiempo | Entregados completos en la fecha prometida o antes / pedidos que debían entregarse, incluidos vencidos sin entregar | Revisar inventario, bodega o transportadora según causa |
| Demanda atendida al primer intento | Unidades originales atendidas en primer despacho / unidades solicitadas válidas | Reponer variantes, revisar sustituciones |
| Exactitud de inventario | SKU y ubicación sin diferencia al primer conteo / combinaciones contadas con saldo comparable | Investigar estantes y procesos con errores |
| Cobertura del catálogo | Variantes vendibles y autorizadas correctamente publicadas / variantes vendibles autorizadas para ese canal | Priorizar fotos y fichas que bloquean ventas |
| Tiempo de pedido | Mediana y percentil 90 desde confirmación hasta entrega a transportadora | Corregir esperas y cuellos de botella |
| Costo de errores | Fletes repetidos + empaque adicional + tiempo de corrección + pérdida de producto | Elegir la mejora con mayor impacto económico |

Mostrar también las cantidades excluidas por datos faltantes. Evitar puntuar a vendedores o alistadores solo por velocidad. Revisar semanalmente una causa repetida, elegir una acción y medir si la semana siguiente mejora sin empeorar la calidad.

### Piloto recomendado de 30 días

1. **Semana 1.** Validar la navegación y venta simulada tipo KYTE. Medir diez pedidos, revisar las diferencias de códigos y cortes de SYS, separar las causas del inventario dudoso. Definir responsables y obtener la línea de base.
2. **Semana 2.** Probar dos estantes con 30 variantes y dos personas. Incluir ubicaciones múltiples, cero, daño y movimiento durante conteo. Revisar el catálogo de las mismas variantes.
3. **Semana 3.** Probar pedido único, reserva, escaneo de empaque, faltante y despacho parcial con un vendedor y un alistador. Medir tiempos y errores.
4. **Semana 4.** Comparar resultados, ensayar recuperación y decidir ampliación. Priorizar mejoras por beneficio mensual estimado frente al costo de implantación. Ninguna fecha obliga a habilitar escrituras sin validación.

**Dejar para después** el reconocimiento automático de relojes por imagen, las compras automáticas, una aplicación móvil independiente y la automatización masiva de mensajes. Primero demostrar que los códigos, cantidades y estados son confiables.

## Evidencia del proyecto

- [Flujo de cargas en main](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/blob/c573a4f1d9bcf12fb77c6b0f1cba071bda94eea2/src/services/InventoryLoad.php) y [pedido de bodega](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/blob/c573a4f1d9bcf12fb77c6b0f1cba071bda94eea2/src/controllers/warehouse_orders.php).
- [Reglas de stock de V2](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/blob/v2/src/helpers.php), [Vender](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/pull/230) y [avances de V2](https://github.com/KINOCOMPANYV/viewfinder-kino-Visor/blob/v2/docs/AVANCES.md).
- El último diagnóstico de producción del 22 de diciembre mostró 189 códigos exclusivos de cada lado, 737 sin dato confiable y un duplicado. Comparar SKU originales y normalizados antes de crear o eliminar registros. Los 1.594 candidatos a retiro de fotos requieren revisión aparte. No prueban el estado real del álbum.

## Avance

| Fecha | Fase | Estado |
|---|---|---|
| 22/12/2026 | 1 | PR #281 fusionado en main. Vender, Productos, Pedidos, Clientes e Inventario de demostración tras `KINO_KYTE` / `KINO_KYTE_INVENTARIO`. Falta: validación con usuarios y datos reales y comparar contra V2. Ver `docs/AUDITORIA_KYTE_F1.md` |
| 22/12/2026 | 2 | PR de fase 2 abierto, sin fusionar. Buscador con filtros, ubicación principal (Master) y extras con cantidad, traslados, conteo desde celular sin señal, revisión con segundo conteo y motivo, aprobación → carga CONT con respaldo y reversión, conciliación con SYS, historial. KYTE bloqueado en servidor, pantalla y cargas previas. Escritura de conteos apagada hasta el piloto (`KINO_CONTEO_APLICAR=1`). Falta: piloto en dos estantes con datos reales. Ver `docs/AUDITORIA_KYTE_F2.md` |
| 23/12/2026 | 3 | PR abierto, sin fusionar y apagado (`KINO_KYTE_PEDIDOS`). Vendedores, clientes, pedidos, reservas, bodega y despacho parcial. Falta piloto. Ver `docs/AUDITORIA_KYTE_F3.md` |
| — | 4 | Sin empezar |
