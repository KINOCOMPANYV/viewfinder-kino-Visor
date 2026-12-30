# Arquitectura — Viewfinder Kino Visor

Resumen pensado para orientarse rápido (humanos y agentes) sin leer todo el código.

## Stack y despliegue
- PHP 8.2 + Apache (`Dockerfile`), MySQL de Railway (`MYSQL_URL`). Deploy automático desde `main`.
- Al arrancar el contenedor: `php migrate.php` aplica `migrations/*.sql` pendientes (tabla `migrations`).
- Luego, en segundo plano, `scripts/sync_loop.sh`: **sincronización automática** al arrancar (cada deploy) y cada
  `SYNC_INTERVAL_MINUTES` (60): `php scripts/cli_sync.php carpetas` (solo BD, carpetas ocultas), `hoja` y después `portadas` (los mismos controladores que los
  botones del admin). Cada vuelta corre también `respaldobd` (copia completa de MySQL `visor-mysql-AAAA-MM-DD.sql.gz` a la misma carpeta de Drive, desde `BACKUP_DB_HOUR`=3 h Colombia, deja los últimos `BACKUP_KEEP`=14; PHP puro en `src/services/DbBackup.php`, sin datos de `google_tokens` ni cachés; restauración de prueba: `scripts/restore_backup.php`, ver `docs/RESPALDOS.md`) y `pedidos` (copia diaria de Pedidos bodega en Drive, solo desde las `PEDIDOS_BACKUP_HOUR`=22 h Colombia y si hoy no hay copia). Tras `portadas`, `revision` (`src/services/SystemReview.php`, migración 053 `system_reviews`): en las horas de `REVISION_HORAS` (7,14 Colombia), una vez por franja, asegura hoja + portadas (las salta si terminaron bien hace < 15 min) y guarda un informe (Drive, `sync_status`, `app_errors` nuevos, productos públicos) que muestra Admin → Registro; `/api/estado-sistema` da solo números. Aparte, cada 5 min, `imagenes` (búsqueda por foto). Además, cada `SYNC_QUICK_MINUTES` (10; 0 la apaga) `cli_sync.php rapido`: baja la hoja y compara md5 con `app_settings.sheet_csv_hash` (si cambió: respalda la hoja en Drive con `SheetBackup` → carpeta «Respaldos Hoja master (visor)», CSV, deja `HOJA_BACKUP_KEEP`=200; corre `hoja` y luego `portadas`, y repite hasta 3 veces si el visor la escribió mientras tanto; candado `vf_rapido` = una sola a la vez). `SheetWriter` (subir SYS/KYTE, Crear, Ubicación) respalda ANTES de escribir (cambios >5 celdas: sin respaldo no escribe) y lanza `rapido` en segundo plano (`SheetBackup::requestSync`); pregunta a Drive `changes.list` desde `app_settings.drive_changes_token` y solo si algún cambio toca un id de `drive_index` (o un hijo de sus carpetas) corre `portadas`. El token/huella solo avanzan si el paso terminó bien (`sync_status`); si el candado `vf_sync` está ocupado se salta la vuelta. `AUTO_SYNC=0` la apaga. El resultado sale en los logs de Railway.
- Config: `config/database.php` (`env()`, `getDB()` singleton PDO), `config/app.php` (constantes, `APP_VERSION` para cache-busting).
  La clave del admin se comprueba solo al entrar (`adminPasswordMatches`); nada de bcrypt en cada petición (costaba ~60 ms).
- Variables clave: `GOOGLE_DRIVE_FOLDER_ID` (carpeta raíz de fotos), `GOOGLE_CLIENT_ID/SECRET/REDIRECT_URI`,
  `GOOGLE_SHEET_ID`, `CRON_SECRET`, `WEBHOOK_SHEETS_SECRET`, `ADMIN_USER/ADMIN_PASSWORD(_HASH)`.

## Rutas (`index.php`)
| Ruta | Archivo | Qué hace |
|---|---|---|
| `/` (sin parámetros) | `templates/client/welcome.php` | **Bienvenida**: logo y accesos a `/catalogo` y `/entrar`; CSS, SVG y JS en línea (una petición + logo), sin base ni Drive. Sin JS funciona; respeta movimiento reducido; `.lite` quita efectos en equipos lentos. Fondo animado suave del catálogo (inicio, buscar, carpeta, ficha): `templates/partials/ambient_bg.php` + bloque `.k-amb` en style.css (solo oscuro) |
| `/catalogo` (antes `/`; también `/?page=…`) | `templates/client/landing.php` | Carpetas de primer nivel (abren `/carpeta/{id}`, foto de portada en la misma consulta) + "Productos recientes" (60 referencias/página con LIMIT en MySQL, una tarjeta por código) |
| `/buscar` (`?q=`, `?ajax=1`) | `src/controllers/search.php` | Una tarjeta por código (60/página, sin variantes; orden: exacto con/sin "M" vía `skuExactForms()`, empieza por, resto), multi-código, carpetas de `drive_index` (por nombre o código; si el código existe, van tras su tarjeta). `?album=ID` (viejo) redirige a `/carpeta/ID` |
| `/producto/{sku}` | `src/controllers/product.php` | Ficha; galería se carga por JS desde `/api/media/{sku}`. Si no hay producto pero es el nombre de un archivo indexado, redirige a su carpeta |
| `/carpeta/{id}` | `src/controllers/folder_view.php` | Lista una carpeta (índice local; Drive en vivo solo si no está indexada). Cada foto enlaza a `/producto/{matched_sku}` solo si ese producto es visible; si no, a la foto en grande |
| `/og/{fileId}.jpg` | `src/controllers/og_image.php` | Foto de vista previa para WhatsApp (og:image), ver "Compartir por WhatsApp" |
| `/novedades` (`?dias=7\|30\|90`) | `src/controllers/news.php` | **Novedades** (etapa H): archivos visibles con `drive_index.first_seen_at` en el periodo, marcables para Mi selección. El inicio muestra un enlace si llegó algo en 7 días |
| `/c/{código}` (+ `POST /c/crear`, `/c/{código}/actualizar`, `/c/{código}/desactivar[?activar=1]`) | `src/controllers/shared_catalog.php` | **Catálogo por enlace** (etapa I): página pública liviana con las fotos en orden, código bajo cada una, contacto opcional y vista previa de WhatsApp. Si una foto se borró u ocultó, muestra la portada actual del código. Se crea/gestiona desde Mi selección; quien lo creó guarda el token en `localStorage` `kinoLinks` (cabecera `X-Manage-Token`). Desactivado = 410 |
| `/vender` (`?v=vender\|productos\|pedidos\|clientes`, `&modo=inventario` admin) y `GET /api/vender` | `templates/client/vender.php`, `assets/js/vender.js`, `assets/css/vender.css`, `src/controllers/api_vender.php` | Plan unificado fase 1, **demostración**: apagado salvo `KINO_KYTE=1` (inventario además `KINO_KYTE_INVENTARIO=1`). Siempre pide sesión (admin o empleado). Sin búsqueda ni categoría única, `api_vender.php` ordena por categoría (`grouped`) y `vender.js` pone encabezados; la búsqueda se comparte entre las tres listas (`sessionStorage kinoBusqueda`) y un ítem del carrito sin precio lo toma al recargar (`skus=`). En Vender la cuadrícula (`.ky-sell`) agrega como en v2: tocar la foto suma 1 y la cantidad (🗑/−, número, +) queda sobre la foto; la vista de lista conserva «Agregar». Carrito, pedidos y clientes en `localStorage kinoDemo*`. El modo inventario (fase 2) es real: `api_vender.php` agrega `locs`/`porDistribuir` y filtros `ubic`, `color`, `conteo`, `dif`. Ver `docs/AUDITORIA_KYTE_F1.md` |
| `/entrar`, `/salir`, `/hoy`, `/mi-clave`, `/admin/usuarios` | `src/controllers/admin_login.php`, `admin_users.php`, `my_password.php`, `src/services/Users.php`; `templates/admin/login.php`, `hoy.php` | **Un usuario por empleado** (migración 049). Una sola entrada para admin y empleados (`/admin/login` y `/vender/entrar` son alias). `Users::PERMS` es la única lista de permisos (052, como KYTE: `admin` = todos los de la lista, `mobile`, `see`, `others`, `discount` + `max_disc`, `products` → `/admin/products` y `/active`, `inventory` → `/admin/products` y `/stock`, `edit`, `invoice` (también cartera), `cancel`; secciones en `Users::GROUPS`, básicos al crear en `Users::DEFAULT_ON`); sin `mobile` solo se entra en equipos de `trusted_devices` (cookie `kino_equipo`, solo la huella; se autorizan en Admin → Usuarios); en rutas se usa `requireAdmin()` o `requirePerm('…')`, y `userCan()`, `staffUser()`, `currentUser()`, `userName()` en el resto. No depende de `KINO_KYTE_PEDIDOS`. Un empleado siempre ve el menú nuevo, filtrado (`partials/header.php`). «Recordarme» = cookie `kino_user` + `user_devices` (solo la huella; 180 días, se renueva al recuperar la sesión: `Users::renew()`); cambiar la clave o desactivar cierra todo. El admin de Railway: cookie `kino_admin` (vence + HMAC con la clave del admin, 180 días con renovación; `restoreAdminSession()`); el último usuario se recuerda en el navegador (`assets/js/login_memory.js`). En Pedidos bodega valen los permisos del usuario; sin usuario, la clave de bodega sigue igual. `warehouse_orders.invoiced_by` = quién marcó «Facturado» |
| `/api/pedidos` (y `/vender` real) | `api_pedidos.php`, `src/services/Orders.php`, `Users.php`, `OrderAvailability.php`, `assets/js/vender_pedidos.js` | Fase 3, apagada salvo `KINO_KYTE=1`, `KINO_KYTE_PEDIDOS=1` y `PEDIDOS_CLAVE`. Permisos por vendedor (047: `can_edit`, `can_cancel`, `can_invoice`, `max_disc`). Conciliar exige carga SYS «aplicada»; esa carga no se revierte sin «Deshacer conciliación». 048: `can_others` (pedidos ajenos), `stock_commits.load_id`. Migración 046: `users`, `customers`, `orders`, `order_lines`, `order_history` (`op_id` único), `stock_commits`, `order_shipments`. Confirmar bloquea las variantes y crea reserva + fila en `warehouse_orders` en una transacción; nunca escribe STOCK. Ver `docs/AUDITORIA_KYTE_F3.md` |
| `/clientes`, `/clientes/{id}` | `src/controllers/customers.php`, `src/services/Customers.php`, `templates/admin/customers.php` | Con sesión y diseño nuevo. Fichas (crear/editar: «alistar y editar» o «facturar»; misma tabla `customers` de los pedidos) y cartera manual (`balance`, `debt_since`, `customer_balance_log`; la cambia quien tiene `credit`). Tarjeta «Cobros vencidos» en Hoy |
| `/pedido-recibo?id=` | `src/controllers/order_receipt.php`, `templates/client/order_receipt.php` | Recibo imprimible (no es factura); con pedidos reales encendidos y la regla de `Orders::get` |
| `/api/inventario`, `/inventario/contar`, `/inventario/conteos` | `src/controllers/api_inventario.php`, `inventory_count.php`, `src/services/InventoryLocations.php`, `InventoryCount.php`, `assets/js/inventario_contar.js` | Fase 2 (permiso de inventario + `KINO_KYTE_INVENTARIO=1`). Tablas (migración 045): `inventory_locations` (una fila por SKU y estante, `qty` NULL = sin verificar, `version` para conflictos), `inventory_moves` (historial; `op_id` único = sin duplicados), `inventory_counts` / `_lines` / `_items`. La principal se escribe con `SheetWriter::writeColumns(UBICACION)`. Aprobar un conteo crea una carga `CONT` con `InventoryLoad::previewItems()`; aplicar/revertir es el de SYS. `InventoryLoad::canApply()`: SYS siempre, CONT con `KINO_CONTEO_APLICAR=1`, KYTE nunca. `countHolds()` frena un SYS posterior distinto hasta conciliar. Ver `docs/AUDITORIA_KYTE_F2.md` |
| `/mi-seleccion` | `templates/client/my_selection.php` + `assets/js/my_selection.js` | **Mi selección**: lo marcado en todo el visor (y lo que se pasa desde Enviar catálogo) en una lista: orden, quitar, "dejar 1 foto por código", estado por foto (lista / bajando / en una tanda / no bajó + 🔁 reintentar) y repetir la última tanda. Todo en el dispositivo (`localStorage` `kinoWaSel` de `wa_batch.js`, API `window.KinoWaBatch`). **Catálogos guardados** (etapa E): `localStorage` `kinoCatalogs` (guardar como, abrir = reemplaza la selección, actualizar, duplicar, renombrar, borrar); `POST /api/fotos-vigentes` (ids → los que siguen visibles en `drive_index`) marca las fotos que ya no están. **Cómo salen las fotos** (etapa F): foto sola o con su código en una franja blanca abajo (`withCode()` en `wa_batch.js`, canvas en el celular, preferencia `kinoWaLabel`), con vista previa; aplica a ⬇️ Descargar (barra y botón «Descargar todas», `KinoWaBatch.download()`) y Enviar por tandas |
| `/catalogo-pdf` (`?desde=lista` = lista de `sessionStorage kinoPdfSrc`; `?desde=filtro&q=&marca[]=&carpeta[]=&cat[]=&pmin=&pmax=` = catálogo filtrado: «🔎 Armar con filtros» (plegado por defecto; abierto con `?desde=filtro` o sin fotos; misma `filter_bar.php` con `$filterTarget`) pide `GET /catalogo-pdf/lista` (JSON, `catalogPdfItems()`: portada de cada producto visible que cumple, hasta 300; con el nombre exacto de un archivo, esa foto), la guarda en `sessionStorage kinoPdfFiltro` y recarga; «📄 Catálogo PDF con esto / de esta carpeta» en la barra de filtros lleva aquí) | `templates/client/catalog_pdf.php` + `assets/js/catalog_pdf.js` + `assets/js/pdf_shared.js` (fotos, texto, nombre del archivo editable, compartir/descargar; también lo usa `/lista-pedido`) + `assets/vendor/jspdf-4.2.1.umd.min.js` | **Catálogo en PDF** (plan `docs/PLAN_PDF.md`, P1): lo marcado (`kinoWaSel`, máx. 300) con su código y un texto opcional por código (`localStorage kinoPdfTexts`); título, subtítulo, pie de catálogo, colores primario/secundario y 1/2/4/6/9 fotos por página (`kinoPdfOpts`; 1 = foto grande a toda la página), logo del usuario (`kinoPdfLogo`, PNG ≤ 400 px) y botón «Abrir foto» bajo cada foto con enlace a `drive.google.com/file/d/{id}/view` (`kinoPdfOpts.open`, activado por defecto; la dirección no se imprime) y subtítulos de sección antes de una foto (`kinoPdfHeads`, por id de foto; empiezan fila nueva y se reserva su alto en cada página). **Precios** (2026-11-25): casilla «Con precio» (`kinoPdfOpts.price`), «Usar el precio del visor» (`kinoPdfOpts.visor`, por defecto sí; apagada solo salen los escritos a mano), precio por código editable (`kinoPdfPrices`, pesos; sin cambio = el de `/api/precios`), total en pantalla y, si `kinoPdfOpts.total`, «Total N referencias» en la última página (un precio por código; ajuste en % redondeado a $100). El PDF (A4) se arma en el dispositivo con jsPDF; fotos de `/enviar-catalogo/foto/{id}` reducidas a JPEG. Al generar se abre el **Previo** (`#cpPv`, pdf.js de `assets/vendor/pdfjs`, como `/lista-pedido`; botón «👁 Previo» para reabrir). Compartir (Web Share) o Descargar. Nada se envía al servidor. Entradas: «📄 PDF» en la barra de `wa_batch.js` y «📄 Crear catálogo PDF» en Mi selección (usan la selección); el enlace `/c/…`, Enviar catálogo y cada catálogo guardado dejan su lista en `kinoPdfSrc` y abren `?desde=lista` (no tocan la selección; el nombre del catálogo pasa a ser el título) |
| `/enviar-catalogo` | `templates/client/catalog_send.php` + `src/controllers/catalog_send.php` | **Enviar catálogo por lista** (botón en el encabezado público): se pega un texto (o «📷 Leer lista de una foto»: `assets/js/list_ocr.js` lee la foto en el dispositivo con Tesseract de `assets/vendor/tesseract`, idioma `eng`, worker sin blob para que el núcleo halle su `.wasm`; el `.htaccess` de esa carpeta da tipo a `.wasm` y sirve el `.gz` sin Content-Encoding), `POST /enviar-catalogo/extraer` saca los códigos visibles (si uno no existe tal cual, `catalogSendOcrKey()` prueba B→8, O/D/Q→0, I/L→1, S→5, Z→2, G→6 y lo usa solo si da un único código; la respuesta trae `corrected`) y sus fotos (`filesForSku`, portada primero) y se muestran en una galería (tocar = marcar). Las marcadas se guardan en el celular (descargas; iPhone vía Compartir) o se comparten por tandas de 10 (Web Share; el botón se activa cuando la tanda ya bajó); 📲 en cada foto = solo esa. Se precargan de 3 en 3. Fotos: `/enviar-catalogo/foto/{id}` (lh3 `=s800` servido desde el dominio, copia en `storage/send_cache`; solo imágenes del índice, visibles y enlazadas). Solo lee la BD |
| `/extractor` | `templates/client/extractor.php` + `assets/js/extractor.js` (pantalla) + `assets/js/extractor_core.js` (lógica pura, se prueba en Node) + `assets/vendor/pdfjs` (pdf.js 4.10.38 legacy, `.mjs` copiado como `.js`) | **Extractor de pedidos PDF** (port de la app Flask EXTRACTOR): lee el recibo en el dispositivo (nada va al servidor, no lee la BD). Junta todas las páginas en líneas (celdas por espacios grandes, negrita por fuente), busca artículos entre «N artículos» y «Total:»: cantidad (`5x`) + código + `$precio`, en una línea o partidos (código arriba y cantidad debajo, o entre páginas); tabla «código ‖ cantidad ‖ $» también. Revisión: suma de PRECIO vs Total (o cantidad × precio), artículos y unidades del PDF; datos del pedido (n.º, cliente, fecha); Mapa del PDF. Tabla código / cantidad / UNIDAD / PRECIO / PRECIO −N% (por defecto 40), Organizar (orden natural), «✏️ Editar lista» (casillas código/cantidad/precio, ✕ quita, ➕ agrega, «↩ Volver a lo del PDF»; **precio del visor** (2026-11-25): «💲 Precio del visor en toda la lista», 💲 por línea (toca otra vez = vuelve al anterior, guardado en `it.prev`) y «↩ Precios anteriores»; usa `POST /enviar-catalogo/extraer`; `rows` editadas, `outRows()` sin filas vacías; en tabla recalcula `lineTotalText`; editada → `kinoPedido.edited` y sin `warnings`), Copiar (TSV de lo visible). «📝 Pega un listado» (`#exPaste`, `core.parsePastedList()`): arma el mismo `result` sin PDF (`fromPaste`, orden `format` recibo/tabla según el radio), completa precios faltantes con `POST /enviar-catalogo/extraer` (`price` del visor) y al pasar a Lista Bodega/Remisión pone total, fecha y conteos; Casillas «Precio c/u» (`#exShowPrice`) y «Precio total» (`#exShowTotal`) → `kinoPedido.priceCols` {unit,total} (`order_list.js` marca cUnit/cTotal y, con descuento, cDisc/cDiscTotal solo al abrir); las dos apagadas vacían `priceText`/`lineTotalText`. Sin cantidades (p. ej. un catálogo PDF) lista solo los códigos. «📷 Ver fotos en el visor» deja los códigos en `sessionStorage kinoCsText` y abre `/enviar-catalogo`, que los genera solo. Botón «🧾 Extractor» en el encabezado del inicio (computador) y en Enviar catálogo. «🧾 Lista pedido» deja el pedido en `sessionStorage kinoPedido` ({order, items: [{code, qty}] en el orden mostrado, warnings}) y abre `/lista-pedido` |
| `/lista-pedido` | `templates/client/order_list.php` + `assets/js/order_list.js` + `assets/js/pdf_shared.js` + jsPDF | **Lista pedido**: lee `kinoPedido`; muestra y pone en el PDF (A4, encabezado + dos tablas con bordes lado a lado, N.º / Foto / Código / Cantidad como la proforma de muestra del dueño, 13 filas cada una: ~26 por página, 20 en la primera) cliente, fecha, total de ítems (`N artículos`), unidades (`Cant:`) y valor total tal cual del PDF; falta un dato → «No se pudo leer del PDF» y recuadro «Revisar» (también los avisos del Extractor). Fotos: `POST /enviar-catalogo/extraer` con `{codes}` → `catalogSendLookup()` (exacto o `skuExactForms`, sin corrección OCR; o nombre exacto de archivo → esa foto) → `{photos: {código: {sku, id} \| null}}`; foto principal de cada código, sin foto → «Foto no disponible». Nombre (NAME) encima del código vía `/api/nombres` (`loadNames()`, casilla `names`). Cantidades solo lectura. Cliente editable a mano (`#olClient`, `setClient()`): reemplaza al leído y se guarda en `kinoPedido` |
| `/pedido-bodega` | `templates/client/warehouse_order.php` + `assets/js/warehouse_order.js` + `pdf_shared.js` + jsPDF | **Pedido de bodega** (2026-12-10: lista ordenada por marca y código con `ordered()` y encabezados `pb-brand`; la vista «Un producto a la vez» se quitó; `brand` y `after` viajan dentro de `lines_json`; «➕ Agregar producto» bajo cada ítem (`openAddBelow`/`addLine`: el agregado guarda `after` = id del ítem y `ordered()` lo pone justo debajo) y caja «Agregar más productos» al final → grupo «Agregados») (plan `docs/PLAN_PEDIDO_BODEGA.md`): botón «📦 Pedido de bodega» en `/lista-pedido`. Lee `sessionStorage kinoPedido` (mismo pedido de Lista Bodega/Remisión). Una tarjeta por ítem: foto, código, nombre, precio unitario (solo lectura: el alistador no lo cambia; el servidor conserva el guardado o pone el del visor en un código nuevo), cantidad pedida y final (+/−), «Alistado», nota, «🔄 Cambiar producto» (código nuevo → foto/nombre/precio del visor, con «Deshacer») y «➕ Agregar un producto»; ambos con buscador con fotos (`gallery()`: `/api/search?limit=30`, tocar la foto = elegir). Precio: el del pedido, por unidad en COP (`parsePrice`: último `.xx`/`,xx` = decimales; si `order.priceIsLineTotal` o la suma de precios cuadra con el Total sin multiplicar → ÷ cantidad; avances guardados con la lectura vieja se reparan al abrir); el del visor solo si falta. Total original vs final y diferencia. «Chequeado por» + «Finalizar» (solo con todo chequeado) → PDF «Pedido finalizado» (A4, previo con pdf.js, nombre editable con `KinoPdf.setName`). Sin `?id`: avance en `localStorage kinoBodega`, solo local. Con `?id=N` (desde Pedidos bodega): pedido y avance en el servidor (`GET/POST /pedidos-alistar/api/N`, guarda solo tras 1,2 s y al salir); «Finalizar» lo marca `listo`; al finalizar (o abrir uno ya listo) muestra «📝 Cambios en el alistado» (`#pbChgBox`, `changes()`: quitados qty 0, cambiados `code ≠ base.code`, menos/más vs `origQty`, agregados `!orig`, notas; unidades y totales; «Copiar resumen» en texto para WhatsApp; «⬆ Volver al pedido» sube al inicio) y el «📋 Listado para copiar» (`#pbCopyBox`): textarea de solo lectura con `código ⇥ ⇥ cantidad final ⇥ UNIDAD ⇥` por línea (mismo TSV que el Copiar del Extractor, sin cantidad 0) + «Copiar» (sin botón de PDF). Fotos/nombre/precio: `POST /enviar-catalogo/extraer {codes}` (`catalogSendLookup()` ahora devuelve también `name` y `price`) |
| `/pedidos-alistar` | `templates/client/warehouse_orders.php` + `src/controllers/warehouse_orders.php` + migraciones 035/037 (`warehouse_orders`: order_json, lines_json, status pendiente/listo, checked_by, total_final) | **Pedidos bodega** (abre en «Todos», separado por área; `?tab=pendiente|listo|facturado` abre una sola): lista roja (pendiente → `/pedido-bodega?id=N`), verde (listo → listado para copiar) y naranja (facturado: `invoiced_at`, migración 037; «🧾 Marcar facturado» / «↩ Quitar facturado» → `POST /pedidos-alistar/api/N/facturado {on}`, solo si está listo; a mano, tras facturar en otra app). Con el diseño nuevo ese botón no está en la lista: es «Facturar» (`#pbInv`) al final de `/pedido-bodega?id=N`, solo en un pedido listo y con permiso. **Acceso** (2026-11-28): `requireBodega()` en todo `/pedidos-alistar*` y en `/pedido-bodega?id=N` (sin id = solo local, abierto): admin logueado o equipo con la clave de bodega (env `PEDIDOS_CLAVE`, pantalla `templates/client/bodega_key.php`: usuario y contraseña primero, la clave como segunda opción → `POST /pedidos-alistar/entrar`, cookie firmada `kino_bodega` 180 días; cambiar la clave cierra todos los equipos; sin la variable queda abierto como antes, por decisión del dueño 2026-11-28; definirla lo cierra). **Sin señal** (2026-12-09): `sw-bodega.js` (scope `/pedido-bodega`) + colas en `localStorage` (`kinoBodegaPend:N`, `kinoBodegaSnap:N`, `kinoBodegaLost:N`); `GET /pedidos-alistar/api/N` y la respuesta de guardar traen `md5` del avance guardado. **Sin bloqueo** (2026-12-12, decisión del dueño): el bloqueo de #217 se quitó; cualquier celular alista cualquier pedido (columnas de la migración 040 quedan sin uso; `/tomar` y `/soltar` responden ok sin hacer nada). **Ubicación** (2026-12-14, migración 041 `products.location`): `GET /pedidos-alistar/api/ubicacion?codes=A,B` y `POST …/ubicacion {code, ubicacion}` (CSRF; escribe `SheetWriter::writeColumns(['UBICACION'=>…])` y luego la BD; falla si la hoja no tiene la columna o el producto no está en la hoja); `MasterSheet::syncLocations()` la trae de la hoja solo si existe la columna. API JSON: `GET/POST /pedidos-alistar/api` (lista / crear; misma huella `order_key` = no duplica), `GET/POST /pedidos-alistar/api/N` (leer / guardar avance, `done` = listo). POST con `X-CSRF-TOKEN`. «🗑» por pedido → `POST /pedidos-alistar/api/N/borrar {password}`: confirma y pide clave, validada en servidor contra env `PEDIDOS_DELETE_PASSWORD` (sin valor por defecto: si falta, borrar está apagado), límite 10/min. Botón «📦 Enviar a pedidos bodega» en `/lista-pedido` |
| `/api/search` | `src/controllers/api_search.php` | Autocomplete JSON (`?limit=` hasta 30, por defecto 10) |
| `/api/covers/batch` POST | inline en `index.php` | Portadas para SKUs sin `cover_image_url` (desde `drive_index`) |
| `/api/media/{sku}` | inline en `index.php` | Archivos de un SKU para la galería (desde `drive_index`) |
| `/api/download/{fileId}` | inline en `index.php` | Proxy de descarga autenticado. Solo archivos de `drive_index` no ocultos (el admin, todo): el token tiene acceso a todo el Drive del dueño |
| `/api/cron/sync-covers?token=` | `admin_sync_covers.php` | **Actualiza el índice de Drive** y asigna portada + álbum |
| `/api/webhook/sheets` POST | `webhook_sheets.php` | Sync incremental desde Apps Script (misma regla que el sync completo) |
| `/admin`, `/admin/tablero`, `/admin/vista` (solo borra la cookie vieja) | `templates/admin/hoy.php`, `dashboard.php`; `partials/header.php`, `nav.php`, `nav_items.php`; `assets/css/v2.css`, `assets/js/v2_shell.js` | `adminUiV2()` (`KINO_UI_V2=1`; ya no hay vista anterior por equipo): `/admin` abre Hoy y `header.php` pinta menú lateral + barra de celular; si no, encabezado y pestañas de siempre. Toda pantalla del admin abre `<body>` con `header.php`; una pantalla nueva se agrega solo en `nav_items.php`. También lo usan `/pedidos-alistar` (`drawV2()`) y `/pedido-bodega`: sin usuario (clave de bodega) el menú es corto. Pantallas que también abre un visitante (`/extractor`, `/lista-pedido`, `/enviar-catalogo`, `/catalogo-pdf`) y `/vender`, `/inventario/conta*` usan `teamUiV2()` (diseño nuevo solo con usuario o clave de bodega); `$v2Body` agrega clases y datos al `<body>`. Los estilos van bajo `body.v2`; piezas de lista reutilizables: `.v2-card`, `.v2-bar`, `.v2-chip`, `.v2-table`, `.v2-stage`. Hoy solo lee; dato que falta = «Sin dato» |
| `/admin/products` (`?q=&estado=&marca=&categoria=&genero=&carpeta=&pmin=&pmax=`; `q` por palabras en código/nombre/marca/categoría/color/carpeta; estado: activos, inactivos, fuera, sinfoto, conportada, sinportada, hoy, sinprecio, preciomanual; las tarjetas de `/admin` enlazan aquí y cuentan con el mismo `adminProductFilter`; `&descargar=xlsx` baja toda la lista del filtro en Excel) | `admin_products.php` | Listado, activar/desactivar (`products`), stock editable (`inventory`) y precio editable (solo cuenta principal). Con `adminUiV2()`: agrupado por categoría (sin `q` ni `categoria`), columna «Catálogo» y «Deshacer» al apagar uno. Cambio: `POST /admin/products/active` (`ids` o `all=1` + filtros); precio: `POST /admin/products/price` (`admin_products_price.php`: `id`+`price` → `price_manual=1`; `id`+`reset=1` → vuelve a `price_sheet`; solo `requireAdmin()`); stock: `POST /admin/products/stock` (`admin_products_stock.php`, también desde la ficha: `sku`+`stock` → columna STOCK de la Hoja master, luego `products.stock`, registro en `inventory_moves`) |
| `/admin/sync` | `templates/admin/sync.php` | Botones: hoja maestra (`POST /admin/sync-sheets`, `?dry_run=1`) y Drive (`/admin/media/sync-covers`) |
| `/admin/photo-check?sku=` | `admin_photo_check.php` | "¿Por qué no sale la foto?" (en Sincronizar): fotos del código en `drive_index`, ruta y qué las oculta (JSON) |
| `/admin/hoja` (`?q=texto&n=20\|50\|100\|300`) | `admin_sheet_preview.php` + `MasterSheet::preview()` | **Previo de la Hoja master**: descarga la hoja solo al abrir la pantalla (nunca al arrancar) y muestra filas tal cual, todas las columnas, qué campo del visor llena cada una (`FIELD_LABELS`; NAME resaltada) y el nombre que tiene hoy el visor |
| `/admin/problemas` (`?tab=sinfoto\|ocultas\|archivos\|hoja`, `&csv=1`) | `admin_problems.php` | **Problemas de fotos** (etapa G, solo BD): productos sin foto, foto en carpeta oculta, archivos sin código y filas de la hoja sin precio/nombre, con motivo y ruta en Drive; CSV completo; "¿Por qué?" abre Sincronizar con el código (`/admin/sync?sku=`) |
| `/admin/inventario` (`?carga=N`, `&descargar=1`) | `admin_inventory.php` + `src/services/InventoryLoad.php` | **Cargar inventario SYS o KYTE** (se reconoce por encabezados; lectura en `InventoryImport`). 1) Vista previa: lee la Hoja master por la API, guarda el plan en `inventory_loads` / `inventory_load_rows` sin escribir. 2) Aplicar: candado de sync, releer hoja (si cambió, no escribe), `SheetWriter::writeChecked`, releer y solo lo confirmado pasa a `products`; lo ambiguo tras el envío (repetido/fórmula) queda `applied = 3` sin corte y la carga «incompleta»; si falta en el visor, «pendiente» hasta `syncState()`. 3) Revertir: solo donde nadie cambió después. Corte más reciente por código en `inventory_sku_cuts`. STOCK vacío = `products.stock` NULL (`MasterSheet::stockValue`, migración 043). Solo stock (ningún precio), solo referencias de la hoja (`SheetWriter::writeChecked`: doble lectura y respaldo obligatorio). Pruebas: `tests/inventory_load_test.php`, `tests/inventory_load_db_test.php` |
| `/admin/shopify` (`?envio=N`) | `admin_shopify.php` + `src/services/ShopifySync.php`, `ShopifyApi.php` | Hoja master → Shopify Poedagar: vista previa, envío, comprobar y revertir; historial en `shopify_sends` (migración 044). No escribe en la hoja ni en `products`. Reglas y variables: `docs/SHOPIFY.md` |
| `/admin/precios` (`?tipo=`, `?descargar=columna\|reporte`) | `admin_prices.php` + `src/services/PriceImport.php` | **Importar precios**: Excel/CSV de KYTE (Nombre*, Código, Precio*; código vacío → 1.ª palabra del Nombre) (el archivo SYS se rechaza: va en Inventario); cruza con PRICE_SUGGESTED de la hoja en vivo (si falla, `price_sheet`) con las claves de `InventoryImport`. Varias filas → gana la del código escrito igual; precios distintos, ×2 / ÷2 o 0 no se cambian. Resultado en `storage/precios/ultimo.json`; descargas .xlsx (columna PRICE_SUGGESTED para pegar, reporte). Desde 2026-11-24 KYTE solo da reporte (no aplica ni escribe); la pantalla guarda el multiplicador y «mostrar mayorista» (`app_settings`) y recalcula. `SheetWriter::writeColumns` (API de Sheets con el token de `google_tokens`) lo usa Inventario (InventoryLoad) para PRICE/STOCK. Precio público (`recomputePublicPrices`): ajuste `price_source` = `hoja` usa solo PRICE (`price_wholesale`); `sys` (defecto) usa `sys_price` y luego PRICE; la pantalla muestra la vista previa (`pricePreview`) antes de cambiar. `GET /api/precios?codes=` da el precio público por código (Catálogo PDF); `GET /api/stock?codes=` da `{l: cero\|bajo\|ok, n?}` (aviso de inventario en pantalla de Catálogo PDF y Pedido de bodega; `stockLevel()`/`lowStockLimit()`, env `STOCK_BAJO`; `n` solo admin/bodega); `GET /api/nombres?codes=` da `{n: nombre, m: marca}` por código (el nombre va encima del código en el Catálogo PDF, casilla `kinoPdfOpts.names`, 2 líneas con «…»; la marca arma la página final de resumen, `kinoPdfOpts.total`) |
| `/admin/pedidos` (`?descargar=xlsx\|json`, POST `action=drive`) | `admin_orders_backup.php` + `src/services/OrdersBackup.php` | **Respaldo de Pedidos bodega**: Excel (`XlsxWriter`: «Pedidos» y «Líneas» del checklist; sin avance = ítems del PDF) o JSON completo para restaurar. `OrdersBackup::toDrive()` sube `Pedidos_bodega_AAAA-MM-DD.xlsx/.json` a `PEDIDOS_BACKUP_FOLDER_ID` o a la carpeta «Respaldos pedidos bodega (visor)» en Mi unidad (la crea; `GoogleDriveService::findChildByName`), nunca dentro de la raíz del catálogo. No borra copias viejas |
| `/admin/registro` (POST `clear_errors\|clear_one\|clear_misses`), `POST /api/error-js` | `admin_log.php` + `src/services/ErrorLog.php` (migración 036: `app_errors`, `search_misses`) | **Registro**: `ErrorLog::install()` (index.php y cli_sync.php) guarda avisos y fatales de PHP; `startPageCapture()` mete en el `<head>` de toda página HTML un script que manda los errores de JS a `/api/error-js` (máx. 5 por página, 204). Un mismo error = una fila con `count` (huella sin números). `search.php` anota con `searchMiss()` las búsquedas sin productos ni carpetas y sin filtros (mientras escribe, queda solo el término más largo de esa sesión en 60 s). Vista con período 1/7/30/365 días |
| `/admin/agotados` (POST `previo\|enviar\|reintentar`), `POST /pedidos-alistar/api/agotado` | `admin_agotados.php` + `src/services/Agotados.php` + migración 042 (`agotados`) | **Agotados → Google Fotos** (app KINO CATÁLOGO CONTROL, `docs/PLAN_AGOTADOS.md`): todo solo anota en `agotados` (`queue`, un código pendiente se reemplaza por la acción nueva) y `flush` envía lo pendiente en lote a `POST {AGOTADOS_API_URL}/api/agotados/` con `Bearer AGOTADOS_API_TOKEN` (máx. 500; sin variables solo anota; 8 intentos y pasa a `error`). Quién anota: Admin (lista automática por carpeta: `Agotados::systemList()` = stock ≤ 0 con portada; estado nuevo/pendiente/enviado según el último movimiento; botones uno / carpeta / todos los nuevos / «volvieron a tener stock» = `backInStock()`; o a mano: previo → mandar), alistador (🚫 Agotado / ↩ Disponible en `warehouse_order.js`, pone cantidad 0 y nota «Agotado» solo si la Hoja master lo confirma; «📋 Reportar faltante» = solo reporte) y el Extractor («Mandar N agotados» = códigos con stock 0 de la lista, confirma). Reintento: `cli_sync.php agotados` cada 5 min (`flushAll`: hasta 10 tandas de 500 por vuelta) (ciclo de `imagenes` en `sync_loop.sh`). El endpoint de bodega exige `requireBodega()` + CSRF y máx. 200 códigos. **Fase 4:** antes de enviar, `flush` relee la Hoja master (`Agotados::validate`); lo que no respalda queda `revisar` y sin lectura no se envía. Comparación solo lectura hoja ↔ visor ↔ Google Fotos: `src/services/MasterCompare.php` (botón en `/admin/agotados?comparar=1`, `cli_sync.php comparar`, cada hora al registro) |
| `/admin/condenados` (POST `action=add\|remove`) | `admin_condemned.php` | **Códigos condenados**: lista manual (`condemned_codes`, migración 034). Helpers `condemnedIndex()`, `isCondemnedCode()`, `isCondemnedFile()`, `purgeCondemnedProducts()`: `MasterSheet::upsert` salta esas filas, `DriveIndex::relink` borra el producto y quita sus archivos antes de enlazar (tampoco crean «Solo Drive»), la búsqueda no muestra carpetas con ese nombre. Al agregar: borra + `relink` al momento |
| `/admin/folders` (`?id=`, `?q=`, `?ver=ocultas`) | `admin_folders.php` + `templates/admin/folders.php` | Mostrar/ocultar carpetas (cualquier nivel). Cambio: `POST /admin/folders/toggle` |
| `/admin/*` | `src/controllers/admin_*.php` + `templates/admin/*` | Panel (login, productos, carpetas, media, sincronizar, caché). Menú común: `templates/admin/partials/nav.php` |

## Tablas
- `products`: `sku` (único), `parent_sku` (familia), datos de la hoja maestra (`name`, `color`, `category` (solo valores de `KYTE_CATEGORIAS`, si no ''), `gender`,
  `movement`, `price_suggested`, `price_wholesale`, `stock`, `description`, `brand`, `case_material`, `strap_material`,
  `sheet_status`), `cover_image_url`, `album_id` (→ `albums.drive_id`), `sheet_row` (orden de la hoja), `sheet_hash`,
  `is_active` (interruptor del admin), `in_sheet` (está en la hoja) y `archived` (= oculto en el portal, calculado).
  Precio (único campo que lee todo lo público: inicio, búsqueda y su filtro, carpetas, Novedades, ficha, pie de foto de
  Enviar fotos con lista): `price_suggested` = el que se muestra (tarjetas, ficha: `priceTag()`/`priceText()`, vacío = «Sin precio en tabla»);
  `price_sheet` = lo mismo que `price_suggested` sin edición manual (desde 2026-11-24 el precio público = `COALESCE(sys_price, price_wholesale)` × `priceMultiplier()` (`app_settings.price_multiplier`, migración 038), calculado por `recomputePublicPrices()`; PRICE_SUGGESTED y KYTE ya no cuentan; antes: PRICE_SUGGESTED de la hoja ( fila vacía → el de su familia, `MasterSheet::fillMissingPrices`; la columna «PRECIO KYTE» se ignora)); `price_wholesale` = PRICE (= Precio SYS, no público); `price_manual = 1` = editado en el admin, el sync no lo pisa (migración 030); el sync lo vuelve 0 cuando la Hoja master ya trae ese mismo precio.
  `status` es heredada y ya no se usa.
- `albums`: carpetas de primer nivel bajo la raíz (`drive_id`, `name`, `icon_url`, `is_active`, `order_priority`).
- `drive_index`: **copia local del árbol de la carpeta raíz** (archivos y carpetas): `file_id`, `name`, `name_stem`
  (sin extensión, indexado para `LIKE 'SKU%'`), `mime_type`, `is_folder`, `parent_id`, `album_id`, `is_public`, `synced_at`,
  `is_hidden` y `cover_file_id` (migración 021, ver "Carpetas: ocultar y portada"), `first_seen_at` (migración 026: cuándo
  lo vio el sync por primera vez; el UPSERT no lo cambia; lo anterior a la migración queda NULL).
  Lo llena `DriveIndex::sync()` (`src/services/DriveIndex.php`).
- `shared_catalogs` (migración 027): `code` único, `name`, `items` (JSON `[{id, sku}]`, máx. 300), `contact`, `manage_hash`
  (sha256 del token de gestión), `is_active`, `views`. No se borran: se desactivan.
- `image_embeddings` (migración 028): `file_id` (portada) → `embedding` (512 float32 empaquetados, jina-clip-v2; NULL = no
  bajó, se reintenta en 1 día). Búsqueda por foto.
- `doc_templates` (migración 031): `name` (`remision`) → `data` (JSON de la plantilla del PDF, con los logos subidos).
- `folder_settings`: `folder_id` → `hidden` (decisión del admin; sobrevive a los syncs) y `hide_in_lists` (migración 029).
- `media_search_cache`: `sku` → `files_json` (búsqueda en Drive). Solo se usa mientras `drive_index` está vacío.
- `drive_cache`: hoy solo guarda la visibilidad por archivo (`visible_publico`) y subcarpetas para la búsqueda.
- `google_tokens`: OAuth (último registro = activo; `getValidToken()` renueva solo). Se escribe en `/admin/google/callback`
  (`admin_google_callback.php`); errores → flash en `/admin/media`.
- Otras: `migrations` y `downloads_log` (heredada). `task_queue` y `media_assets` se borraron (migración 039, sin uso).
- `.htaccess` devuelve 404 a lo interno (`src`, `config`, `templates`, `storage`, `migrations`, `scripts`, `tests`, `docs`, `migrate.php`…); carpeta nueva no pública = agregarla ahí.

## Índice local de Drive (clave del rendimiento)
- `DriveIndex::sync()` recorre la carpeta raíz por niveles (40 carpetas por consulta, `listChildrenOfMany`),
  hace upsert en `drive_index`, borra lo que ya no existe y hace públicos solo los archivos nuevos (`is_public`).
  Si Drive falla a mitad, o la raíz sale vacía (ID o permisos mal), no toca el índice ni los álbumes.
- Se ejecuta con el botón admin **Sincronizar portadas** y con el cron `/api/cron/sync-covers?token=CRON_SECRET`
  (programarlo, p. ej. cada 30-60 min). Subir/borrar desde el admin actualiza el índice al momento.
- `DriveIndex::filesForSku()` = archivos con `matched_sku` = el código + los genéricos de su familia (`matched_sku` = base,
  nombre = base). Solo MySQL. Devuelve el formato de la API de Drive con `thumbnailLink` = lh3 por ID.
- `DriveIndex::isReady()`: si la tabla está vacía (antes del primer sync) todo cae al camino viejo (Drive en vivo + caché).

## Flujo de portadas (cómo llega la foto a la tarjeta)
1. **Guardada en BD** (camino rápido): `products.cover_image_url` = `lh3Url($id)` (`…/d/{id}=s400`).
   Se pinta directo en el HTML (landing/search/carpetas) con `cardImgAttrs()`: `srcset` 200/400 px (el navegador elige según
   la pantalla), las primeras `eager` + `fetchpriority=high`, el resto `lazy`. Si un script cambia la foto, quita el `srcset`.
2. **Sin portada** → placeholder 📷 y el JS llama `POST /api/covers/batch` con los SKUs que faltan.
   Con índice: sale de `drive_index` y se **auto-asigna** (`autoAssignCover`), así la próxima visita ya viene en el HTML.
3. **Asignación**: `DriveIndex::relink()` (ver "Enlace único foto ↔ producto") recalcula la portada de TODOS los productos.
4. **Ficha de producto**: la portada sale en el HTML con `<link rel=preload>` (=s800). Clic = foto en grande
   (`assets/js/lightbox.js`, =s1600, precargada en segundo plano: portada + 4 primeras fotos + vecinas). La galería completa
   llega por JS desde `/api/media/{sku}` (índice local; `Cache-Control` 60 s).

Tamaños de lh3: `=s120` chips, `=s150/200` miniaturas, `=s400` tarjetas, `=s600/800` vista principal, `=s1200` compartir.
Desde 600 px se agrega `-rj` (JPEG): si el original es PNG, lh3 lo da en PNG (5-7 veces más pesado). `lh3Url()` y
`coverUrlAtSize()` lo ponen solos (`lh3JpegSuffix()`); en JS va escrito (`=s600-rj`, `=s1200-rj`, lightbox `=s1600-rj`).

## Álbumes (marcas)
- En la interfaz ya no hay "álbumes": se muestran como **carpetas** y se navegan como en Drive. La tabla `albums` sigue
  existiendo como lista de carpetas de primer nivel (la mantiene el sync).
- Álbum = carpeta de primer nivel de la raíz, salvo auxiliares (`isAlbumFolderName`: empieza por "_" o es "PORTADAS").
- `DriveIndex::syncAlbums()` (en cada sync de portadas): crea las nuevas, renombra, y **desactiva** (no borra) las
  que ya no están bajo la raíz (`auto_disabled=1`, migración 019) y reactiva esas si vuelven. No reactiva lo que el admin desactivó.
- Álbum de un producto = álbum del mejor archivo que coincide con su SKU (archivos sueltos en la raíz no cuentan).
  Se recalcula si está vacío, si apunta a un álbum fuera de la raíz actual, o con "forzar".
  Desempate: calidad del match (exacto 3 > prefijo 2 > flojo 1) → `scoreCoverCandidate` → orden por nombre (estable).

## Productos: hoja maestra + activación del admin
- **La hoja MAESTRA es la única fuente de datos** (`src/services/MasterSheet.php`, env `GOOGLE_SHEET_ID` y opcional
  `GOOGLE_SHEET_GID`). Encabezados aceptados: SKU, NAME, COLOR, CATEGORY, GENDER, MOVEMENT, PRICE_SUGGESTED, PRICE, STOCK,
  DESCRIPTION, BRAND, MATERIAL DE CAJA, MATERIAL PULSERA, STATUS/estado (también en español). Se guarda tal cual.
- Cada sync de la hoja y de Drive (botón, cron o automático) guarda en `sync_status` (migración 025, `recordSyncStatus()`,
  filas `hoja` y `drive`) la fecha del último éxito con qué cambió y del último error; Admin → Sincronizar los muestra por
  separado, con "🔁 Reintentar" si el último intento falló, y el conteo hoja / Solo Drive / visibles.
- **Un solo sync a la vez**: `acquireSyncLock()` (helpers, `GET_LOCK('vf_sync')`, se suelta al terminar el proceso). Hoja y
  Drive no esperan: si está ocupado responden 423 `busy` ("ya hay una sincronización corriendo") y no lo guardan como error.
  El webhook de la hoja y el paso `carpetas` del sync automático sí esperan a que termine el otro.
- El sync completo marca `in_sheet = 0` lo que ya no está en la hoja (no borra). Si iba a ocultar más de la mitad, pide confirmar.
- **Activar/desactivar es solo del admin** (`is_active`); la hoja nunca lo cambia. No hay borrado de productos.
- `refreshProductVisibility()` (helpers) recalcula `archived = NOT (is_active AND (in_sheet OR from_drive))`; todas las páginas públicas
  filtran por `archived = 0 AND cover_image_url > ''` (sin foto/video no se muestra; 2026-11-10). La ficha de un producto oculto da 404 (salvo al admin).

## Carpetas: ocultar y portada
- El admin apaga una carpeta en **Admin → Carpetas** → `folder_settings.hidden = 1` (en una de primer nivel también `albums.is_active = 0`).
- `DriveIndex::refreshFolderState()` (tras cada sync y cada cambio) marca `drive_index.is_hidden = 1` en la carpeta y en todo
  lo que tiene dentro, y elige para cada carpeta una foto **al azar** (pública, no oculta) de todo su contenido → `cover_file_id`.
  También vacía las portadas de productos que eran una foto oculta (el visor elige otra visible).
- Carpetas "archivado" y "desactivados" (`isArchivedFolderName()`): `DriveIndex::hideArchivedFolders()` (al inicio de `refreshFolderState`) crea
  `folder_settings.hidden = 1` solo si la carpeta no tiene fila; si el admin la muestra (`hidden = 0`) se respeta.
- «Como carpeta» apagado → `folder_settings.hide_in_lists = 1` (`DriveIndex::setFolderInLists`, `field=lists` en el toggle): la carpeta
  no sale en la lista de inicio (`albums`) ni como subcarpeta en `folderContents()`. No toca `is_hidden`: contenido, búsqueda y enlace siguen.
- Todo lo público filtra `is_hidden = 0`: `/carpeta/{id}`, carpetas de la búsqueda, galería (`filesForSku`) y el sync de portadas.

## Familias (padre ↔ variantes)
- **Una sola regla**: `computeParentSkuMap()`. Variantes numéricas "BASE-N" → padre "BASE-1" aunque cambie el nombre
  (sin -1: el número más bajo, `FAMILY_PARENT_FALLBACK_LOWEST`). El padre tiene su propio código como `parent_sku`.
  Bases de 1-2 cifras ("3-68", "7-152") no se agrupan. Sufijos con letras ("PZH002-B"): raíz + mismo nombre exacto.
- Fotos genéricas de la familia = archivo con el nombre de la base ("M8363.jpg"): `familyMediaBase()` + `combineFamilyFiles()`.
  `recomputeParentSkus($db)` la aplica a todo el catálogo; la llaman el sync de la hoja maestra, el webhook y los cambios de activación.
  El sync completo de Sheets la aplica sobre la hoja.
- Ficha (`product.php`): "Variantes Disponibles" busca la familia por `parent_sku` Y por la base numérica
  (1416-1 → 1416-*), así sale aunque `parent_sku` esté viejo. Miniatura = portada, o lo mismo desde `filesForSku`
  (propia o genérica de la familia; nunca la de un hermano).
- Agrupar tarjetas: `familyKey($row)` = `parent_sku` o `extractRootSku()` (inicio y búsqueda usan lo mismo).

## Búsqueda
- Código sin importar "-", espacios, ":" ni "." (`skuSearchSql()` / `skuSearchNorm()`): "M8363-3" encuentra "M:8363-3".
- Resultados mientras se escribe (`assets/js/search.js`, `/buscar?ajax=1`); una búsqueda nueva cancela la anterior.
- Orden: código exacto, luego "empieza por", luego el resto (por nombre).
- **Nombre exacto de archivo, en todas partes** (`photosByFileName()` en helpers): devuelve código ⇒ **foto exacta**
  (`id`, `name`, `video`) de los archivos de `drive_index` que se llaman así (`name_stem LIKE` + `fileNameStartsWithSku()`;
  primero el nombre idéntico: «1971-1.jpg» antes que «1971-1-2.jpg»). Para nombres que no son un código, como
  «S-640+S-647-3.jpg» (dos códigos unidos con «+»; la foto queda enlazada solo al primero). Solo entra cuando lo de
  siempre no encontró nada; en listas, solo para lo que `looksLikeFileName()` (signo que no va en un código, o extensión
  .jpg/.mp4…; siempre con un número), así no hay una consulta por palabra. Dónde: `/buscar` y `/api/search` (la tarjeta
  muestra esa foto: `coverStringForFile()`), **catálogo PDF** (`catalogPdfItems()`: va esa foto, sin videos), Enviar
  catálogo y Lista pedido (`catalogSendExtract()`/`catalogSendLookup()`: esa foto va primera, `catalogSendPhotos($firstId)`),
  la ficha (`/producto/{nombre}`, paso 6), Admin → Productos (`adminProductFilter()`, también activar/desactivar «todos
  los del filtro») y «¿Por qué no sale la foto?» (`admin_photo_check.php`, también carpetas ocultas). Solo productos públicos
  donde el público lo ve.
- **Filtros** (`/buscar?marca[]=&cat[]=&carpeta[]=&pmin=&pmax=`; también `marca=` suelto): barra única `templates/partials/filter_bar.php`
  (con su script) en inicio, `/buscar`, `/carpeta/{id}` (su carpeta marcada de entrada) y Novedades; siempre lleva a `/buscar`.
  Marca, categoría y carpeta admiten varias (listas con casillas y buscador, se aplican al cerrar o con «Aplicar»); todo se combina.
  Helpers: `catalogFiltersFromRequest()`, `catalogFilterSql()`, `catalogWordsSql()`. **Índice de búsqueda** (migración 032,
  `src/services/SearchIndex.php`): columnas `products.search_text` (código, nombre, marca, categoría, color, carpetas),
  `contains_text` (nombre + nombres de archivo) y `folder_ids` (" id … " de sus carpetas y superiores = carpeta incluye subcarpetas);
  carpetas del filtro en `search_meta.folder_options` (solo las de 1.er nivel, «MARCA»; cada una incluye sus subcarpetas). Lo rehace `SearchIndex::rebuild()` al final de `DriveIndex::relink()` y de
  `refreshFolderState()` y como primer paso de `sync_loop.sh` (`cli_sync.php indice`, en segundo plano). **Las páginas nunca lo arman**
  (`SearchIndex::ready()`; sin índice buscan solo en columnas de products). `GET_LOCK` evita armados simultáneos; UPDATE … CASE en
  tandas de 300 (~0,3 s con 6000). `migrate.php` usa `lock_wait_timeout = 20` (un ALTER que espera no traba el arranque) y
  `sync_loop.sh` vuelve a correr las migraciones pendientes en cada vuelta. Nunca cruzar drive_index por fila al buscar
  (con `matched_sku IN (p.sku, p.parent_sku)` MySQL no usa el índice: 30+ s).
  Precio acepta «120.000». Opciones: marcas/categorías con 5+ productos y precio si hay 20+ (`searchFilterOptions()`, 2 min en `storage/cache/filter_options.json`).
  El texto busca cada palabra (cualquier orden) en código, nombre, categoría, marca, color y nombre de la carpeta de su foto. Chips con ✕.
  `contiene=` («Contiene la palabra»): cada palabra en el nombre del producto o en el nombre de su archivo en Drive.
  Orden en dos controles que se combinan: `oprecio=desc|asc` (primero; sin precio al final) y `ocodigo=asc|desc` (código
  alfanumérico natural sin «M:», desempata o manda solo) — `catalogSortRows()`; `?orden=` viejo sigue valiendo. También en
  `/catalogo-pdf/lista` y Admin → Productos (`oprecio`, `ocodigo`, `contiene`).
- **Sin resultados** → "¿Quisiste decir…?" (`searchSuggestions()`, helpers): códigos parecidos por distancia de letras
  (completo o el inicio del código), uno por familia, y marcas parecidas (abren el filtro). Sin servicios externos. Con
  filtros puestos no sugiere: avisa que los filtros pueden ocultar resultados.
- **Por foto** (`src/services/ImageSearch.php`, env `JINA_API_KEY`; sin ella no sale el botón): ícono de cámara dentro de la caja
  de búsqueda, a la derecha (inicio y búsqueda; con texto el ✕ se corre a su izquierda; `templates/partials/image_search.php`). El navegador achica la foto a 512 px y la manda a `POST /buscar-foto`
  (`src/controllers/image_search.php`, 20/min por IP): 1 llamada a Jina para su vector, producto punto contra `image_embeddings`
  de las portadas visibles (foto, no video), 30 más parecidas en una ventana; mientras faltan portadas por preparar avisa
  "N de M listas" (sin ninguna lista no llama a Jina). `cli_sync.php imagenes` corre en su propio ciclo cada 5 min en
  `sync_loop.sh` (máx. `IMAGE_INDEX_MAX_SECONDS`=1500 por vuelta) y prepara las portadas nuevas (lh3 `=s512`, 8 por llamada).
  Última vuelta en `storage/image_index_status.json` (si fue «saldo» o «clave», el ciclo espera 1 hora antes de reintentar); estado y errores de Jina en Admin → Sincronizar.
  Si Jina falla, la ventana dice la causa (`ImageSearch::classify`: saldo 402, clave 401/403, límite 429, otro) y el detalle va
  al log. `GET /buscar-foto/estado` (público, solo cuentas): fotos, listas, última vuelta y estado
  (listo/preparando/saldo/clave/limite/error/sin_datos).

## Coincidencia SKU ↔ archivo (regla única, decidida por el dueño)
- **La foto se llama como el código**: `X6071.jpg`, o el código + separador + lo que sea (`X6071-A.jpg`, `X6071 (2).jpg`).
  Nada de coincidencias flojas (sin prefijo de marca, raíz, "Copia de", `V1` pegado). Gana el código más largo.
  El separador lo decide `isSkuBoundary()`: un «+» seguido de otro código NO separa («S-640+S-647-1» es su propio código).
  Prueba sin BD: `php tests/sku_match_test.php`.
- Misma regla en todos lados: `fileNameStartsWithSku()` (galería, `DriveIndex::findByPrefix`) y `matchFileToProduct()` (sync-covers).
  `skuNameVariants()`: el separador entre el prefijo de letras y el número es libre ("M:8464-2" = "M8464-2" = "M-8464-2").
  Se usa en el sync, en la galería y en `/producto/{sku}` ("/producto/M-8464-2" abre "M:8464-2").
- Implementación única: `skuMatchIndex()` + `matchFileToProduct()` (helpers). La usan `DriveIndex::relink()` y Admin → Media.
- Lo que no cumple queda en `drive_index.matched_sku = NULL` (migración 020) y se descarga para renombrar:
  `/admin/media/sin-codigo.csv?tipo=archivos` y `?tipo=productos` (botones en Admin → Media).
- "Reasignar TODAS" (forzado) además cambia las portadas elegidas a mano por la mejor.

## Enlace único foto ↔ producto (`DriveIndex::relink`, solo BD)
1. Cada archivo visible del índice → código con `matchFileToProduct()` contra TODOS los productos (también ocultos,
   para que su foto no se pegue a un código más corto). Si el mismo nombre sirve para un visible y un oculto escrito
   distinto ("M:8291-1" visible vs "M8291-1" oculto), gana el visible (índice de visibles + índice de ocultos). Si se llama como la base de una familia que no es producto
   ("993.jpg", "M8363 (2).jpg") → `matched_sku` = esa base (foto de toda la familia). Se guarda en `drive_index.matched_sku`.
2. Portada de cada producto: foto propia > foto de la familia > video propio > video de la familia > vacía.
   Se respeta una elegida a mano del mismo nivel; se quitan las viejas (otra raíz, otro código, ocultas, borradas).
   Antes del paso 1: **productos "solo Drive"** (migración 024, `from_drive`): una foto cuyo nombre es un código
   (`driveCodeFromName`) que no está en la hoja crea el producto (nombre = código, marca = carpeta de primer nivel).
   "X-1-A.jpg" va a "X-1" si también hay "X-1.jpg"; "-V1"/"-F2" se quitan. No cuentan `IMG_…`, WhatsApp, `.psd`
   ni fotos en carpetas "DESACTIVADOS". Sin foto → `from_drive = 0` (oculto, no se borra). `DRIVE_PRODUCTS=0` lo apaga.
   Un punto de más al final ("M8324-4..jpg") se quita. Una fila vieja fuera de la hoja y no apagada en el admin no reclama
   fotos estando oculta: su foto la revive como "solo Drive" (reclaman ocultos solo `in_sheet = 1` o `is_active = 0`).
3. Se llama tras: sync de portadas, ocultar/mostrar carpeta, subir/borrar en Media, sync de la hoja, webhook y activar/desactivar.
- Lo leen: galería (`filesForSku`), `/api/covers/batch`, miniaturas de la ficha, Admin → Media y "¿Por qué no sale la foto?".
- Tarjeta (inicio y búsqueda): si el padre no tiene foto, usa la portada de una variante.
- Variantes: `computeParentSkuMap()` agrupa por raíz candidata + mismo nombre → `parent_sku`.
  Un hijo ve sus archivos propios + los genéricos del padre (`isGenericMediaForSku`).

## Compartir por WhatsApp
- Ficha, carpeta, búsqueda e inicio llevan etiquetas Open Graph (`shareMetaTags()` en helpers): al pegar el enlace en
  WhatsApp sale la foto, el título y la descripción. URL absoluta con `publicBaseUrl()` (env `APP_URL` o el host de la petición).
- `og:image` = `/og/{fileId}.jpg` (propio dominio): baja la foto de lh3 una vez, la deja cuadrada de 600 px con fondo
  blanco, JPEG ≤ 250 KB, y la guarda en `storage/og_cache/`. Solo archivos de `drive_index` no ocultos. Si lh3 falla, redirige a lh3.
- Botón "Compartir por WhatsApp" (`templates/partials/share_whatsapp.php`) en ficha y carpeta: abre `wa.me` con título + enlace.
- **WhatsApp + Descargar siempre visibles** en cada foto: tarjetas de inicio y búsqueda, tarjetas de carpeta, foto principal
  de la ficha y visor grande. Marcado `data-media-action="wa|dl"` (`mediaActionButtons()` en helpers) y un solo script,
  `assets/js/media_actions.js`: usa la foto que muestra la tarjeta en ese momento. WhatsApp en el celular manda solo la imagen
  (`/enviar-catalogo/foto/{id}`, 800 px; si no sirve, `/api/download`) con el código como pie; en el computador copia la foto
  al portapapeles (si no se puede, abre `wa.me` con el enlace). Descargar = `/api/download/{id}`.
- **Marcar varias en el catálogo** (inicio, búsqueda, también tras la búsqueda AJAX, y carpetas: una tarjeta por foto; si la carpeta solo tiene subcarpetas, `DriveIndex::descendantImages()` trae las fotos de todas ellas, máx. 300): casilla `.search-card-check`
  (`data-sku`, `data-file-id`, `data-is-video`) en cada tarjeta y `assets/js/wa_batch.js`, que crea la barra `.wab-bar`
  (Marcar todas = visibles con foto, ⬇️ Descargar, 📲 Enviar por tandas de 10 sin texto). Mismo mecanismo que Enviar catálogo:
  fotos de `/enviar-catalogo/foto/{id}` (si da 404, foto de carpeta sin código, `/api/download`), precarga de 6 en 6 desde que se marca, 3 intentos.
  Lo marcado se guarda en `sessionStorage` (`kinoWaSel`): sigue al hacer otra búsqueda y al cambiar de página (carpetas,
  inicio, ficha; también al volver con Atrás, `pageshow`). En el celular la barra va encima de la barra inferior.
- Galería de la ficha: sus casillas son las mismas (`.search-card-check` dentro de `.gallery-item`, solo fotos; los videos
  se bajan con su botón) y `product_page.js` llama `KinoWaBatch.sync()` al dibujarla. Ya no hay barra propia ni pie de foto.

## Estética (etapa 4)
- Colores SOLO con los tokens de `:root` en `style.css` (`--color-*`; WhatsApp: `--color-wa`, `--color-wa-hover`; color principal = rojo Kino desde 2026-12-30, versión clara: `--color-primary-light`, transparencias: `rgb(var(--rgb-primary) / x)`).
  No escribas hex sueltos en CSS nuevo.
- Mientras una foto de tarjeta o galería no carga, su recuadro tiene un brillo animado (`kino-shimmer`, con `:has` sobre
  `.img-fade-in:not(.loaded)`); se apaga con `prefers-reduced-motion`.
- Limpieza 2026-11-10: se quitaron las reglas de clases que ningún PHP/JS usa (sidebar de álbumes, tarjetas viejas,
  importación de Excel). Antes de borrar CSS, comprueba la clase con grep en todo el repo (hay clases armadas por variable,
  p. ej. `cache-flash--<?= … ?>`).

## Caché HTTP
- Assets (`.htaccess`): 1 año `immutable`; se invalida con `?v=APP_VERSION`.
- Landing `max-age=60`; ficha de producto: ETag + `private, max-age=60`; APIs con `jsonCachedResponse($data, ttl)`.
- Páginas públicas (GET fuera de `/admin`): `index.php` quita el `no-store` de la sesión y pone `private, no-cache`, así el
  botón Atrás vuelve al instante (bfcache). El admin sigue con `no-store`.
- El JS de cada página va en archivos cacheables (`landing.js`, `search_page.js`, `product_page.js`, `catalog_send.js`);
  en la plantilla solo quedan las constantes con datos de PHP (SKU, CSRF…). Preconexión a `lh3` sin `crossorigin`
  (las `<img>` no usan CORS; con `crossorigin` la conexión previa no se aprovechaba).

## Rendimiento
Ver `docs/RENDIMIENTO.md` (problemas conocidos y decisiones).

## Móvil (responsive)
- Reglas comunes al final de `assets/css/style.css` (bloque "Móvil"): sin scroll horizontal (`overflow-x: clip`),
  botones ≥ 40-44 px, campos a 16 px (iOS no hace zoom), 3 tarjetas por fila en tablet.
- Admin → Productos: bajo 900 px la tabla se ve como tarjetas (estilos en `templates/admin/products.php`). Media tiene su bloque en su `<style>`.
- Bloque "Repaso móvil 2" (final de `style.css`): encabezado (bajo 370 px con dos botones queda solo el icono "VF"),
  menú del admin en cuadrícula de 3 (2 bajo 380 px) en vez de fila deslizable, letra de tarjetas ≥ 12 px en el celular.
- Barra "Seleccionar / Enviar por WhatsApp" (`.search-wa-toolbar`, catálogo y galería de la ficha): fija abajo; se muestra
  con la clase `visible` al marcar algo. Enviar catálogo: en el celular el panel de envío no es `sticky` (tapaba la lista).
- Ficha: las columnas de `.detail-grid` son `minmax(0, 1fr)` para que la tira de miniaturas (`#thumbStrip`, deslizable)
  no ensanche la columna; si no, la foto principal se sale de la pantalla. En el celular (≤ 640 px) la tira es una
  cuadrícula de 5 (4 bajo 340 px), sin deslizar (`gallery-slider.css`); tocar una miniatura sube a la foto (`mainIntoView`).
- Como hay mucho estilo en línea en las plantillas, algunas reglas móviles usan `!important` a propósito.
- Bloque "Etapa 2" (final de `style.css`, ≤ 640 px): barra inferior `templates/partials/mobile_nav.php` (`$mnavActive`;
  se esconde cuando está abierta la barra de WhatsApp), encabezado no fijo y sin botones `.hdr-hide-m`, `.hero` con
  `display: contents` para que `.search-box` quede `sticky` en toda la página, carpetas `#carpetas` de 3 en 3,
  `.folder-hits` (carpetas en la búsqueda) como filas, y la casilla `.search-check-footer` como círculo sobre la foto.
- Navegación: `assets/js/volver.js` pone el botón rojo `.hdr-back` («← Volver») en el encabezado del catálogo (lo carga `mobile_nav.php`) y del admin (`templates/admin/partials/header.php`, `data-home` = inicio de cada usuario), en celular y computador: `history.back()` si se llegó desde la app (nunca a entrar/salir); si no, va al `href` del botón ← del encabezado o al inicio; en el inicio solo sale si hay a dónde volver. Las búsquedas sin recarga (Vender, Productos demo, Buscar, Tienda) usan `window.kinoPaso(url, tecleando)` en vez de `replaceState`, así cada búsqueda o filtro es un paso del historial; los buscadores locales (`#woQ, #kyOq, #kyCq, #mediaSearch`) recuperan su texto al volver. Migas de pan con `breadcrumbs([[texto, href], …])` de `helpers.php` (clase `.crumbs`); en `/catalogo-pdf` la del medio sale de `kinoPdfSrc.from`.
- Bloque "Celular: navegación y rapidez" (2026-11-20, final de `style.css`): en ≤ 640 px `filter_bar.php` pone el botón
  `.filter-toggle` («⚙️ Filtros y orden (N)») y la barra `.fb-fold` queda plegada hasta tocarlo (no en `/catalogo-pdf`);
  la barra de abajo tiene 5 botones (+ «⭐ Selección» → `/mi-seleccion`, contador `#mnavSelCount` que lee `kinoWaSel` y
  escucha el evento `kinoselchange` que dispara `wa_batch.js` al guardar); la ficha esconde `#btnBackCatalog`.
- Migas de pan visibles (todas las pantallas, final de `style.css`): cada paso de `.crumbs`, `.breadcrumb-path` (ficha) y
  `.folder-breadcrumb` (carpetas) es un botón del color principal redondeado; «Inicio» lleva 🏠; la página actual va en blanco y negrita.
- «Cargar más» (carpetas y Novedades, todas las pantallas): las tarjetas desde la 61 llevan `loadMoreClass($idx)` (`.lm-hide`,
  oculta; sus fotos lazy no se bajan) y `loadMoreButton(count)` debajo de la grilla muestra de a `LOAD_MORE_STEP` (60).
  «Marcar todas (esta vista)» solo marca las visibles.
- Buscador: la ✕ (`.search-clear`, todas las pantallas) se ve solo con texto (`:placeholder-shown`); en el celular el texto
  de ayuda corto sale de `data-ph-short` (`search.js`). El overlay "cargando" ignora clics ya manejados (`defaultPrevented`).

## Extractor: formatos de PDF (`assets/js/extractor_core.js`)
- `parseOrder()` prueba primero `parseTable()`: cotización en tabla (títulos «CODIGO … CANT … PRECIO … TOTAL», filas
  «código producto cant unidad desc precio total», encabezado repetido por página). Datos: n.º «COTIZACION No», `CLIENTE:`,
  `FECHA:` (aaaa/mm/dd; no `VENCE:`), último «TOTAL : $» con valor. Precio = unitario; revisa cantidad × precio por línea y
  la suma contra el TOTAL. `order.format = 'tabla'`; `itemsPdf`/`unitsPdf` = null (el PDF no los trae).
- Lista pedido: casillas por dato (`localStorage kinoOlFields`: number, client, date, items, units, total, review, useCount)
  deciden qué sale en el PDF (encabezado, banda, pie y «Revisar»). Columnas `cN, cPhoto, cCode, cDesc, cQty, cUnit (Precio c/u),
  cTotal, cDisc (Precio -X%), cDiscTotal (Total -X%)` (desc/priceText/lineTotalText llegan en `kinoPedido.items`; el % en
  `kinoPedido.discountPct`, `#olPct`; `discountCols` del Extractor las marca al abrir; campo `totalDisc` + recuadro final); dos tablas si la suma de anchos mínimos cabe en
  media hoja, si no una; fila 19 mm con foto, 9 mm sin foto. Sin ítems/unidades del PDF y `useCount` → «N (contado)».
- Tipo de documento: `kinoPedido.docType` = `remision` (formato tabla) o `pedido` (recibo). `/lista-pedido` cambia título,
  colores (`TYPES` en `order_list.js`), nombre del archivo y casillas guardadas (`kinoOlFields` / `kinoOlFieldsRemision`);
  selector «Tipo» para corregirlo. `tableOrderData()` también lee NIT, dirección, ciudad, teléfono y vendedor (`headValue()`).
- `/lista-pedido`: las líneas se ordenan por código (natural) por defecto (`applySort()`, casilla `#olSort`, `localStorage kinoOlSort`); «Precio c/u» y «Total» por defecto en ambos tipos (bandera `<pref>Precios` migra preferencias viejas una vez) y se muestran en la lista en pantalla.
- `/lista-pedido` muestra «Lista Bodega» (recibo) o «Remisión». Botón «👁 Previo» (`#olMake`): arma el PDF con jsPDF y lo pinta
  con pdf.js (`assets/vendor/pdfjs`) en un panel (`#olPv`) con Descargar / Enviar / Cerrar. La Remisión agrega al final el
  recuadro «TOTAL REMISIÓN» con `order.totalText`. Cada celda de foto lleva `doc.link` a `drive.google.com/file/d/{id}/view`.
- Plantilla de la Remisión: `src/services/RemisionTemplate.php` (tabla `doc_templates`, fila `remision`, JSON: `title`,
  `numPrefix`, `headerColor`, `accentColor`, `footer[]`, `brands`, `logos[{id, name, side, src}]`). Editor: `/admin/remision`
  (`admin_remision.php`, `templates/admin/remision.php`, `assets/js/remision_editor.js`; POST JSON + `X-CSRF-TOKEN`).
  `/lista-pedido` la recibe en `window.KINO_REMISION`; logos de fábrica en `assets/img/remision/`, los subidos (data URL en el
  JSON) se sirven por `/lista-pedido/logo/{id}?v=…`. `order_list.js` → `remBand()` (franja con logos) y pie por página.
- Si no hay esa tabla, sigue el recibo de siempre («N artículos» … «Total:», `5x código … $`).
- `PriceImport::discrepancias()`: al subir un archivo KYTE compara solo su precio con `sys_price × priceMultiplier()` (tipo `disc_precio`, solo informa). El stock SYS/KYTE va por Admin → Inventario (`InventoryLoad`), que no cambia precios.

## Script de preparación de la Hoja master
- Uso normal, en el servidor (donde está la BD y lo subido): `php scripts/preparar_hoja.php --subidas --hoja-en-vivo --db` (SYS = última carga aplicada en `inventory_loads` o, en v2, `inventory_imports`; KYTE = `storage/precios/ultimo.json`, solo códigos «falta en hoja», sin categoría). Compara lo subido con la hoja de ahora: lo que difiere = hoja sin sincronizar. Con archivos sueltos: `php scripts/preparar_hoja.php --hoja HOJA.csv --sys SYS.xlsx [--kyte KYTE.xlsx] [--drive LISTA.txt | --db] [--salida dir] [--limite-filas N]` (`--hoja-en-vivo` baja la hoja). Reutiliza `InventoryImport` (lectura, claves exacta/floja), `PriceImport::parseItems` (KYTE), `driveCodeFromName` y `XlsxWriter`. `--db` solo hace SELECT sobre `drive_index`. Salidas `.xlsx` con fecha en `storage/preparar_hoja/AAAA-MM-DD/`. Prueba manual con archivos pequeños: ver cabecera del script.
