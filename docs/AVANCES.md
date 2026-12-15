# Avances — Viewfinder Kino Visor

Estado vivo del proyecto: decisiones vigentes y qué está hecho. Corto a propósito.
El "cómo funciona" está en `docs/ARQUITECTURA.md`; aquí solo el qué y el porqué.
**Regla: al terminar cada trabajo (PR fusionado), actualiza este archivo** (estado, decisiones, historial en 1 línea).

## Estado actual (2026-11-09)
- Producción: `viewfinder-k.up.railway.app` según los logs de Railway del 2026-11-10 (deploy automático desde `main`).
  `GOOGLE_REDIRECT_URI` debe usar ese mismo dominio.
  El entorno "PRUEBAS" (`…-pruebas.up.railway.app`) no cuenta: las variables se ponen en el entorno de producción.
- Drive raíz: env `GOOGLE_DRIVE_FOLDER_ID` = carpeta **PRODUCTOS**. Se indexan todos los niveles en `drive_index`.
- Hoja maestra: **"MAESTRA DE PRODUCTOS KINO"** (env `GOOGLE_SHEET_ID`), 3629 códigos. Revisión 2026-11-09: se lee
  completa (3629 de 3629, sin filas descartadas ni repetidas). En la hoja faltan datos: 124 filas sin PRICE_SUGGESTED (98 POEDAGAR)
  y 33 sin NAME; esas salen sin precio o con el código como nombre. Admin → Sincronizar muestra hoja vs "Solo Drive".
- Primer sync completo (2026-10-30): ~12 000 archivos, ~4400 portadas; ~600 productos sin foto (lista en Admin → Media).
- PRs #1–#41 fusionados. Plan de mejoras para distribuidores aprobado (2026-11-10, `docs/PLAN_MEJORAS.md`, etapas A-J).
- Plan de mejora UX/velocidad aprobado por el dueño (2026-11-09), un PR por etapa: 1 velocidad, 2 celular más claro,
  3 envío más rápido, 4 estética consistente, 5 app instalable, 6 búsqueda inteligente. Hechas: etapas 1 (#34), 2 (#35), 3 (#36) y 4 (#37).

## Decisiones vigentes (del dueño)
- **Pedidos bodega: port de main a v2** (2026-12-14, grupo 4): checklist `/pedido-bodega` (lista completa; la vista «un producto a la vez» #216 se quitó en main con #223 y no está en v2), orden por marca y código, resumen de unidades (#216); alistar sin señal con cola local, reenvío y `sw-bodega.js` (#218); volver a la lista y agregar producto bajo cada ítem y al final (#223); 📍 Ubicación editable por ítem (#234/#235): columna UBICACION de la Hoja master ↔ `products.location` (migración **054**, en main es 041), guarda primero en la hoja y luego en la BD, solo Bodega/Admin (`Orders::can 'alistar'`). **No portado**: bloqueo de pedido (#217/#233, se quitó), migración 040, clave de bodega `PEDIDOS_CLAVE` (v2 ya exige cuenta del personal con `requireStaff()`, más seguro que una clave compartida) ni #184 (v2 ya borra solo con `PEDIDOS_DELETE_PASSWORD`, sin clave por defecto). Pendiente del dueño: crear la columna UBICACION en la copia de la Hoja master de V2 (si falta, la ubicación no se sincroniza ni se guarda). Probado: `php -l`, `node --check`; falta ver en Railway.
- **V2 en celular y alistar sin señal** (2026-12-11, pedido del dueño: sin cambios extremos ni de lógica): alistamiento con cada producto como tarjeta (foto 104 px, nombre completo, − / + y «Alistado» grandes, barra de avance fija abajo); lista `/pedidos` como tarjetas en celular; etapas sin pedidos ocultas en celular. **Sin señal** (igual que main #218): el avance va a `localStorage` (`kinoV2Pend:{id}`) y se sube solo al volver la señal (cada 15 s y al evento `online`); `sw-pedidos.js` (scope `/pedidos/`) deja abrir el pedido sin internet con fotos; finalizar exige señal; si otra persona avanzó el pedido, gana el servidor y la copia queda aparte (`kinoV2Lost:{id}`); al cerrar sesión se borra la copia de páginas. Estilos en `assets/css/v2_movil.css`. Capturas en `/mnt/project-files/v2-celular/`.
- **Detalle del pedido con la disposición de KYTE** (2026-12-11, pedido del dueño: «lo importante es lo visual»; solo disposición/flujo, sin marca de KYTE, paleta V2): barra superior con Estado, «Página de progreso» + Copiar enlace y UN botón grande de siguiente paso (✓ Confirmar pedido); dos columnas de tarjetas: Cliente, Observación, Alistamiento, N ítems | Resumen (subtotal, descuento, entrega, Total grande), Métodos de pago, Recibo (Imprimir/PDF, ver como el cliente), Más acciones (compartir, descuento, devolver, cancelar con motivo, eliminar) e Historial. Estilos `ko-*` al final de `assets/css/v2.css`; en celular una columna. Funcionalidad intacta. Vender/Editar ya seguían KYTE (#226/#227). **La foto es primordial** (decisión del dueño, mismo día): fotos grandes en ítems del detalle (92 px PC / 72 celular), alistamiento (96 px, con zoom), carrito de editar/Vender (84 px) y hasta 3 fotos por pedido en la lista `/pedidos`. Capturas en `/mnt/project-files/kyte-pedidos-visual/`. Probado con MariaDB local (PC y celular).
- **Editar pedido como KYTE** (2026-12-11, pedido del dueño; recorrido de KYTE en solo lectura): en `/pedidos/{id}` botón «✏️ Editar pedido» (y «Editar» en la tabla de productos) → `/pedidos/{id}/editar` = pantalla Vender con el carrito del pedido, cliente, **forma de pago** (Efectivo/Transferencia/Contra entrega/Crédito/Otro, `client_orders.pay_method`) y observación; «Guardar pedido» NO cambia la etapa y deja en el historial qué cambió («T-2: 2 → 3 · + T-3 ×1»). Solo en «Recibido» (en KYTE solo «Pendiente»), solo pedidos con `client_order_id`, quien puede confirmar (Vendedor sobre sus clientes, Facturación, Admin). Líneas viejas conservan precio; las nuevas toman el del catálogo. El botón de «Recibido → Por preparar» ahora se llama «✓ Confirmar pedido». Pasado «Recibido» se usa «Devolver a una etapa anterior». Probado con MariaDB local (crear, editar, sin cambios, confirmar, editar tras confirmar). **Cierre de faltantes vs KYTE** (2026-12-11, mismo día; migración 053 `orders.delivery_fee/cash_received/note_on_receipt`): lista `/pedidos` con filtros período, forma de pago y vendedor; «🔗 Copiar enlace del pedido» (página pública `/pedido/{token}` con fotos); «Mostrar la observación en el recibo» (sin marcar no sale al imprimir); «Entrega» (costo de envío, se suma DESPUÉS del descuento en `Orders::finalTotal`) y «Valor recibido» en efectivo (muestra la devuelta). Sin «Ganancia»: V2 no guarda costo (decisión pendiente).
- **Paleta y fuente del informe KINO** (2026-12-02, aprobada por el dueño; reemplaza dorado champaña/grafito): azul noche #171d27 (modo oscuro), rojo Kino #b91f31 como acento (en oscuro coral #ff7a89 con texto azul noche), fondo #f8f9fb, borde #dde2e8, texto #20252d, fuente Segoe UI (en Mac/iPhone cae a la del sistema). Se define al final de `style.css` (tokens `:root` y `:root[data-theme="light"]`); los colores sueltos que quedaban en plantillas pasan a `var(--color-primary)`. El gris #8195ae del PDF no se usa para texto chico (no alcanza 4.5). El Catálogo PDF conserva sus colores elegibles.
- **Recibo imprimible del pedido** (2026-12-02, tras revisar KYTE en solo lectura): botón «🖨 Imprimir recibo» en el detalle del pedido; al imprimir/guardar PDF salen solo el encabezado, el total y los productos. Lo demás de KYTE (siguiente paso, barra de totales, ficha de cliente) ya existía en v2; permisos con interruptores NO se hizo (decisión del dueño: solo recibo).
- **Arreglos del informe de usuarios UX** (2026-12-02, aprobados los 12): contador del menú y pedidos del vendedor solo de su cartera; el vendedor no crea pedidos para clientes de otro vendedor (servidor); «Pedido enviado» solo si queda todo (pedido + registro central en una transacción); bodega: el servidor rechaza guardar en pedidos cancelados/eliminados/facturados, calcula el avance y no deja finalizar con productos sin revisar; guardado con «Guardando / Guardado a las hh:mm / No se pudo guardar + Reintentar» y aviso al salir; «Me toca a mí» filtra antes del límite de 200; carrito del vendedor por cuenta; un solo total final (con descuento) en lista, ficha del cliente y detalle (`Orders::finalTotal`); confirmación con número tras acciones en la lista, «Limpiar filtros», sin «Token CSRF»; rol Cliente fuera de Usuarios; desbloqueo de un producto alistado con campo de clave oculto y registro de quién autorizó en el historial (misma regla de quién puede); restablecer clave cierra las sesiones de esa cuenta (migración 052 `auth_version`; sesiones previas a la migración se adoptan). Textos: Por preparar / En preparación (etapas internas iguales), Disponible / Agotado, Códigos excluidos. Probado: `php -l` en todo el repo; sin MySQL local (falta probar con los 4 roles en Railway). Pendiente por decisión de negocio: quién importa cotizaciones, quién revierte facturación, paleta del PDF (propuesta aparte).
- **Compartir desde el pedido** (2026-12-02, aprobado): en «Más acciones» del detalle, desde «Listo para facturar»/«Facturado», botones «📄 Cotización / Remisión PDF» (pasa cliente + líneas alistadas con precio y descuento a `/lista-pedido` por `kinoPedido`) y «📤 Fotos para compartir» (códigos a `/enviar-catalogo` por `kinoCsText`; ahí está también el catálogo PDF). No duplica herramientas. Probado: `php -l`; falta ver en Railway.
- **v2 más simple** (2026-12-02, plan aprobado, Claude Doc «Plan: Sistema KINO más simple»): `/hoy` = inicio por rol con tarjetas y un botón (login de Vendedor/Bodega/Facturación y `/admin` caen ahí; `/panel` redirige); menú sin módulos «Pronto»; Configuraciones con las herramientas v1 plegadas; detalle de pedido con «Más acciones» (descuento, devolver, eliminar) e Historial plegado; Inventario con la lista de productos primero y pasos 1-3 debajo; Productos con chips rápidos (Todos, Sin stock, Sin foto, Inactivos). Probado con MariaDB local y los 4 roles. Falta el pulido de emojis/textos (etapa 6).
- **Inventario conectado por Excel SYS** (2026-11-28, confirmado por Kino): historial MySQL (047), stock/precios publicados juntos, reintento de Hoja master sin recargar archivo y pantalla responsive en `/admin/inventario`; detalle y límites en `docs/SISTEMA_CONECTADO.md`. Implementado para revisión en v2; pendiente validar MySQL/Google y apariencia en el entorno de pruebas.
- **Pedido v2 pendientes cerrados** (2026-11-26): el cliente edita su pedido mientras está «Recibido» (llave `edit_token` en su dispositivo, migración 042; pasado «Recibido» ya no); Admin/Facturación asignan vendedor a cada cliente en `/clientes` (los pedidos abiertos lo heredan); el vendedor elige cliente existente al crear pedido (autocompletar).
- **Pedido núcleo v2 — reglas del dueño** (2026-11-26, «sí» a los 7 por defecto): 1) cliente sin registro obligatorio, ficha por WhatsApp; 2) el cliente edita solo en «Recibido» (pendiente de construir); 3) vendedor ve solo sus clientes/pedidos, Facturación/Bodega/Admin todo; 4) descuento: vendedor hasta 10 %, más lo autoriza Admin; 5) cancelar solo Admin/Facturación con motivo; 6) faltantes: bodega baja la cantidad y se factura lo alistado; 7) no se descuenta inventario por ahora. Pedido visual hecho (2026-11-26): `/hacer-pedido` (cliente) y `/pedidos/nuevo` (vendedor) = carpetas con foto → productos con foto → tocar para agregar y +/− cantidad, buscador del visor (código exacto primero), **filtros en vivo** (marca, género, precio, solo con stock, orden; se combinan con carpeta y buscador; carpetas que empiezan con «_» como «_INDICE» no salen), carrito siempre visible (columna en PC, barra + hoja en celular).
- **Versión 2 por módulos** (2026-11-26): rama larga `v2` desde `main`; producción no se toca; PRs hacia `v2`; plan en `docs/V2_PLAN.md` (módulos pendientes de OK). Servicio Railway aparte para v2.
- **Extraer una vez, armar cualquier documento** (2026-11-26): en el Extractor, «📄 Crear con esta lista» abre Lista Bodega, Cotización o Fotos/Catálogo PDF (se resalta el que corresponde al PDF). En Lista Bodega/Cotización, además de las columnas de siempre, **«Precio -X%» y «Total -X%»** con el % editable ahí mismo (viene del Extractor, 40 por defecto); con alguna marcada sale «Valor con X% desc.» en el encabezado y el recuadro «TOTAL CON X% DESC.» al final. Apagar «Valor total» quita también «TOTAL COTIZACIÓN». Precio, «Con descuento» y el % están en la misma tarjeta que los botones (un solo paso); escribir un % activa el descuento solo; con él marcado el documento abre con esas columnas.
- **Precio c/u y totales al día** (2026-11-26): Lista Bodega/Cotización llevan la columna «Precio c/u» (unitario; si el recibo trae el total de la línea se divide por la cantidad) junto a «Total», con la casilla de columnas de siempre. Si el Extractor edita la lista, los totales (referencias, unidades, valor total) se recalculan al pasar al documento. Catálogo PDF: «✕ Quitar» por producto antes de generar (conteo y total al instante).
- **Precio del visor opcional al editar PDFs** (2026-11-25): «precio del sistema» = el precio público del visor (SYS × multiplicador). Extractor → ✏️ Editar lista: botón para toda la lista y 💲 por línea (reversible); Catálogo PDF: casilla «Usar el precio del visor». Pedido bodega sigue con precios de solo lectura para el alistador.
- **Pulido de interfaz «impeccable»** (2026-11-25): paleta tranquila estilo macOS (grafito neutro #161618/#1c1c1e/#242426, texto #f5f5f7, grises #a1a1a6/#8e8e93, verde/rojo/amarillo tipo Apple) con dorado champaña #c4a46b (más sobrio que #c9a84c) como único acento, fuente del sistema (San Francisco en Mac/iPhone; sin Google Fonts), esquinas menos redondas (botones/chips 8 px vía `--radius-control`, sin pastillas), bordes de 1 px, títulos compactos, **iconos de línea SVG** (`icon('nombre')` en `helpers.php`, estilo Lucide, heredan el color; ya en barra inferior, encabezado, buscador, filtros, tarjetas, ficha y migas; emojis restantes en admin y mensajes JS se pasan por etapas); **modo claro estilo Apple** (2026-11-25, decisión del dueño): interruptor sol/luna en el encabezado (`assets/js/theme.js`, se recuerda en el navegador, oscuro por defecto); colores en `:root[data-theme="light"]` de `style.css`, los estilos en línea usan `var(--color-*, respaldo)` y `--rgb-*` para transparencias; Catálogo PDF y el canvas de fotos no cambian; colores solo con variables de `:root` en `style.css` (no hex sueltos nuevos), texto tenue con contraste ≥ 4.5, foco dorado visible con teclado, casillas a 16 px y botones de 44 px en celular, sin CDN ni frameworks nuevos. **2.ª pasada de contraste** (2026-11-25): un escáner (Playwright) mide el contraste de todo el texto en 25 pantallas, claro/oscuro, y ya no queda ninguno bajo 4.5 (3 si es grande); dorado del modo claro #80612a, botones dorados con `--color-on-primary`, WhatsApp verde hondo `--color-wa-btn` (#128040), colores fijos (#f87171, #fbbf24…) pasan a `--color-danger/warning/success`; resaltados más fuertes: precio en etiqueta verde, «In Stock/Out stock» con punto, código exacto y tarjetas seleccionadas con **naranja intenso** `--color-orange` (#ff9f0a oscuro / #b34700 claro) como acento secundario; iconos de línea con color por función (`.ico-<nombre>`: azul/morado/rosa/verde/naranja con `--ic-*`; en botones dorados o verdes heredan el texto).
- Stock público (2026-11-20): debajo de la foto, al lado del precio, «In Stock» en verde y «Out stock» en rojo (0 o negativo), sin la cantidad por ahora (decisión del dueño, mismo día), en tarjetas y ficha. Fuente: Stock SYS (📦 Inventario) y si no hay, STOCK de la Hoja master; producto Solo Drive sin dato SYS = no se muestra nada (`stockSql()`/`stockTag()` en helpers). Filtro «Stock: todos / Con stock / Sin stock» en todas las pantallas públicas, Catálogo PDF y Admin → Productos (sin dato de stock solo sale en «todos»).
- **Medir antes de agregar** (2026-11-23, decisión del dueño tras la auditoría): registro propio de errores (PHP y JS) y de búsquedas sin resultado en MySQL, visible en Admin → 🧾 Registro (sin Sentry: gratis y simple). Respaldo nocturno de TODA la base en Drive (`.sql.gz`) con prueba de restauración documentada (`docs/RESPALDOS.md`). Metas: 0 fatales en 7 días, menos búsquedas sin resultado.
- **Búsqueda por foto con IA de imágenes** (2026-11-10): se eligió comparar "huellas" (jina-clip-v2, servicio de pago por uso,
  centavos) sobre la huella gratis (solo reconoce la misma foto) y sobre describir la foto con IA (lenta y cara).
- **Foto ↔ producto**: el nombre del archivo es el código (o código + separador + lo que sea). "M:", "M" y "M-" son el mismo
  código. El nombre de la carpeta no cuenta. Lo que no coincide se lista para renombrar (Admin → Media, CSV).
- **Códigos combinados con «+»** (2026-11-23, decisión del dueño; reemplaza la del 2026-11-21): «S-640+S-647-3.jpg» es
  de su **propio código** «S-640+S-647-3», no del padre S-640. Un «+» seguido de otro código es parte del código
  (`isSkuBoundary()`); si no está en la hoja sale como «Solo Drive», familia «S-640+S-647» (-1 = padre).
  «X6071+caja.jpg» (texto, no código) sigue siendo de X6071. Pegar el nombre completo de la foto sigue funcionando.
- **Búsqueda por nombre exacto de archivo en todas partes** (2026-11-21, decisión del dueño): además de las búsquedas
  de siempre, cualquier buscador o lista acepta el nombre exacto de una foto. Sobre todo para **crear PDF**: hace falta
  la imagen exacta del producto, así que va esa foto y no la portada. Gana el nombre idéntico («1971-1.jpg», no «1971-1-2.jpg»).
- **Un solo flujo de enlace**: `DriveIndex::relink()` → `drive_index.matched_sku`. Portada: propia > familia > video. Todo lo
  público (galería, tarjetas, ficha, envíos) lee ese enlace. Nada de Drive en vivo al navegar.
- **Productos "Solo Drive"**: una foto cuyo nombre es un código que no está en la hoja crea el producto (nombre = código,
  marca = carpeta, sin precio). Excluidos: `IMG_`/WhatsApp, `.psd`, nombres sin dígitos, carpetas DESACTIVADOS.
  `DRIVE_PRODUCTS=0` los apaga. Vale también para un código que salió de la hoja o quedó oculto de antes (2026-11-13,
  caso M8324-1: salía la carpeta y no el producto); solo lo apagado en el admin sigue oculto. "M8324-4..jpg" = "M8324-4".
- **Activación**: solo el switch del admin (`is_active`). La hoja nunca reactiva. No se borra nada, solo se desactiva.
- **Carpetas**: se navegan como en Drive (ya no se muestran "álbumes"). Cada carpeta tiene switch mostrar/ocultar y portada al azar.
- **Carpeta fuera de la lista** (2026-11-13): en Admin → Carpetas cada carpeta tiene, aparte de mostrar/ocultar, el interruptor
  «Como carpeta». Apagado (p. ej. ECONOMICOS): la carpeta no sale en la lista de inicio ni en la de su carpeta superior, pero
  sus fotos y productos se siguen viendo y la carpeta sigue saliendo al buscar y por enlace.
- **Filtro «Carpetas» con 1 nivel** (2026-11-20, primero se probaron 2): la lista del filtro muestra solo las carpetas de
  1.er nivel (ACCESORIOS, AUTOMATICOS, CURREN…), ya no sus subcarpetas (› 427, › 427-1). Cada una trae también sus subcarpetas.
- **Carpetas "archivado" y "desactivados"** (2026-11-09): toda carpeta cuyo nombre diga archivado(s)/desactivado(s) (sin importar
  mayúsculas ni tildes) queda oculta por defecto con todo su contenido, ya indexada o nueva. Si el admin la muestra, el
  sync no la vuelve a ocultar. Mientras está oculta tampoco crea productos "Solo Drive".
- **Sync automático** en cada deploy y cada hora (`scripts/sync_loop.sh`); `AUTO_SYNC=0` lo apaga.
  Si Drive falla al listar, se reintenta y el error dice el código HTTP (401 = reconectar en Admin → Media).
- **WhatsApp = imágenes** (2026-11-09): los envíos mandan solo fotos, nunca la lista en texto. Una foto sola lleva su código
  como pie; en tandas no va texto (WhatsApp no deja un pie distinto por foto).
- **Una tarjeta por referencia** (2026-11-10): inicio, búsqueda y autocompletar muestran cada código por separado, sin la
  tira de variantes; las variantes se ven solo al abrir la ficha. Al buscar un código, el exacto sale primero marcado
  "✓ Código exacto" (con o sin "M"), y debajo las carpetas que coinciden.
- **Sin foto no se muestra** (2026-11-10): en lo público (inicio, búsqueda, sugerencias, ficha, variantes, Enviar catálogo,
  catálogo por enlace) solo salen productos con portada (foto o video de PRODUCTOS). No se desactivan: siguen en el admin y
  en 🩺 Problemas → sin foto, y aparecen solos cuando llega su foto. SQL: `archived = 0 AND cover_image_url > ''`.
- **Precio visible** (2026-11-14, reemplaza «fotos sin precio» del 2026-11-10): toda tarjeta de producto y la ficha muestran el
  PRICE_SUGGESTED de la Hoja master; sin precio sale «Sin precio en tabla». En Admin → Productos el precio se edita en la fila;
  el cambio vale solo en el visor (la Hoja master no se toca) y el sync ya no lo pisa («✏️ Editado», «↩ Hoja» lo devuelve).
  Dashboard: tarjetas «Sin precio en tabla» y «Precio editado en admin».
- **Precio público = Precio SYS × 2** (decisión del dueño 2026-11-24, reemplaza lo de KYTE de abajo): SYS es la **única fuente**.
  El Precio SYS (Admin → 📦 Inventario, columna PRICE de la Hoja master) es el **mayorista** y no se muestra, salvo que el admin
  active «Mostrar el precio mayorista» (solo en la ficha). El público ve `sys_price` (o PRICE de la hoja) × multiplicador
  (por defecto 2, configurable en Admin → 💲 Precios) en tarjetas, búsqueda, ficha y filtros (`recomputePublicPrices()` escribe
  `price_suggested`; corre al subir SYS, guardar el ajuste y en cada sync de la hoja). **KYTE ya no pone precio**: su archivo
  solo da un reporte. PRICE_SUGGESTED de la hoja se ignora. El precio editado a mano en el admin sigue mandando.
  Sin Precio SYS = «Sin precio en tabla» (se acabó el precio de la familia). Extractor: «Mostrar precio» sale marcado; Catálogo PDF:
  «Poner el precio del visor en cada foto» marcado por defecto (un texto escrito a mano en la foto lo reemplaza). Ajustes en tabla `app_settings` (migración 038).
- **Precios: SYS y KYTE (histórico, vale lo de arriba)** (decisión del dueño 2026-11-20, reemplaza «PRECIO KYTE» del 2026-11-14):
  - **KYTE** → columna **PRICE_SUGGESTED** de la Hoja master = precio que ve el público. Admin → 💲 Precios: al subir el
    Excel **se aplica solo en el visor** (precio editado; el sync suelta la marca cuando la Hoja master trae ese precio) y da
    la columna PRICE_SUGGESTED para pegar. No se cambian precios repetidos distintos, cambios de más del doble/menos de la
    mitad, ni 0. También pone precio a «Solo Drive». Código vacío en KYTE → primera palabra del Nombre.
  - **SYS** (INVENTARIO GENERAL) → columna **PRICE** (no se muestra por ahora; se usará más adelante) y STOCK.
    Admin → 📦 Inventario: al subir **se guardan al momento** Precio SYS y existencias en el visor (`sys_price`, `sys_stock`)
    y da las columnas STOCK y PRICE para pegar. Si se sube el archivo SYS en Precios, avisa que va en Inventario.
  - La columna «PRECIO KYTE» ya no se usa (si sigue en la hoja, se ignora). Fila sin PRICE_SUGGESTED → el de su familia
    (si es uno solo) → «Sin precio en tabla». El precio editado en el admin sigue ganando.
  - **Subir = escribir en la Hoja master** (decisión del dueño 2026-11-20, reemplaza «pegar a mano» del 2026-11-13): con la
    casilla «También escribir en la Hoja master» (marcada por defecto), KYTE escribe PRICE_SUGGESTED y SYS escribe PRICE y
    STOCK, solo celdas que cambian, buscando cada código en la columna SKU (`SheetWriter`). Usa la conexión de Google del
    admin; la cuenta conectada debe ser Editor de la hoja. Si falla, el visor igual queda actualizado y avisa el motivo.
- **Nombres** (2026-11-13): la hoja maestra se llama siempre **«Hoja master»**; el sistema contable es **«SYS»** (sus datos: «Stock SYS»,
  «Precio SYS»). Otro sistema, **«KYTE»**, traerá sus datos aparte más adelante.
- **Inventario SYS → Hoja master** (2026-11-13): el stock de SYS («INVENTARIO GENERAL.xlsx») se carga en la columna
  STOCK de la hoja **pegándola a mano**; el visor no escribe en la hoja. Admin → 📦 Inventario arma la columna en el orden de
  filas de la hoja y el reporte de diferencias. Cruce: código exacto primero (NO:610-1 y NO610-1 son filas distintas en ambos
  archivos), luego "M:", "M", "M-" iguales. Negativos → 0. Códigos del inventario que no están en la hoja no se agregan.
- **Códigos condenados** (2026-11-21): Admin → 🚫 Condenados, lista manual. Un código condenado no se tiene en cuenta en la
  Hoja master, «Solo Drive», enlace de fotos ni búsqueda; si estaba en el visor **se borra** (única excepción a «no se borran
  productos»). «M:», «M», «M-» = mismo código. Primero: M:8325-1. Quitar de la lista = vuelve en el próximo sync.
- **Precios del pedido** (2026-11-23): en Pedido de bodega el precio es **por unidad, en pesos colombianos** (sin decimales).
  «$130,000.00» = $130.000. Si el recibo trae el total de la línea, se divide por la cantidad.
  **El alistador no cambia precios** (2026-11-23): se ven como texto «$X c/u»; el servidor ignora cualquier precio distinto
  (conserva el guardado; código cambiado/agregado = precio del visor; «Deshacer» = precio original del pedido).
- **Resumen de cambios al alistar** (2026-11-23): al quedar listo (verde), Pedido de bodega muestra «📝 Cambios en el alistado»
  (quitados, cambiados código viejo → nuevo, menos/más cantidad, agregados, notas, unidades y totales), «📋 Copiar resumen» y
  «⬆ Volver al pedido». Sin cambios → «✅ Se alistó igual al pedido».
- **Respaldo de Pedidos bodega** (2026-11-23): siguen en MySQL de Railway (persistente, sobrevive a los deploys); **no Supabase**.
  Además: Admin → 🗄 Pedidos baja Excel/JSON y cada noche (desde las 22 h Colombia) se sube sola una copia a Drive.
- **Pedidos bodega: «Facturado»** (2026-11-24): un pedido listo (verde) tiene «🧾 Marcar facturado»; el usuario lo toca a mano
  cuando ya facturó en la otra aplicación y pasa a naranja 🟠 (pestaña «🟠 Facturados»). «↩ Quitar facturado» lo devuelve a verde.
  Se guarda en MySQL (`warehouse_orders.invoiced_at`, migración 037); sale también en el Excel de respaldo.
- **«Remisión» ahora se llama «Cotización»** (2026-11-23): título del PDF, «TOTAL COTIZACIÓN», archivo `Cotizacion_N.pdf`,
  botones, selector Tipo y Admin → 🚚 Cotización. Rutas (`/admin/remision`), tabla `doc_templates` y código interno `remision` siguen igual.
  Un título guardado «Remisión» en la plantilla se muestra como «Cotización».
- **Envío automático a un número** por WhatsApp no es posible desde la web: requeriría la API oficial de Meta (de pago).

- **Productos agrupados por categoría en v2** (2026-11-28, pedido del dueño): toda lista de productos de v2 sale con encabezados de categoría (Promocional primero, luego A-Z, «Sin categoría» al final); el orden elegido (código/precio) vale dentro de cada grupo. Sin encabezados al buscar ni con una sola categoría elegida. «Lo que más compra» (ficha del cliente) sigue como ranking.

## Funciones clave para el usuario
- Admin → Dashboard: cada tarjeta (total, visibles, desactivados, con/sin portada, actualizados hoy, fuera de la Hoja master),
  cada categoría del top y cada género abre Admin → Productos con exactamente esos productos (mismo conteo).
  Cada tarjeta tiene «⬇ Excel» y la lista «⬇ Descargar Excel»: toda la lista del filtro (no solo la página), con motivo.
- Catálogo público en grilla densa (60 por página, **una tarjeta por referencia**; contador "N referencias").
- Celular (2026-11-20): filtros plegados tras «⚙️ Filtros y orden» (los activos siguen como chips), barra de abajo con
  «⭐ Selección» y el número de fotos marcadas, ficha sin el botón repetido «Volver al catálogo», y carpetas grandes y
  Novedades muestran 60 fotos con «Cargar más». Las migas de pan (Inicio › Carpeta › …) son botones dorados que se ven y se tocan, y la flecha del encabezado dice «← Atrás».
- Ficha de producto con variantes, galería, visor grande; WhatsApp + Descargar en cada foto.
- Botón WhatsApp de cada foto: manda solo la imagen liviana (800 px) con el código como pie, sin enlace. En el computador
  copia la foto para pegarla en WhatsApp Web (Ctrl+V).
- Inicio y resultados de búsqueda/filtro: "Seleccionar" en cada tarjeta → barra abajo con "Marcar todas" (lo visible con el
  filtro), "⬇️ Descargar" y "📲 Enviar" por tandas de 10 (mismo sistema que Enviar catálogo, solo imágenes). Lo marcado se
  mantiene al hacer otra búsqueda y al pasar a otra carpeta, al inicio o a una ficha (en la misma pestaña), así se juntan
  fotos de varias páginas en un solo envío. Desde la etapa C se guarda en el dispositivo (sigue al cerrar la página) y
  "👁 Ver" abre **Mi selección** (`/mi-seleccion`): ordenar, quitar, reintentar las que no bajaron, repetir la última tanda.
  Enviar catálogo tiene "📌 Pasar a Mi selección". "📄 PDF" (barra) / "📄 Crear catálogo PDF" (Mi selección) abre
  `/catalogo-pdf`: texto opcional bajo cada código, título, contacto, logo propio, 4/6/9 por página → Compartir o Descargar.
  También «📄 Crear catálogo PDF» en el enlace `/c/…`, «📄 Crear PDF» en Enviar catálogo y «📄 PDF» en cada catálogo guardado.
  Diseño (arriba en esa pantalla): colores primario y secundario (6 combinaciones listas + selector, vista previa en
  pequeño), subtítulo, pie de catálogo para contacto y subtítulos de sección («＋ Subtítulo» en la foto donde empieza). Las fotos empiezan a bajar apenas se marcan. La galería de la ficha usa la misma
  barra (solo fotos; ya no manda pie de foto ni archivos originales pesados).
- Carpetas: cada foto es una tarjeta en la grilla (ya no se agrupan como miniaturas de variantes), con su código, WhatsApp,
  Descargar y "Seleccionar" para mandar varias (misma barra). Una carpeta que solo tiene subcarpetas (p. ej. una línea con
  14 modelos) muestra debajo las fotos de todas sus subcarpetas (hasta 300) para marcarlas sin entrar a cada una; no en la raíz.
- Compartir por WhatsApp con vista previa (foto, título, enlace) vía Open Graph (`/og/{id}.jpg`).
- "📤 Enviar fotos con lista" (antes «Enviar catálogo»; público, `/enviar-catalogo`): pegar texto (o «📷 Leer lista de una foto»: el texto de la foto se lee
  en el celular con Tesseract y se pone en la caja para revisarlo; decisión del dueño 2026-11-11: lector gratis en el
  celular, no IA de pago; si falla mucho con letra a mano, la opción es IA de imágenes) → códigos. Si un código no existe
  tal cual, se prueba con las confusiones del lector (B↔8, O/D↔0, I/L↔1, S↔5, Z↔2, G↔6) y, si da un solo código, se usa
  y se avisa «🔤 Corregidos: M:B363-3 → M:8363-3» (pedido del dueño 2026-11-11: confundía la B con el 8) → galería de fotos (tocar = marcar/desmarcar).
  "⬇️ Descargar N fotos" (Android/PC: descargas; iPhone: Compartir → Guardar imágenes) y luego se mandan desde
  WhatsApp (📎 → Galería, hasta 100). "📲 Enviar por tandas": las fotos bajan en segundo plano; el botón verde se activa cuando la
  tanda siguiente (10) está completa ("Preparando tanda 2 de 3: 6/10" mientras tanto). 📲 en cada foto = solo esa.
  Si una foto no baja (3 intentos), se desmarca, se avisa cuál y se sigue con las demás. Fotos a 800 px con copia en disco
  (`storage/send_cache`).
  Decisión del dueño 2026-11-09: ofrecer las dos vías; ir foto por foto era lento y el lote de 30+ fallaba.
- "🧾 Extractor" (`/extractor`, en el inicio del computador y en Enviar catálogo): subir un recibo o pedido PDF → código,
  cantidad y precio; «Revisión» (✓ si cuadra con Total, artículos y unidades del PDF, o la lista de lo que no cuadra), datos
  del pedido, Mapa del PDF; mostrar precio y precio con descuento (40 % por defecto), Organizar, «✏️ Editar lista» (código, cantidad, precio, ✕ quitar, ➕ agregar; «↩ Volver a lo del PDF»), Copiar para Excel. «📷 Ver
  fotos en el visor» abre Enviar catálogo con esos códigos (encontrados/no encontrados, PDF, WhatsApp, Mi selección).
  «🧾 Lista pedido» (al lado) abre `/lista-pedido`: PDF del pedido con cliente, fecha, total de ítems, unidades y valor
  total tal como vienen en el PDF, y cada línea con foto, código y cantidad (no editables); sin foto → «Foto no disponible».
- Descarga original (`/api/download`): si el token de Google falta, baja el archivo público de Drive.
  "Drive not connected" = reconectar en Admin → Media (caducó y se reconectó el 2026-11-09).
- Búsqueda: el código exacto primero ("8363-3" = "M:8363-3"), luego los que empiezan por él y el resto; carpetas cuyo
  nombre coincide (también como código), arriba o, si el código existe, justo debajo de su tarjeta. Filtros (2026-11-20) en inicio, búsqueda, carpetas y Novedades: varias marcas, categorías y carpetas a la vez + precio, todo combinable y en la URL; el texto busca también por marca, color y nombre de carpeta; si no encuentra nada,
  "¿Quisiste decir…?" con los códigos y marcas más parecidos.
- Nombre exacto de un archivo de Drive, en todas partes (2026-11-21): si lo pegado no es ningún código pero es el nombre
  de una foto («S-640+S-647-3.jpg»), sale el producto de esa foto **con esa misma foto**: buscador y autocompletar,
  **Catálogo PDF** («🔎 Armar con filtros»), Enviar catálogo y Lista pedido (esa foto va primera), lista de varios
  códigos, la ficha (`/producto/…`), Admin → Productos y «¿Por qué no sale la foto?». Además de las búsquedas de siempre.
- Navegación (2026-11-11): en el celular, botón **←** junto al logo en todas las páginas menos el inicio (vuelve a la
  pantalla anterior; si se llegó por un enlace de fuera, va a la página de arriba). **Migas de pan** «Inicio › Sección ›
  Página» en Mi selección, Catálogo en PDF (la del medio dice de dónde vino la lista), Enviar catálogo y Novedades;
  carpetas y ficha ya las tenían (carpetas ahora con ›).
- Todo el visor y el admin se revisan a 320/360/375 px (celular): sin scroll lateral, letra legible, botones de dedo.
- Celular (etapa 2): barra abajo tipo app (Inicio, Buscar, Carpetas, Enviar); buscador pegado arriba en una fila con ✕
  para borrar y 📷 al lado; carpetas del inicio de 3 en 3; "Seleccionar" es un círculo sobre la foto. El computador no cambia
  (solo gana la ✕ del buscador).
- Admin: Productos (activar/desactivar), Carpetas (ocultar), Sincronizar (hoja + Drive, "¿Por qué no sale la foto?"), Media,
  Problemas (todo lo que impide que salga una foto, con motivo y ruta).
  Sincronizar muestra hoja y Drive por separado (último éxito con qué cambió, último error y "🔁 Reintentar"); solo corre
  una sincronización a la vez.
  Admin → 📦 Inventario: subir el Excel SYS (guarda Precio SYS y existencias en el visor), ver diferencias y bajar STOCK y PRICE para pegar.
  Admin → 💲 Precios: Excel de KYTE → PRICE_SUGGESTED, se aplica en el visor al subirlo. SYS (precio → PRICE) va en Inventario.

## Pendiente / ideas
- **Catálogo en PDF** (`docs/PLAN_PDF.md`, aprobado 2026-11-11): P1 (#52) y P2 (#53) hechas. Probar en Railway con fotos
  reales y compartir a WhatsApp (Android/iPhone). P3 (pegar «código precio») opcional, sin pedir.
- **Búsqueda por foto** (#48-#50): `JINA_API_KEY` puesta en Railway (producción) el 2026-11-10 y la búsqueda ya responde.
  La primera vez prepara ~4400 portadas (ciclo propio cada 5 min, varias horas según el límite de la clave); el avance
  sale en la ventana de resultados y en Admin → Sincronizar. Confirmar que termine y que los parecidos sean buenos.
- Probar en Railway la vista previa de WhatsApp con enlaces nunca compartidos (WhatsApp cachea por URL).
- Ideas técnicas en `docs/RENDIMIENTO.md` → "Pendiente / ideas".
- Plan de mejoras para distribuidores (`docs/PLAN_MEJORAS.md`): etapas A-C hechas, D-I en el PR #42 (el dueño pidió hacerlas seguidas y fusionar al final; respaldo del main en la rama `respaldo-2026-11-10`). J (app instalable) sigue pausada.
  Reemplaza las etapas 5 (app instalable, pausada) y 6 (búsqueda) del plan UX.

## Historial (1 línea por PR)
- 2026-12-14 (v2): portados de main al Extractor y la Cotización: #207 (cantidad pegada a la descripción), #208 (encabezado sencillo en páginas 2+), #215 (normaliza guiones y «+»), #220 (precio c/u y total por defecto, orden por código), #221 (descuento en % o valor con subtotal/descuento/total, pantalla y PDF). Omitido #222 (la landing de v2 no tiene botón Extractor en el encabezado). `node tests/extractor_test.mjs` sin fallas.
- 2026-12-09: importador KYTE/precios: si el código viene vacío y la 1.ª palabra del nombre no tiene números («RELOJ JESOU…», «KIT…», «CARA»), la fila NO se usa (queda en `sin_codigo` de `PriceImport::parseItems`). 58 filas así en «Productos (25)»; necesitan su código real del Excel SYS. Pendiente: quitar la fila «RELOJ» de la Hoja master (a mano, con respaldo).
- 2026-12-09: enlace foto ↔ código «inteligente» (decisión del dueño): un nombre descriptivo con el código COMPLETO dentro («Reloj bicolor M8445-3 en soporte negro-1.png» → M:8445-3; «M_8445-1» igual) enlaza con calidad 1; nunca al padre ni a otra variante, dos códigos distintos = sin enlace, si no lo encuentra no inventa. Códigos sin números («RELOJ») ya no reclaman archivos con sufijo (`matchCodeInsideName()` en helpers). Pendiente con el dueño: quitar la fila «RELOJ» de la Hoja master y que el importador KYTE no use palabras sin números como código.
- 2026-12-02 (v2): Tienda y Vender comparten la misma lista por categorías (sin carpetas de Drive) y las mismas mejoras: tocar la foto suma 1 al pedido (con contador sobre la foto; en la tienda «Ver detalle» queda aparte), chips ✕ de filtros activos y «Quitar X» si hay 0 resultados, orden «Novedades» (por `drive_index.first_seen_at`, `onuevos=1` en `/api/pedido/explorar`), «Inventario actualizado hace X» (`inventoryUpdatedLabel()`). Las categorías nuevas de KYTE se leen del mismo campo `products.category`. Sin probar con MySQL local (probar en sistemakino).
- 2026-12-02 (v2): lista manual de Inventario con miniatura, nombre enlazado a la ficha, «Editar» (→ Productos) y arreglo móvil del botón Guardar. El ajuste manual solo cambia `products.sys_stock` (no escribe la Hoja master).
- 2026-12-02 (v2): Inventario abre primero con la lista de productos y filtros (corrección manual); pasos, tarjetas, carga SYS y cargas quedan debajo.
- 2026-12-02 (v2): paleta azul noche/rojo Kino y Segoe UI del informe en todo el sistema.
- 2026-12-02 (v2): 12 arreglos del informe de usuarios UX (cartera, envío honesto, bodega en servidor, guardado, sesiones, textos).
- Rama `claude/project-thread-logwox` (2026-11-28, sobre v2): **automatización SYS**: aviso rojo arriba de cada pantalla v2 (Admin/Dev/Facturación) si la última carga SYS aplicada tiene más de `INVENTORY_STALE_MINUTES` (60); `POST /api/inventario/subir` para el agente (token `INVENTORY_UPLOAD_TOKEN`, mínimo 9000 filas, sin reprocesar el mismo archivo). Falta: el agente que descarga de SYS (escritorio remoto) y definir quién exporta y cuándo. Shopify Poedagar ya se actualizó a mano el 2026-11-27 (×2,8).
- 2026-11-27 (v2): Clientes: ficha `/clientes/{id}` (deuda, pedidos, comprado, promedio, lo que más compra, historial) y «+ Nuevo pedido» que abre Vender con el cliente ya puesto. El vendedor solo ve los suyos.
- 2026-11-27 (v2): Vender: al elegir un cliente que ya compró sale «Último pedido … ↻ Repetir» (suma sus productos al carrito; ruta `/clientes/ultimo`, el vendedor solo ve los suyos).
- 2026-11-27 (v2): Pedidos más intuitivo: columna «Siguiente paso» con botón directo por rol, «Le toca a», antigüedad en la etapa (ámbar >1 d, rojo >3 d) y filtro «⚡ Me toca a mí». Plan A+B+C aprobado (B Vender, C Clientes pendientes).
- 2026-11-24: precio público = Precio SYS × multiplicador (configurable); KYTE solo reporte; precio por defecto en Extractor y Catálogo PDF; mayorista opcional en ficha.
- #1–#7 (oct 2026): carpetas como en Drive (todos los niveles), códigos con prefijo M:/M/M-, búsqueda tolerante,
  hoja maestra como única fuente + activación solo en admin, familias bajo el código -1, visor responsive.
- #8: migración única que activa todos los productos; contador referencias/familias.
- #9: enlace único foto ↔ producto (`DriveIndex::relink`, `matched_sku`).
- #10: sync automático en deploy + cada hora.
- #11: productos "Solo Drive" desde archivos de Drive.
- #12: catálogo en grilla densa. #14: ficha en móvil sin bloque vacío.
- #13: compartir por WhatsApp con vista previa; WhatsApp + Descargar en cada foto.
- #15: módulo público "Enviar catálogo por lista".
- #16: descarga con respaldo público si Drive está desconectado.
- #17: contador de carpetas ocultas igual que la lista (no borra ajustes viejos).
- #18: este archivo de avances + regla de actualizarlo (CLAUDE.md).
- #19: Enviar catálogo: botón "Enviar todo el lote" (fotos marcadas juntas), marcar/desmarcar todos, "📲 Este".
- #20: repaso móvil: barra "Enviar por WhatsApp" ya no tapa la pantalla (y aparece en la galería de la ficha), encabezado sin
  choques, letra de tarjetas más grande, menú del admin completo en 2-3 filas, Enviar catálogo usable en el celular, error JS del inicio.
- #21: Enviar catálogo: botón 📲 por fila (comparte solo esa foto); se quitan los botones verdes de lote y "N de M".
- #22: Enviar catálogo en galería: guardar las marcadas en el celular + enviar por tandas de 20; fotos a 1200 px.
- #23: Enviar catálogo: tandas de 10 fotos por toque (antes 20), pedido del dueño.
- #24: Enviar catálogo: arreglo "Failed to fetch" y tandas sin esperas (comparte lo ya bajado), fotos a 800 px, caché en disco.
- #25: Enviar por tandas: el botón verde aparece solo cuando la siguiente tanda de 10 está lista (pedido del dueño).
- #26: ficha en el celular: la foto ya no sale corrida a la derecha con muchas fotos (la tira de miniaturas estiraba la columna);
  en el celular las miniaturas de la ficha van en cuadrícula (5 por fila, sin deslizar; tocar una sube a la foto grande).
  Enviar catálogo: las miniaturas muestran la foto entera (no recortada).
- #27: Admin → Sincronizar: última sincronización de la hoja con éxito (y último error) guardada en `sync_status`; conteo
  códigos de la hoja vs "Solo Drive", visibles, y filas de la hoja sin precio o sin nombre.
- #28: carpetas "archivado" ocultas por defecto (`isArchivedFolderName`, `DriveIndex::hideArchivedFolders` en cada sync); el
  mensaje de Sincronizar portadas dice cuántas hay y cuántas quedan ocultas.
- #29: la misma regla oculta por defecto las carpetas "DESACTIVADOS" (antes solo no creaban productos "Solo Drive").
- #30: la regla de carpetas archivado/desactivados se aplica al arrancar (paso `carpetas`, solo BD) y al inicio de
  Sincronizar portadas, sin esperar a la hoja ni a Drive (antes solo corría tras recorrer todo Drive).
- #31: compartir por WhatsApp desde el catálogo: marcar varias en inicio/búsqueda y enviar por tandas de 10 (`wa_batch.js`);
  botón WhatsApp de cada foto = imagen liviana + código; Enviar catálogo ya no manda la lista en texto en las tandas.
- #32: carpetas en grilla de fotos (una tarjeta por archivo, ordenadas por nombre) con marcar varias para WhatsApp.
- #33: carpeta con solo subcarpetas: grilla con las fotos de todas sus subcarpetas para marcar y compartir.
- #34: etapa 1 de velocidad: sin bcrypt en cada petición (servidor ~60 ms → 2-28 ms por página), fotos de tarjeta a
  200/400 px según pantalla y prioridad a las primeras, preconexión a Google arreglada, Atrás instantáneo en búsqueda y
  carpetas, JS de las páginas en archivos cacheables (ficha 57 KB → 20 KB). La búsqueda en BD ya tardaba ~2 ms: sin cambios.
- #35: etapa 2, celular más claro: barra inferior tipo app, buscador fijo arriba en una fila (✕ y 📷), encabezado sin
  botones repetidos, carpetas compactas (inicio y búsqueda), "Seleccionar" como círculo sobre la foto.
- #36: etapa 3, envío más rápido: lo marcado sigue al cambiar de página (sessionStorage), la galería de la ficha usa la
  misma barra y fotos livianas (antes bajaba los originales al tocar Enviar, máx. 10), precarga de 6 en 6, la barra de envío
  queda encima de la barra inferior del celular.
- #37: etapa 4, estética: se quitan del CSS 76 reglas muertas (~10 KB), un solo verde WhatsApp y un solo dorado (tokens
  `--color-wa*`, `--color-primary-light`), avisos con la misma paleta, brillo de "cargando" en los recuadros de foto, y en el
  computador Buscar + "📷 Escanear" en una fila. Capturas de 28 páginas (375/1280 px) antes y después para no romper nada.
- #38: `docs/PLAN_MEJORAS.md`: plan de mejoras para distribuidores (qué ya existe, qué quitar, etapas A-J). Solo documento.
- #39: etapa A, sync seguro: un solo sync a la vez (hoja, Drive, cron, webhook; `acquireSyncLock`), Drive guarda último
  éxito/error en `sync_status` con archivos nuevos/quitados y portadas, Admin → Sincronizar los muestra por separado con Reintentar.
- #40: etapa B, búsqueda y filtros: filtros en la BD (marca, categoría, precio, con foto) con chips ✕, "¿Quisiste decir…?"
  para códigos mal escritos; se quitan los chips de categoría client-side (`category-filters.js`).
- #41: etapa C, Mi selección: lo marcado se guarda en el dispositivo (localStorage), pantalla `/mi-seleccion` (orden, quitar,
  1 foto por código, estado por foto, reintentar, repetir última tanda), "Marcar todas (esta vista)", Enviar catálogo → Mi selección.
- #42: etapa D, limpieza: fuera el modal "Buscar lote" (no tenía botón; lo hace Enviar catálogo), `/api/batch-search`,
  `/api/drive-folders` (sin uso, llamaba a Drive en vivo), Admin → Álbumes (sin enlace), el código viejo de precaché (el cron
  `precache-drive` sigue y hace lo mismo que `sync-covers`) y restos de "álbum" en JS (~700 líneas, 317 de CSS). Arreglo: el
  cron de Drive ya no corre sin `?token=` (una sesión sin token pasaba el control).
  Se dejan: `media_search_cache`/`drive_cache` (los usa el camino de respaldo y la visibilidad) y las tablas viejas sin código.
- #42 (etapa E): catálogos guardados en el dispositivo dentro de Mi selección (guardar como, abrir, actualizar, duplicar,
  renombrar, borrar); avisa cuántas fotos de cada catálogo ya no están (`/api/fotos-vigentes`).
- #42 (etapa F): "Cómo salen las fotos" en Mi selección: foto sola o con su código abajo (se arma en el celular), con vista
  previa; vale para Guardar y Enviar por tandas. Precio: no por ahora (decisión del dueño 2026-11-10).
- #42 (etapa G): Admin → 🩺 Problemas: sin foto, foto en carpeta oculta, archivos sin código y datos incompletos de la hoja,
  con motivo, ruta en Drive y CSV; "¿Por qué?" abre el diagnóstico del código en Sincronizar.
- #42 (etapa H): Novedades (`/novedades`, 7/30/90 días) con `drive_index.first_seen_at` (migración 026; re-sincronizar no
  cuenta como nuevo; lo de antes queda sin fecha). Enlace en el inicio si hay fotos nuevas esta semana.
- #42 (etapa I): catálogo por enlace `/c/{código}` (migración 027 `shared_catalogs`): se crea desde Mi selección con nombre y
  contacto opcional; muestra siempre la foto vigente; actualizar/desactivar solo desde el dispositivo que lo creó.
- #43: una tarjeta por referencia (sin tira de variantes) en inicio, búsqueda y autocompletar; búsqueda con el código exacto
  primero (con o sin "M") y sus carpetas debajo.
- #44: fotos que se iban a un código oculto escrito igual al archivo (p. ej. "M8291-1-A.jpg" → producto viejo oculto "M8291-1"
  en vez del visible "M:8291-1"). Ahora en el enlace gana el producto visible. La regla de nombres no cambió.
- #45: en las carpetas, una foto sin código (IMG_…, WhatsApp…) llevaba a `/producto/IMG_…` y salía vacío. Ahora solo enlaza a
  la ficha si la foto tiene producto visible (`drive_index.matched_sku`); si no, abre la foto en grande. Enlaces viejos a un
  archivo sin producto redirigen a su carpeta. La regla de nombres no cambió.
- #46: lo público solo muestra productos con foto o video en PRODUCTOS (los demás quedan en el admin, sin desactivarlos).
- #48: búsqueda por foto. Ícono de cámara dentro de la caja de búsqueda (inicio y búsqueda): tomar o subir una foto muestra los
  30 productos visibles más parecidos. Huellas de las portadas en `image_embeddings`, preparadas por el sync. Requiere `JINA_API_KEY`.
- #49: búsqueda por foto: la ventana avisa "N de M fotos listas" mientras se preparan (sin ninguna lista no gasta tokens), la
  preparación corre en su propio ciclo cada 5 min (no espera la hora) y Admin → Sincronizar muestra la última vuelta y errores de Jina.
- #47: reconectar Google Drive más robusto: si la sesión del admin caducó, tras el login sigue con la vuelta de Google;
  los errores se ven en Admin → Media con la causa; se conserva el refresh_token si Google no manda uno nuevo. «Conectar» avisa si `GOOGLE_REDIRECT_URI`
  apunta a otro dominio (causa real del fallo del 2026-11-10: el sitio es `viewfinder-k.up.railway.app`).
- #50: búsqueda por foto: el 2026-11-11 salía "No se pudo analizar la foto" sin saber por qué. Ahora la ventana dice la causa
  (sin saldo en Jina, clave mala, muchas búsquedas) y `/buscar-foto/estado` muestra el avance y el estado sin entrar al admin.
- #51: `docs/PLAN_PDF.md`: plan del catálogo en PDF con textos del cliente (etapas P1-P3). Solo documento.
- #52: etapa P1 del PDF: `/catalogo-pdf` desde la selección (texto por código recordado en el dispositivo, logo propio, 4/6/9 por página, Compartir/Descargar; jsPDF 4.2.1 en `assets/vendor`).
- #53: etapa P2 del PDF: botón en el enlace `/c/…`, en Enviar catálogo (las marcadas) y en cada catálogo guardado; la lista va a `/catalogo-pdf?desde=lista` sin cambiar Mi selección. Además, diseño del PDF: franja de color con logo/título/subtítulo, colores primario y secundario, subtítulos de sección y pie de contacto (el campo «Contacto» pasó al pie).
- #54: navegación: botón ← Atrás en el encabezado del celular y migas de pan (`breadcrumbs()`) en Mi selección, Catálogo en PDF, Enviar catálogo y Novedades.
- #55: Enviar catálogo: «📷 Leer lista de una foto» (Tesseract.js 6 en `assets/vendor/tesseract`, en el celular, sin CDN ni servidor; ~6 MB la primera vez).
- #56: Enviar catálogo: un código que no existe tal cual se corrige con las confusiones típicas del lector de fotos (B↔8, O↔0, I↔1, S↔5…) si da un solo código; se muestra qué se corrigió.
- #57: PDF: botón «Abrir foto» (activado por defecto) bajo cada foto con enlace oculto a la foto en Google Drive.
- #58: «🧾 Extractor» de pedidos PDF en `/extractor` (pdf.js en el dispositivo, port de la app Flask) y
  «📷 Ver fotos en el visor» → Enviar catálogo. Probado con 5 recibos reales: total, artículos y unidades cuadran.
- Rama `claude/project-thread-joh3t8`: el Extractor también lee la cotización en tabla (COTIZACION No …), detectada sola;
  probado con la 00106511 (CURREN COLOMBIA): 195 líneas, 310 unidades, $15,174,000 cuadra con el TOTAL. Además, en Lista
  pedido el dueño elige con casillas qué datos salen en el PDF (n.º, cliente, fecha, ítems, unidades, valor, recuadro
  «Revisar»; se recuerda en el dispositivo) y si usar lo contado en las líneas cuando el PDF no trae ítems/unidades
  (sale «195 (contado)»). También elige las columnas de la tabla: N.º, Foto, Código, Producto, Cantidad, Precio, Total
  (Producto/Precio/Total solo si el PDF los trae). Si caben en media hoja salen dos tablas lado a lado; si no, una a todo
  el ancho. Sin la columna Foto las filas son bajas (~23 por página).
- Rama `seguridad-y-fotos-jpeg` (auditoría 2026-11-12): `/api/download` solo baja archivos del índice no ocultos (antes, cualquier
  archivo del Drive del dueño); login del admin con límite (10 fallos/15 min por IP) y cookie HttpOnly/Secure/SameSite;
  fotos grandes (≥ 600 px) pedidas en JPEG a lh3 (`-rj`): un PNG de 826 KB pasa a 147 KB.
- Rama `limpieza-codigo-viejo` (auditoría 2026-11-12): fuera Composer y phpspreadsheet (nada los usaba), extensión zip y la
  caché de ZIP del admin, `plantilla_catalogo.csv`, `desktop.ini`, `scripts/populate_parents.php` y las notas viejas.
- Rama `claude/project-thread-wdaaf8`: el dueño no encontraba cómo bajar las fotos: «💾 Guardar» pasa a «⬇️ Descargar» (destacado)
  en la barra de selección y en Enviar catálogo; «⬇️ Descargar todas (N)» arriba en Mi selección; en el celular la barra de
  Enviar catálogo ya no queda tapada por el menú de abajo. Usa `/enviar-catalogo/foto` (no `/api/download`).
- Rama `lista-pedido`: «🧾 Lista pedido» en el Extractor → `/lista-pedido` (PDF de pedido: encabezado con los datos del PDF,
  tabla con bordes foto | código | cantidad, 13 por página, como la proforma que mandó el dueño). Piezas comunes de PDF movidas a `assets/js/pdf_shared.js` (el Catálogo en PDF las usa
  igual). Probado con 5 recibos reales (#c-5845, #c-5856, #c-5865, #c-5867, #c-5868) contra las fotos de producción.
- Rama `lista-pedido-2-columnas`: Lista pedido en dos tablas lado a lado (~26 referencias por página; el pedido de 184 líneas
  pasa de 15 a 8 páginas), pedido del dueño para ahorrar páginas.
- Rama `claude/project-thread-joh3t8` (2.ª parte): Remisión (factura en tabla, azul) separada de Lista pedido (recibo, negro y
  dorado); NIT, dirección, ciudad, teléfono y vendedor leídos de la factura. Probado con la 00106511 y el recibo #c-5872.
- Rama `claude/project-thread-4us9xl`: un código con foto fuera de la hoja (fila vieja oculta, p. ej. M8324-1) vuelve a salir
  como «Solo Drive» en la búsqueda; el punto final del nombre ya no crea duplicados («M8324-4.», «M8324-4-A.»).
- Rama `claude/project-thread-shhu3r`: interruptor «Como carpeta» en Admin → Carpetas (saca la carpeta de inicio y de su carpeta
  superior sin ocultar su contenido ni quitarla de la búsqueda). Migración 029.
- Rama `claude/project-thread-joh3t8` (3.ª parte, 2026-11-13): «Lista pedido» → «Lista Bodega», total de la Remisión también al
  final y botón «👁 Previo» (pdf.js pinta el PDF en la página). Probado con la 00106511 y el recibo #c-5872.
- Rama `claude/project-thread-0x6ypn` (2026-11-13): el botón «📤 Enviar catálogo» pasa a «📤 Enviar fotos con lista» (también título,
  migas y enlaces de esa página; la ruta `/enviar-catalogo` no cambia).
- Rama `claude/project-thread-joh3t8` (4.ª parte, 2026-11-13): en Lista Bodega y Remisión, cada foto del PDF es un enlace a la
  foto en Drive (`drive.google.com/file/d/{id}/view`), igual que «Abrir foto» del Catálogo en PDF.
- Rama `claude/project-thread-fyz6a4` (2026-11-13): se quita el botón «📷 Escanear» (QR) del buscador del inicio. Solo se abría
  desde ahí, así que también se borra `assets/js/qr-scanner.js` y sus estilos. La 📷 de búsqueda por foto sigue.
- Misma rama (2026-11-13): las carpetas se muestran sin su número de orden («2.CURREN» → «CURREN») en el inicio, la búsqueda,
  la vista de carpeta y las migas, con `folderDisplayName()`. El orden sigue igual; el admin muestra el nombre completo.
- Rama `claude/project-thread-453d9a` (2026-11-13): Admin → 📦 Inventario (`/admin/inventario`): sube el Excel/CSV de existencias,
  lo cruza con la hoja y da la columna STOCK para pegar + reporte (duplicados, negativos, faltantes, precio distinto).
- Misma rama (2026-11-13): las descargas de Inventario salen en Excel real (.xlsx, `XlsxWriter.php`, sin librerías) porque el CSV
  se abría todo en la columna A; el reporte trae la pestaña «Léeme» (qué significa y qué hacer) y una pestaña por tipo, con títulos claros.
  Textos con los nombres del dueño: «Hoja master» y «SYS» (pantalla, Excel y nombres de archivo).
- Rama `claude/project-thread-705w0p` (2026-11-13): tarjetas del Dashboard clicables → listado filtrado; filtros nuevos
  `estado=conportada|sinportada|hoy` y `genero` en `adminProductFilter()`.
- Misma rama (2026-11-13): arreglo del Dashboard descuadrado tras #74 (una tarjeta quedó sin cerrar y los enlaces corridos).
- Rama `claude/project-thread-629dae` (2026-11-14): precio en tarjetas y ficha («Sin precio en tabla»), precio editable en
  Admin → Productos (migración 030: `price_sheet`, `price_manual`), tarjetas del Dashboard.
- Rama `claude/project-thread-sf5b5e` (2026-11-14): Admin → 💲 Precios (`/admin/precios`, `PriceImport.php`); el sync quita
  `price_manual` cuando la Hoja master ya trae el mismo precio. Primer archivo: «Productos 19.xlsx» de KYTE.
- Misma rama (2026-11-14): descarga «Columna nueva PRECIO KYTE» (precio tal cual de KYTE por fila de la Hoja master).
- Misma rama (2026-11-14): el visor muestra PRECIO KYTE (`MasterSheet::parse`, `price_column`); Admin → Precios compara contra esa columna.
- Misma rama (2026-11-14): rastreo de precios: todo lo público lee `price_suggested` (PRECIO KYTE o editado en admin); catálogo PDF (lo escribe el usuario) y Extractor / Lista Bodega / Remisión (precio del PDF del pedido) no usan el precio del visor, a propósito. Solo se corrigieron comentarios.
- Misma rama (2026-11-14): respaldo de precio por familia y PRICE_SUGGESTED (`MasterSheet::fillMissingPrices`); precios de KYTE para «Solo Drive».
- Rama `claude/project-thread-rd9wya` (2026-11-14): Remisión con plantilla editable (`/admin/remision`, `RemisionTemplate.php`,
  tabla `doc_templates`, migración 031) y diseño negro/rojo con logos según el modelo del dueño.
- Rama `claude/project-thread-tvhp25` (2026-11-20): fotos más grandes (tarjetas 190 px mínimo en PC; Admin → Productos 96 px) y filtros inteligentes en todas las pantallas públicas (`filter_bar.php`: varias marcas/categorías/carpetas, precio, texto por marca/color/carpeta) y en Admin → Productos (carpeta, precio, texto por palabras).
- Misma rama (2026-11-20): Catálogo PDF con fotos más grandes (opción 1 o 2 fotos por página, lista en pantalla 120 px) y catálogos filtrados: «🔎 Armar con filtros» en el generador y «📄 Catálogo PDF con esto» en la barra de filtros (`/catalogo-pdf/lista`).
- Rama `claude/project-thread-tvhp25` (2026-11-20, tras #82): filtros con «Ordenar» (código A→Z, precio mayor→menor y menor→mayor) y «Contiene la palabra» (nombre del producto o del archivo en Drive) en todas las pantallas, catálogo PDF y Admin → Productos.
- Rama `claude/project-thread-tvhp25` (2026-11-20, tras #83): búsqueda y filtros lentos (30+ s, la app se colgaba) → índice de búsqueda guardado por producto (migración 032, `SearchIndex`), rehecho en cada sincronización; ahora ~0,04 s.
- Misma rama (2026-11-20, tras #84): el deploy de #84 no pasó el healthcheck (la primera visita armaba el índice y el ALTER podía esperar sin fin a las consultas lentas del contenedor viejo). Ahora el índice lo arma solo el sync en segundo plano, las páginas nunca; migraciones con tope de espera de 20 s y reintento en el sync.
- Rama `claude/project-thread-tvhp25` (2026-11-20, tras #85): «Ordenar» separado en dos que se combinan: Precio (mayor/menor) y Código (A→Z / Z→A); con ambos, primero precio y a igual precio por código.
- Rama `claude/project-thread-24a45y` (2026-11-20, tras #86): optimización sin cambios visibles: inicio con 7 consultas en vez de 31 (portadas de carpetas en una sola, página cortada en MySQL), opciones de filtros guardadas 2 min, búsqueda por foto sin saldo reintenta cada hora (no cada 5 min), `.dockerignore` (sin `.git` ni docs en el contenedor), 4 funciones sin uso quitadas.
- Rama `claude/project-thread-xsk99w` (2026-11-20): Admin → 📋 Hoja master (`/admin/hoja`): previo de la tabla de la hoja (todas las columnas, qué campo del visor llena cada una, buscador) junto al nombre actual en el visor. El nombre sale de NAME (vacía o Solo Drive → el código).
- Rama `claude/project-thread-2f2p99` (2026-11-20): precios simplificados: KYTE → PRICE_SUGGESTED (público, se aplica al subir), SYS → PRICE (guardado, no público) + STOCK; fuera «PRECIO KYTE». Migración 033 (`sys_price`, `sys_stock`, `sys_at`).
- Misma rama (2026-11-20, tras #89): subir KYTE/SYS también escribe sus columnas en la Hoja master (`src/services/SheetWriter.php`, API de Sheets con la conexión de Google del admin).
- Rama `claude/project-thread-s1i6yo` (2026-11-20): los PDF (Catálogo, Lista Bodega, Remisión) se pueden renombrar antes de Descargar/Compartir: casilla «📝 Nombre del archivo» con el nombre sugerido; si se escribe uno propio se mantiene al rehacer el PDF (`KinoPdf.setName/named`).
- Rama `claude/project-thread-slbho8` (2026-11-20): celular más rápido de usar: filtros plegados, «⭐ Selección» con contador en la barra de abajo, ficha sin botón repetido, «Cargar más» (60 en 60) en carpetas y Novedades; migas de pan como botones dorados y botón «← Atrás» con texto.
- Rama `claude/proyecto-ce9a49` (2026-11-20): filtro «Carpetas» solo con 2 niveles (fuera las subcarpetas por referencia como 427 › 427-1); `SearchIndex::rebuild()`.
- Misma rama (2026-11-20, tras #93): el filtro «Carpetas» queda con 1 solo nivel (decisión del dueño).
- Rama `claude/project-thread-n7lzzo` (2026-11-20): «Drive no respondió al listar carpetas»: el listado del sync reintenta
  (2/4/8 s, 60 s de espera, renueva el token si vence a mitad), parte la consulta en 4 si sigue fallando y el error muestra el motivo (HTTP/Google).
- Rama `claude/project-thread-7o7t14` (2026-11-20): stock al lado del precio (verde con cantidad, rojo en 0) en inicio, búsqueda, carpetas, Novedades y ficha; sin consultas extra. Filtro Con stock / Sin stock / Todos.
- Misma rama (2026-11-20, tras #96): el stock público ya no muestra la cantidad, solo «In Stock» (verde) / «Out stock» (rojo); el filtro sigue igual.
- Rama `claude/search-file-s640-s647-5c99af` (2026-11-21): el buscador encuentra una foto por su nombre completo de archivo
  («S-640+S-647-3.jpg», dos códigos unidos con «+», que no es ningún código): `skusByFileName()` busca el archivo en
  `drive_index` y muestra el producto al que está enlazado, con esa foto en la tarjeta. Vale en `/buscar`, en el
  autocomplete y en una lista de varios códigos.
- Misma rama y PR #98 (2026-11-21): búsqueda por nombre exacto de archivo en todas partes, con la foto exacta
  (`photosByFileName()`): Catálogo PDF, Enviar catálogo, Lista pedido, lista de códigos, ficha, Admin → Productos y
  «¿Por qué no sale la foto?». Gana el nombre idéntico sobre «nombre + sufijo».
- Rama `claude/ficha-galeria-nombre-archivo` (2026-11-21, tras #98, probado en producción): la ficha abierta por nombre
  de archivo (`/producto/S-640+S-647-3.jpg`) salía con la galería vacía (pedía `/api/media/S-640+S-647-3`); ahora la pide
  con el código del producto (S-640). Todo lo demás de #98 probado en producción y bien.
- Rama `claude/project-thread-7pcp5a` (2026-11-21): Admin → 🚫 Condenados (migración 034 `condemned_codes`, empieza con M:8325-1): la hoja, «Solo Drive», el enlace de fotos y la búsqueda de carpetas ignoran esos códigos y el producto se borra.
- Rama `claude/project-thread-8eqa8h` (2026-11-21): CLAUDE.md con encabezado estándar, comandos locales, orden del sync y reglas de migraciones/`env()`.
- Rama `claude/project-thread-9skz3c` (2026-11-21): plan del módulo «📦 Pedido de bodega» (`docs/PLAN_PEDIDO_BODEGA.md`: panel con checklist desde Lista Bodega/Remisión, «Chequeado por», cambiar producto/cantidad con total final recalculado, PDF «Pedido finalizado» con nombre editable; etapas B1-B3). Aprobado por el dueño; B1+B2 construidas: `/pedido-bodega`, botón en Lista Bodega, PDF «Pedido finalizado».
- Rama `claude/project-thread-fgxt9p` (2026-11-21, etapa B3 hecha): «📋 Pedidos a alistar» (`/pedidos-alistar`, migración 035 `warehouse_orders`). Lista Bodega → «📦 Enviar a pedidos a alistar» guarda el pedido en el servidor (no duplica el mismo). La lista muestra en rojo los pendientes (abren el checklist) y en verde los listos (abren para verificar y descargar el PDF con nombre editable). El avance del checklist se guarda en el servidor (otro celular lo continúa). Botón «📋 Pedidos a alistar» arriba en Extractor, Lista Bodega y el panel. Sin clave y sin borrar pedidos (por ahora). También: en celular la barra «Finalizar» ya no queda tapada por la barra inferior. Probado en local con MariaDB; confirmar en Railway.
- Rama `claude/project-thread-m63q6h` (2026-11-21): pedido verde/finalizado ya no genera el PDF por defecto: muestra «📋 Listado para copiar» (código, cantidad final, UNIDAD; tabulado como el Extractor) con botón «Copiar»; datos del pedido quedan arriba, fuera del listado. Sin botón de PDF (el dueño lo quitó).
- Rama `claude/project-thread-mpfw2i` (2026-11-23): en Lista Bodega/Remisión el **Cliente** se puede escribir a mano (si no se leyó del PDF o para corregirlo; vacío = vuelve al del PDF). Sale en los PDF, quita el aviso «Revisar» y se guarda en `kinoPedido` (lo usa «Enviar a pedidos a alistar»).
- Rama `claude/project-thread-8tw9h9` (2026-11-23): «📋 Pedidos a alistar» se llama ahora **«📋 Pedidos bodega»** (botón del encabezado, título, migas, «📦 Enviar a pedidos bodega»). Rutas `/pedidos-alistar` sin cambio.
- Rama `claude/project-thread-k7zn85` (2026-11-23): en «📋 Pedidos bodega» cada pedido tiene «🗑 Borrar»: pide confirmación y contraseña (3312, se cambia con la variable `PEDIDOS_DELETE_PASSWORD` en Railway); el servidor valida la clave.
- Rama `claude/project-thread-sj0lfb` (2026-11-23): en el **Extractor** («Datos del pedido») el **Cliente** también es una casilla editable (vacía = vuelve al del PDF; muestra «Del PDF: …»). El nombre corregido pasa a Lista Bodega/Remisión (y de ahí a los PDF y a Pedidos bodega); `kinoPedido.order.clientPdf` guarda lo leído para que allá siga saliendo «Del PDF».
- Rama `claude/project-thread-diucix` (2026-11-23): en «📦 Pedido de bodega», «🔄 Cambiar producto» y «➕ Agregar un producto» buscan **con fotos**: escribe código, nombre o carpeta y toca la foto (misma búsqueda del visor, `/api/search?limit=30`). Escribir el código y «Cambiar»/«Agregar» sigue funcionando.
- Rama `claude/project-thread-ur7req` (2026-11-23): en el **Extractor**, al adjuntar el PDF el cuadro se pone **verde** con 📁 y «✅ nombre.pdf adjunto»; «🔄 Limpiar» aparece al adjuntar y lo devuelve a normal.
- Rama `claude/project-thread-v3pzof` (2026-11-23): **Pedido de bodega** leía «$130,000.00» como 13.000.000 (tomaba «.00» como miles). Ahora el último «.xx»/«,xx» es decimal, el precio es por unidad (si el recibo trae total de línea se divide por la cantidad, deducido del Total del PDF) y los pedidos ya guardados se corrigen solos al abrirlos (solo si el precio es exactamente el mal leído; uno escrito a mano se respeta).
- Rama `claude/project-thread-u5d8a5` (2026-11-23): **Admin → 🗄 Pedidos**: descarga de todos los Pedidos bodega en Excel (pestañas Pedidos y Líneas) o JSON, botón «☁️ Copiar a Drive ahora» y copia automática diaria en Drive (`cli_sync.php pedidos`, carpeta «Respaldos pedidos bodega (visor)» en Mi unidad o `PEDIDOS_BACKUP_FOLDER_ID`; hora `PEDIDOS_BACKUP_HOUR`, 22).
- Rama `claude/project-thread-3jhsv8` (2026-11-23): **Pedido de bodega**: el precio unitario ya no se puede editar (texto «$X c/u»); el servidor lo bloquea también y recalcula el total final.
- Rama `claude/project-thread-lq8fs2` (2026-11-23): `docs/GUIA_VISOR.md`, guía simple del visor para personas no técnicas.
- Rama `claude/project-thread-0h596l` (2026-11-23): **Admin → 🧾 Registro** (errores PHP/JS y búsquedas sin resultado, migración 036) + **respaldo diario de toda la base MySQL** a Drive (`DbBackup`, `cli_sync.php respaldobd`, botón en Admin → Pedidos) + `scripts/restore_backup.php` y `docs/RESPALDOS.md`.
- Rama `claude/project-thread-w0pt9v` (2026-11-23): **Pedido de bodega** listo muestra «📝 Cambios en el alistado» vs. el pedido original (+ Copiar resumen para WhatsApp y «⬆ Volver al pedido»), calculado en el navegador con lo ya guardado; sin migración.
- Rama `claude/project-thread-xxn4tz` (2026-11-23): **Dashboard admin**: cada tarjeta tiene «⬇ Excel» (y la lista de Productos «⬇ Descargar Excel») con toda la lista del filtro: código, nombre, marca, categoría, color, carpeta, precio, stock, estado, origen, portada, motivo. Los números de las tarjetas salen del mismo filtro que la lista y el Excel.
- Rama `claude/project-thread-uvz4h6` (2026-11-23): **Códigos con «+»** («S-640+S-647-1…7») enlazan a su propia foto y crean su producto «Solo Drive», ya no se pegan al padre S-640 (`isSkuBoundary()`); prueba `php tests/sku_match_test.php`.
- Rama `claude/project-thread-noicpm` (2026-11-23): el documento **«Remisión» pasa a llamarse «Cotización»** en todo lo visible (PDF, total, archivo, botones, admin); rutas y tablas sin cambio.
- Rama `claude/project-thread-9rpcuq` (2026-11-23): **Extractor** lee códigos con «+» (`S-640+S-647`, estuche pareja); antes esa línea se perdía y el total no cuadraba. Prueba `node tests/extractor_test.mjs` con el texto de la cotización 106776 (cliente anonimizado).
- Rama `claude/project-thread-iu5rfh` (2026-11-23): **Extractor**: «✏️ Editar lista» en 📊 Resultado deja corregir código, cantidad y precio, quitar (✕) o agregar (➕) líneas; «↩ Volver a lo del PDF» deshace. Lo editado es lo que pasa a Copiar, Ver fotos, Lista Bodega / Cotización y Pedido de bodega (sin los avisos de lectura del PDF).
- Rama `claude/project-thread-ikuw7k` (2026-11-24): **Pedidos bodega → «🧾 Marcar facturado»** en los verdes: pasan a naranja 🟠 (pestaña Facturados, deshacer con «↩ Quitar facturado»); migración 037 `invoiced_at`; el panel del pedido también lo muestra.
- Rama `claude/project-thread-fl3zqs` (2026-11-24): **📦 Inventario**: el cruce al guardar usa el código exacto primero (NO610-1 ≠ NO:610-1, ya no se suman); códigos SYS con stock > 0 que faltan en la Hoja master salen en un aviso con botón «➕ Crear N en la Hoja master» (`SheetWriter::appendProducts`, solo agrega filas al final con SKU, NAME, STOCK, PRICE; omite condenados y los que ya existen; luego Sincronizar → hoja). Nada se crea sin pulsar el botón. Al crear cruza familia por código (`InventoryImport::familyKey`, raíz sin último `-N`): si un hermano ya está en la Hoja master copia CATEGORY, BRAND, GENDER, MOVEMENT y materiales; si no, toma CATEGORY (= marca, carpeta de primer nivel de Drive) y GENDER (carpeta DAMA/HOMBRE/…) de la carpeta de Drive de su foto y BRAND más común de esa categoría; si tampoco, queda vacío y se avisa cuáles.
- Rama `claude/project-thread-65k569` (2026-11-25): **Extractor** (recibo): si la descripción se parte en dos líneas y la cantidad «1x» cae en la segunda («1967G-4 (C18) … PLA-» / «1x TA/NEGRO …»), se une al código de arriba; antes se perdía el artículo (recibo c-5921: 164/165). Prueba en `node tests/extractor_test.mjs`.
- Rama `claude/project-thread-vy1aso` (2026-11-25): **Pulido de colores e interfaz (skill impeccable)**: gris tenue `--color-text-dim` #555570 → #80809a (contraste 2.6 → 4.8), placeholder de casillas blancas legible, ~35 colores sueltos de `style.css` pasan a variables (`--color-white`, `--color-black`, `--color-success-strong`, `--color-danger-strong`, `--color-text-on-light`…), foco dorado `:focus-visible`, casillas 16 px también en tablet (641–768 px) y menos animación con `prefers-reduced-motion`. Además paleta estilo macOS (grafito neutro sin tinte azul, sombras más suaves) también en los estilos en línea de plantillas.
- Rama `claude/project-thread-nzi856` (2026-11-25): **Contraste claro/oscuro**: texto sin fondo de su tono (logo VF, inputs blancos, WhatsApp 2:1, dorado 4:1), hex fijos → variables, resaltados y iconos de color con acento naranja (ver «Pulido de interfaz»).
- Rama `claude/project-thread-11kid2` (2026-11-25): **Catálogo PDF con precio opcional y total**: sección «🧮 Precios y total» (casilla «Con precio», total en vivo, aviso de códigos sin precio, «Poner el total al final del PDF», ajustar todos en %, «↩ Volver a precios del visor»); cada foto tiene su casilla Precio (empieza con el del visor, `localStorage kinoPdfPrices`, vale para todas las fotos del código) separada del texto libre; un texto viejo que era solo un precio pasa a esa casilla.

- Rama `claude/project-thread-6xxmlq` (2026-11-25): **Extractor: «📝 Pega un listado»** además de subir PDF: una línea por referencia «código cantidad precio» (Excel con tabs, «5x CÓDIGO», comas; sin cantidad = 1; precio opcional → si falta se trae el del visor = SYS × multiplicador); elige «Lista Bodega» o «Cotización/Remisión» y alimenta Editar lista, Copiar, fotos, Lista Bodega/Remisión y Pedido bodega. «Mostrar precio» apagado = el documento sale sin precios. Total/fecha/unidades se arman del listado. Arreglo: `hidden` de Volver/Agregar línea/Limpiar no se respetaba. `parsePastedList()` en `extractor_core.js` (con prueba).
- Rama `claude/project-thread-fapjry` (2026-11-25): **Precio del visor opcional al editar**: Extractor (💲 toda la lista / por línea, reversible) y Catálogo PDF (casilla «Usar el precio del visor»).
- Rama `claude/project-thread-snv6so` (2026-11-26): **Catálogo PDF: «👁 Previo»** del PDF armado con pdf.js (se abre solo al generar; botón «👁 Previo» para reabrirlo, con Descargar/Compartir y nombre editable). Reglas `.ol-pv*` movidas a `style.css` (las usa también Lista Bodega/Cotización). Lista Bodega/Cotización ya funcionaban (probado en producción).
- Catálogo PDF: nombre del producto encima del código (hasta 2 líneas con «…», altura reservada para no encimarse con foto/precio; casilla «Nombre del producto encima del código», activada por defecto; `/api/nombres`).
- Catálogo PDF (mismo PR): el total pasa a una **página final «Resumen»** (total grande, N referencias · N fotos, tabla por marcas con cantidad y subtotal; marca de `/api/nombres`, que ahora devuelve `{n,m}`). Casilla «Página final con total, cantidades y resumen por marcas».
- Rama `claude/project-thread-bs9ork` (2026-11-25): **Lista Bodega y Cotización/Remisión: nombre del producto (NAME de la Hoja master) encima del código** en el PDF, el «👁 Previo» y la lista en pantalla; hasta 2 líneas con «…» (1 sin foto), centrado sin encimarse. Casilla «Nombre del producto encima del código» (activada, se recuerda por tipo). Usa `/api/nombres` con el código del visor; sin nombre sale solo el código.
- Rama `claude/project-thread-pmcu5s` (2026-11-26): **Notas más largas**. Pedido de bodega: la nota es un cuadro de varias líneas (hasta 1000 letras, el servidor también la corta en 1000) y en el PDF «Pedido finalizado» sale completa en una franja bajo el producto. Cotización: «📝 Notas de la cotización» (general, hasta 2000) salen completas al final del PDF bajo el total; y nota por producto en Extractor → ✏ Editar lista (hasta 1000) que sale completa bajo su fila en Cotización y Lista Bodega. No pasa al Pedido de bodega.
- Rama `claude/project-thread-k6rzxj` (2026-11-26): **Catálogo PDF: «👁 Previo» destacado** en naranja intenso (`--color-orange`, texto oscuro en modo oscuro / blanco en claro), un poco más ancho y con halo suave; Lista Bodega/Cotización ya lo tenían llamativo.
- Rama `claude/project-thread-4bv0fr` (2026-11-26): **Catálogo PDF: «🔎 Armar con filtros» plegado** (`<details>`) con la nota «Para armar el catálogo con otros productos»; se abre al tocarlo, y solo viene abierto con `?desde=filtro` o si no hay fotos marcadas.
- 2026-11-26: rama `v2` creada y `docs/V2_PLAN.md` (plan por módulos, pendiente de OK).
- 2026-11-26 (v2): módulo 1 Usuarios y permisos (Admin → 👥 Usuarios, tabla `users`, roles, `/panel`). Sin probar con MySQL real: probar en el servicio v2.
- 2026-11-26 (v2, pausa): hechos #138 (plan) y #139 (módulo 1); módulo 2 sin empezar; pendiente del dueño: servicio Railway v2, cuentas de prueba, reglas del módulo 3. Detalle y próximos pasos en `docs/V2_PLAN.md`.
- Rama `claude/project-thread-3w1ojl` (2026-11-26): **Columnas con descuento** en Lista Bodega/Cotización (Precio/Total -X%, valor y recuadro con descuento, % editable) y botones Lista Bodega / Cotización / Fotos en el Extractor.
- 2026-11-26 (v2): main traído a v2 (#143); módulo 2 Productos estilo KYTE en `/admin/productos` (controller `admin_productos.php`, template `productos.php`). Sin probar con MySQL real.
- 2026-11-26 (v2): `/admin/restaurar` (solo con `ALLOW_DB_RESTORE=1`) baja el respaldo `.sql.gz` de Drive y lo restaura en la base de v2 (conserva `google_tokens` y `users`). Servicio v2: sistemakino.up.railway.app, MySQL propia, `AUTO_SYNC=0`.
- 2026-11-26 (v2): `DRIVE_READONLY=1` (solo v2, que comparte la carpeta de Drive de producción): bloquea subir/borrar/crear carpeta/hacer público y el respaldo a Drive; el login de Google pide `drive.readonly` (reconectar tras activarlo). Leer, sync y miniaturas siguen igual.
- 2026-11-26 (v2): módulo 4 inicial «🛒 Hacer pedido» (`/hacer-pedido`, carrito en el dispositivo, envío sin cuenta: nombre + WhatsApp; tabla `client_orders`/`client_order_items`, estado `recibido`; bandeja del personal `/pedidos-clientes`). Extractor, Lista Bodega, Pedido de bodega y Pedidos bodega (páginas y API) ahora exigen cuenta del personal (`requireStaff()`); los botones ya no salen al público. Probado con MariaDB local; falta probar en el servicio v2.
- 2026-11-26 (v2): marco de la v2 (menú lateral oscuro, barra superior, claro por defecto) en `templates/admin/partials/v2_start.php`/`v2_end.php` + `assets/css/v2.css`; aplicado a Productos y Usuarios (probado con MySQL local). Módulos sin construir salen como «Pronto». Pendiente: pasar las demás pantallas de Gestión al marco.
- 2026-11-26 (v2): al entrar se va directo al sistema nuevo: `/admin` → `/pedidos` (también Vendedor/Facturación/Bodega tras el login). El Dashboard v1 pasa a `/admin/dashboard` dentro del marco v2; nueva `/admin/configuraciones` con tarjetas a todas las herramientas v1 (lista única en `partials/config_tools.php`, usada también por las pestañas v1). Quitados «Productos v2», «Usuarios» y «Sistema v2» de las pestañas v1; Productos, Usuarios y Configuraciones solo se ven para Admin. Probado con MariaDB local.
- 2026-11-26 (v2): el encabezado público ya no muestra «Pedidos bodega» ni «Extractor» ni con sesión del personal (antes salían si el navegador tenía sesión); el personal entra desde el menú lateral / Configuraciones. Solo queda «Hacer pedido».
- 2026-11-26 (v2): con sesión del personal el encabezado público muestra un botón «Sistema» (→ /pedidos); al cliente no le sale.
- 2026-11-26 (v2): el alistamiento ya es parte del pedido (/pedidos/{id}, tarjeta «📦 Alistamiento» con foto, cantidad, «Alistado», nota y «Finalizar alistamiento»; `assets/js/v2_alistar.js`, guarda por `/pedidos-alistar/api/{id}`). Obligatorio: `Orders::move` no deja pasar a «Listo para facturar»/«Facturado» si el checklist no está finalizado; ese paso lo hace solo la bodega al finalizar. Cambiar producto/agregar sigue en el panel completo (/pedido-bodega). Sin probar con MySQL.
- 2026-11-26 (v2): las herramientas v1 (Lista detallada, Carpetas, Media, Sincronizar, Hoja master, Problemas, Inventario, Precios, Condenados, Cotización, Pedidos v1, Registro, Restaurar) ya van dentro del marco v2: se quitó la barra de pestañas y el encabezado viejo; «Configuraciones» se despliega en el menú lateral con cada herramienta (`partials/v2_side.php`, `nav.php` ahora pinta menú + migas). Probado solo el marco con maqueta (sin MySQL); revisar cada pantalla en Railway.
- 2026-11-26 (v2): menú lateral con «Extractor» y «Manifiestos» antes de Configuraciones (Manifiestos = página provisional `/manifiestos`, `templates/admin/manifiestos.php`). Extractor (/extractor) y Lista Bodega/Cotización (/lista-pedido) ya van dentro del marco v2 (`nav.php` con `$v2Nav`/`$v2Crumb`); solo personal. Pendiente: definir qué es un manifiesto. Probado con MariaDB local.
- 2026-11-26 (v2): «Vender» activo en el menú lateral (`/vender`, también `/pedidos/nuevo`): el explorador visual del vendedor va dentro del marco v2 (buscador y fotos al centro, pedido a la derecha; barra + hoja en celular). Probado con MariaDB local.
- 2026-11-26 (v2): **Tienda web pública `/tienda`** (decisión del dueño): catálogo de venta bonito (categorías = carpetas con foto, búsqueda, filtros, «+» para agregar, carrito, datos de entrega, pago contra entrega o transferencia). Solo productos con el interruptor «Catálogo» (`is_active`) y foto. El pedido entra como «Recibido» (origen `tienda`, migración 043: ciudad, dirección, pago). Al terminar: página pública `/pedido/{token}` con fotos y botón wa.me al celular del negocio (Configuraciones → 🛍️ Tienda: celular de avisos, por defecto 3002436120, y datos de transferencia). Desde el detalle del pedido el vendedor envía el resumen con fotos al cliente por wa.me. **Sin envío automático** (decisión del dueño 2026-11-26): al terminar, el cliente toca «Enviar pedido por WhatsApp» y él mismo lo envía; otro botón «Enviarme mi compra a mi WhatsApp» le manda el resumen a su propio número (se quitó la API de Meta).
- 2026-11-26 (v2): «Catálogo Online» del menú lateral abre la tienda /tienda (antes /).
- 2026-11-26 (v2): plan del rediseño de la tienda estilo Apple (`docs/TIENDA_REDISENO_PLAN.md`) y logos KINO/JOEFOX/POEDAGAR en `assets/img/marcas/`. Pendiente aprobación.
- 2026-11-27 (v2): **rediseño de `/tienda` estilo Apple** según `docs/TIENDA_REDISENO_PLAN.md`: portada blanca, «Por categoría»/«Por marca» (JOEFOX marca propia, POEDAGAR distribuidor exclusivo), catálogo comparable, «Mi pedido» siempre a mano; rojo KINO en la acción principal. Nuevo ajuste Configuraciones → Tienda → «Reloj de la portada». «Consultar precio» sigue permitiendo agregar (sin bloquear).
- 2026-11-27 (v2): **Tienda: solo con stock, categorías, Promocional, solo POEDAGAR** (decisión del dueño). `/tienda` muestra solo `is_active` + foto + **stock > 0** (sin dato = no sale) y solo las marcas de Configuraciones → Tienda → «Marcas» (por defecto POEDAGAR; «*» = todas). «Por categoría» y el filtro «Categoría» usan `products.category` (ya no carpetas). Productos → «Categorías»: interruptor **Promocional** por categoría (migración 044 `category_settings`); las promocionales salen primero (cuadros y productos; si el cliente ordena por precio/código, manda su orden). Sin probar con MySQL en el contenedor: verificar en sistemakino tras el merge.
- 2026-11-27 (v2): **banner hero editable en `/tienda`** (Configuraciones → Tienda → «Banner de la portada»): imagen oscura a todo el ancho (se sube, se reduce a 2000 px JPEG y se guarda en `doc_templates` `tienda_banner`; se sirve en `/tienda/banner?v=`), texto dorado, titular serif cursiva, subtexto y botón opcionales; interruptor encendido/apagado (apagado por defecto). Con banner activo se omite la foto lateral; el buscador sigue bajo el titular. Sin probar con MySQL en el contenedor: verificar en sistemakino.
- 2026-11-27 (v2): Admin → Tienda muestra el **estado real del banner** (encendido/apagado, imagen guardada y miniatura) para diagnosticar si quedó guardado.
- 2026-11-27 (v2): **en la tienda, marca = Categoría del producto** (decisión del dueño). `tiendaRulesSql()` filtra por `category` (o `brand`); tarjetas «Por marca» y filtro Marca salen de las categorías con productos; el guardado de Configuraciones → Tienda ya no se bloquea si el celular está vacío (por eso el banner no se guardaba). Sin probar con MySQL: verificar en sistemakino.
- 2026-11-27 (v2): **Vender y la tienda comparten el explorador por categoría** (decisión del dueño). `/api/pedido/explorar` tiene modo categoría (`?cats=1`; `?tienda=1` lo incluye y suma stock/marcas permitidas): Vender (y `/hacer-pedido`) ya no navegan por carpetas de Drive sino por categorías del producto, con el mismo filtro y orden. Vender ve todo lo activo con foto; la tienda solo lo visible al cliente. `/hacer-pedido` se mantiene (el cliente edita ahí su pedido «Recibido»). Sin probar con MySQL: verificar en sistemakino.
- 2026-11-27 (v2): tienda vacía en sistemakino aunque el stock existe (POEDAGAR: 496 con stock; el modo Vender sí listaba): la regla de marcas de la tienda ahora compara `UPPER(TRIM(categoría))` y Admin → Tienda muestra un diagnóstico (con foto / con stock / de las marcas guardadas) para ver qué regla la deja vacía.
- 2026-11-27 (v2): **la tienda = Vender para el público** (decisión del dueño): mismas consultas que Vender + solo Catálogo encendido + stock > 0. La restricción de marcas ya NO está por defecto (ajuste nuevo `tienda_marcas`, vacío/«*» = todas; el viejo `tienda_brands` guardaba un valor que dejaba la tienda vacía). Se puede acotar en Configuraciones → Tienda → «Marcas».
- 2026-11-27 (v2): **alistar solo dentro del detalle del pedido** (decisión del dueño). Se quitó el enlace «Abrir checklist de bodega» (`/pedido-bodega?id=N` ahora redirige a `/pedidos/{id}#alistar`). Producto marcado «Alistado» queda bloqueado (cantidad, nota, casilla); solo se abre con la contraseña de un usuario Administración, Desarrollador o Facturación (la valida el servidor en `warehouse_orders.php` `save`; un pedido «listo» también queda cerrado). Al tocar la foto se abre grande. Sin probar con MySQL en la nube: confirmar en sistemakino.
- 2026-11-27 (v2): **tienda: cantidad por producto, carrito destacado y panel lateral.** Cada tarjeta tiene − [n] + (se puede escribir) y «Agregar»; ya en el pedido, el número se edita ahí. El botón «Mi pedido» del encabezado es rojo con total y unidades. En computador (≥1100px) agregar abre el pedido como panel fijo a la derecha junto al catálogo (sin bloquear); en celular sigue el cajón desde abajo + barra «Revisar pedido». Solo JS/CSS (`tienda.js`, `tienda.css`). Probado con datos simulados; verificar en sistemakino.
- 2026-11-27 (v2): tienda: efecto en botones rojos (degradado, destello al pasar, «pop» con halo del carrito al agregar). Solo CSS/JS.
- 2026-11-27 (v2): **tienda: enlaces de filtros para compartir.** Los filtros de `/tienda` viven en la URL (`?q= cat= marca= para=hombre|mujer|unisex precio= stock=1 orden=`) con `history.replaceState`; abrir el enlace restaura los filtros. Con filtros activos aparece «Compartir esta búsqueda» (celular: menú compartir; PC: copia el enlace) y «WhatsApp». Solo JS/CSS/plantilla (`tienda.js`, `tienda.css`, `tienda.php`). Probado con datos simulados; verificar en sistemakino.
- 2026-11-27 (v2): **total en vivo + permisos por etapa** (matriz aprobada por el dueño). Alistamiento muestra «Pedido $X · Alistado $Y · faltantes» (con descuento) y el total de arriba se recalcula al tocar +/− (`v2_alistar.js`). Permisos validados en el servidor (`Orders::can/maxDiscount`, `Orders::WHO`): Vendedor pasa a «Por alistar» y da hasta 10 %; Bodega alista y finaliza (`warehouse_orders.php` save) y pasa a En alistamiento/Listo; Facturación marca «Facturado», cancela, desbloquea productos alistados (su clave) y da hasta 10 %; Admin/Dev todo, descuento sin límite. Antes cualquier personal podía facturar o editar el checklist por la API. Probado el cálculo en navegador con maqueta; sin MySQL: confirmar en sistemakino.
- 2026-11-27 (v2): **resumen grande al pie del Alistamiento** (pedido del dueño): cliente + número, total alistado grande, referencias y unidades, pedido original y diferencia, y «Cambios» (faltantes, de más, sin alistar, cambiados, agregados, con nota; «Sin cambios» si igual). Se recalcula en vivo (`v2_alistar.js` `totals()`).
- 2026-11-27 (v2): **cambiar producto en el Alistamiento** (pedido del dueño): cada línea sin alistar tiene «🔄 Cambiar producto» (busca con fotos en `/api/search`, toca la foto) y «Deshacer»; sale en el resumen como «cambiado». Solo el rol que puede alistar (Bodega/Admin/Dev); una línea «Alistado» queda bloqueada. El servidor pone el precio del visor al código nuevo (precio no editable). `v2_alistar.js`.
- 2026-11-27 (v2): auditoría de seguridad/limpieza (hilo «Auditar y limpiar»): `.htaccess` ya no sirve `migrations/ scripts/ tests/ src/ config/ templates/ storage/ docs/`, `migrate.php`, `.env*`, etc. (antes «si el archivo existe, servirlo» los dejaba abiertos); `migrate.php` solo por consola; `/health` ya no devuelve el texto del error de la BD; comentario `tienda_marcas`. Pendiente por decidir con el dueño: ver resumen del hilo.
- 2026-11-27 (v2): **vendedores + cartera de clientes** (pedido del dueño). Migración 046: `customers.balance/balance_note/balance_at`. `/clientes`: columna «Cartera» («Debe $X» rojo / «Al día» verde), Admin/Facturación editan saldo + nota (`POST action=balance`), filtro «Solo los que deben» (`?cartera=debe`) y total adeudado. Alertas por antigüedad (`customers.debt_since`, «Debe desde»; se pone hoy al empezar a deber si no se escribe, se borra al quedar en 0): más de 20 días «⚠ N días» amarillo, más de 40 «‼ N días» rojo; filtros «Los que deben / Más de 20 / Más de 40 días». Vender: al elegir cliente o escribir su WhatsApp avisa «⚠ Este cliente debe $X hace N días». Aviso al vendedor para cobrar: franja «Por cobrar: tienes N clientes con deuda de más de 20 días (M de más de 40)» arriba de cada pantalla v2 y número rojo en «Clientes» del menú (`v2_side.php`/`v2_start.php`; Admin/Facturación ven el total). WhatsApp automático no: la API de Meta está apagada. `Orders::create`: un cliente sin vendedor queda asignado al vendedor que le vende. Cuentas Vendedor creadas en sistemakino: alejandro, brayan, mostrador, esteban, regencia (claves temporales, no en el repo).
- 2026-11-27 (v2): auditoría PR 2: quitadas rutas viejas `/admin/import` y `/api/cron/precache-drive`; el cron acepta el secreto en la cabecera `X-Cron-Token` (`?token=` sigue valiendo). Sin tocar tablas viejas ni respaldos en vivo de Drive (esperan orden del dueño).
- 2026-11-27 (v2): **galería con scroll lateral en `/tienda`** (pedido del dueño), arriba de «Por categoría»: fotos 4:5 con imán (`scroll-snap`), flechas solo en PC, texto/enlace opcionales. Se edita en Configuraciones → Tienda → «Galería de fotos» (subir varias, ↑↓ orden, quitar, texto, enlace, título, apagar). Tabla `tienda_gallery` (migración 045; imagen en la BD, servida por `/tienda/galeria/{id}`). Al subir se optimiza (`optimizeWebImage`: máx. 1000 px, WebP; el Dockerfile ahora compila GD con `--with-webp`). Primer uso: se siembra con las 5 fotos POEDAGAR verde de `assets/img/tienda/galeria/` (una sola vez; si se borran no vuelven). Máx. 24 fotos.
- 2026-11-28 (v2): respuesta al ANALISIS_DE_CHATGPT (C01-C08 confirmados, matices y 3 extras) en `docs/RESPUESTA_ANALISIS_CHATGPT.md`; solo documento, sin cambios de código. Pendiente: aprobación de Kino para corregir.
- 2026-11-28 (v2): réplica de ChatGPT validada en el mismo documento: bodega de `main` sin control de acceso (R01, alta) y fórmula de finalización corregida (R03).
- 2026-11-28 (v2, para revisión): inventario SYS conectado con historial MySQL (047), aplicación transaccional en tandas, reintento persistente de Hoja master, cruces ambiguos y precios conflictivos protegidos, pantalla responsive y navegación accesible. Pruebas locales sin Google; ver docs/SISTEMA_CONECTADO.md para límites y validación pendiente.
- Rama `claude/project-thread-w0d9c9` (2026-11-28, v2): **Seguridad** (C01, R01 extra, C05, C08): el vendedor ya no ve pedidos de bodega ni de clientes ajenos (lista, detalle y `/pedidos-clientes`); un pedido que envía un vendedor queda en su cartera y con su nombre; borrar sin clave por defecto (`PEDIDOS_DELETE_PASSWORD` obligatoria); OAuth de Google con `state`; respaldo MySQL consistente. Pendiente de decisión del dueño: precio de cotizaciones, stock en /hacer-pedido, quién importa/borra, pedido sin unidades, «Quitar facturado».
- 2026-11-28 (v2): **agrupar por categoría** en Productos admin, Vender/Hacer pedido, /tienda, detalle del pedido, alistamiento y resumen público (`categoryOrderSql()` en helpers; `category` en `/api/pedido/explorar`).
- 2026-12-02 (v2, en revisión): **Enviar a Shopify** (`/admin/shopify`, migración 048, `ShopifySync.php`, guía `docs/SHOPIFY.md`): vista previa que solo lee Shopify + envío con casilla de confirmación. Precio = SYS × 2,8 sin redondeo; stock ≤ 0 → 0. Falta que Kino cree las variables SHOPIFY_* en Railway (v2) y haga la primera vista previa. Envío automático tras cada carga: NO por ahora.
- 2026-12-02 (v2, en revisión): **Inventario manual (etapa 1 de `docs/PLAN_INVENTARIO_PEDIDOS.md`)**: arriba de `/admin/inventario` lista de productos con filtros (buscar/categoría/marca/stock), «Guardar» por producto y lote (poner/sumar/restar, casilla de confirmación, máx. 2000). Escribe `sys_stock`; cada cambio queda en `inventory_adjustments` (migración 049: quién, cuándo, antes/después). Lo puede usar Admin, Dev y Facturación (Facturación no ve cargas SYS). La próxima carga SYS sobrescribe el valor. Decisiones del dueño: stock comprometido aparte de SYS (opción B) descontando AL FACTURAR; borrar pedido = «Eliminado» con historial (clave se mantiene); devolver facturado: basta Admin o Facturación con motivo; sin stock → avisar al vendedor y bloquear en la tienda. Siguen etapas 2–5.
- 2026-12-02 (v2, en revisión): **Eliminar pedido con historial (etapa 2)**: «🗑 Eliminar pedido» en `/pedidos/{id}` y el 🗑 de Pedidos bodega ya no borran filas: el pedido pasa a «Eliminado» (aunque esté facturado) con motivo obligatorio + `PEDIDOS_DELETE_PASSWORD`; solo Admin/Dev/Facturación. Queda en el historial (quién, cuándo, motivo) y se ve en el filtro «Eliminado»; migración 050 (`warehouse_orders.deleted_at`). Se excluye de cartera/«Repetir último pedido». Falta etapa 3 (devolver a etapa anterior).
- 2026-12-02 (v2, en revisión): **Devolver pedido a una etapa anterior (etapa 3)**: en `/pedidos/{id}` «↩ Devolver a una etapa anterior» (Admin/Dev/Facturación, motivo obligatorio, sin segunda clave) desde Facturado/Listo/Alistamiento a Por alistar/En alistamiento/Listo para facturar. Quita la marca facturado y reabre el checklist de bodega; queda en el historial. Para «modificar» el pedido se usa el alistamiento (cambiar/agregar productos). Falta etapa 4 (stock comprometido: reintegrar al devolver/eliminar un facturado).
- 2026-12-02 (v2, en revisión): **Stock comprometido (etapa 4)**: al pasar un pedido a Facturado sus unidades finales se descuentan del disponible (`products.committed`, tabla `stock_commits`, migración 051); disponible = SYS − comprometido en Vender, Tienda, fichas y filtros. Se reintegra al devolver, cancelar, eliminar o «Quitar facturado». Una carga SYS libera lo facturado antes de subirla (supuesto: SYS ya lo descontó). La Tienda rechaza pedir más que el disponible; Vender avisa. Inventario manual muestra SYS / comprometido / disponible. Shopify y la edición manual usan SYS puro. Falta etapa 5 (reporte de cuadre).
- 2026-12-02 (v2, en revisión): **Cuadre con SYS (etapa 5)**: cada carga SYS guarda y muestra «Cuadre de pedidos facturados» (SYS antes/nuevo vs comprometido por código, diferencia 0 = cuadra) y lo agrega al reporte Excel. Cierra el plan de inventario + pedidos (`docs/PLAN_INVENTARIO_PEDIDOS.md`).
- Marca visible renombrada a «Sistema Kino Company SAS V2» con icono «SK» (igual que main V1): logo, títulos, login, favicon, vista previa al compartir; dominios, variables y rutas sin cambios.
- Corregido en v2: el PR #203 dañó una línea del CSS y se perdían el modo claro y los colores; restaurada.
- 2026-12-02 (v2, en revisión): **Importar desde KYTE** (`/admin/kyte`, Configuraciones → Datos). Decisión del dueño: el Excel de KYTE manda: «Mostrar en el catálogo» S/N prende/apaga Catálogo, «Categoría» reemplaza categoría y marcas de la tienda, lo que KYTE no tiene queda solo de consulta (Catálogo apagado, no se borra) y lo de KYTE que no está en la Hoja master se sube a la hoja (sin stock; sigue mandando SYS; la tienda sigue pidiendo stock > 0). Vista previa + Excel, y solo escribe con «Aplicar». Código = primera palabra del Nombre. Pendiente: aplicar tras revisar el previo y hacer respaldo.
- 2026-12-10 (v2, en revisión): **Manifiestos conectado a KINO TRACE** (`/manifiestos`, solo personal): pegar códigos → «Buscar documentos» (voraz: qué manifiestos/declaraciones los cubren y cuáles no) o «PDF único resaltado» (visor pdf.js con cajas amarillas). La clave `kt_…` va solo en la variable de Railway `KINO_API_KEY` (opcional `KINO_TRACE_URL`); sin clave el módulo avisa y queda cerrado. El navegador nunca ve la clave: `src/services/KinoTrace.php` + `src/controllers/manifiestos_api.php` (CSRF, solo URLs `https://*.kino-trace.com/pdf.php`). Probado: `php tests/kinotrace_test.php`; falta probar con la clave real.
- 2026-12-11 (v2, en revisión): **«📑 Traer manifiestos» en el pedido** (listo para facturar / facturado): lleva los códigos alistados a `/manifiestos` y busca solo (voraz); desde ahí se arma el PDF resaltado. Manifiestos ya se probó con la clave real (dueño puso `KINO_API_KEY`).
- 2026-12-11 (v2): el botón pasó arriba, junto a «Imprimir recibo»: **📑 Manifiestos unificados y resaltados** genera directo el PDF único resaltado. Se arregló `manifiestos.js` (marcas de conflicto de un merge dejaban la página sin funcionar). Lección: tras resolver un conflicto, `grep -n '^<<<<<<<'` en todo el repo.
- 2026-12-11 v2: editar pedido como KYTE (`/pedidos/{id}/editar`, forma de pago, «Confirmar pedido») (PR pendiente).
- 2026-12-11 v2: pedidos como KYTE, parte 2: filtros, copiar enlace, entrega, valor recibido, observación en recibo (migración 053).
- 2026-12-11 v2: celular más claro (alistamiento en tarjetas, pedidos en tarjetas) y alistar sin señal (cola local + `sw-pedidos.js`).
- 2026-12-11 v2: **Vender como KYTE** (rama `claude/project-thread-jrunoo`): tarjeta con foto grande + barra de nombre/precio debajo, un clic suma 1 (insignia de cantidad; al pasar el ratón stepper −/+), punto rojo = sin stock, vista lista/cuadrícula (se recuerda), carrito con cantidad escrita a mano (Enter/salir aplica; vacío quita), total por línea, «N items» = unidades, Subtotal y «Dar descuento» (fijo o %, vendedor ≤10 %, el servidor lo revalida en `client_order_send.php`). Pendiente (no hecho): «Vender ítem no registrado», editar precio de una línea, filtro Categorías con varias casillas, carga de 20 en 20. Informe de KYTE y capturas: `/mnt/project-files/vender-kyte/`.
- 2026-12-11 v2: **Vender en una sola cuadrícula de productos** (sin carpetas ni encabezados por categoría); **POEDAGAR primero con ★** (categoría o marca = POEDAGAR; con stock, luego agotados, luego el resto). Solo Vender (`?plano=1` en `/api/pedido/explorar`); con búsqueda, categoría u orden elegido se comporta como antes.
- 2026-12-14 v2 (portado de main #209/#211/#212; #188 omitido: v2 corre con `AUTO_SYNC=0`): precios `$150.000` sin decimales en Extractor/Lista/Catálogo/Pedido bodega; SYS siempre envía a la Hoja master (sin casilla; si Google falla queda el reintento de 047/051); KYTE solo informa `disc_stock`/`disc_precio` contra SYS; `scripts/preparar_hoja.php` (solo lectura, usa `inventory_imports`).
- 2026-12-14 v2: Pedidos bodega portado de main (#216, #218, #223, #234, #235; sin bloqueo ni clave) — migración 054 ubicación.
- 2026-12-14 v2: portada seguridad/limpieza de main (#210): `docs/LECCIONES.md` (enlazado en CLAUDE.md), migración 055 borra `task_queue` y `media_assets`, quitado código muerto (`config/storage.php`, helpers sin uso de `GoogleDriveService`, `console.log`). Ya estaban en v2: `.htaccess` cerrado, límite de login, OAuth `state`, respaldo consistente, `DRIVE_READONLY`.
- 2026-12-15 v2: Admin → Productos (/admin/productos y v1 /admin/products): «📍 Ubicación» editable bajo el código (mismo guardado que Pedidos bodega, solo productos de la Hoja master); apagar «Catálogo» pide «¿Seguro que quieres quitar este producto del catálogo?»; `/pedidos-alistar/api/ubicacion` ahora exige sesión de personal (antes leía sin sesión).
