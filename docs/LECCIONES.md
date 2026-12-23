# Lecciones — errores pasados y cómo no repetirlos

Leer antes de tocar datos, Hoja master, fotos o el Extractor. Una línea por error: **qué pasó → regla**.
Al cometer un error nuevo (o evitar uno por poco), agregar una línea aquí en el mismo PR.

## Revisar antes de entregar
- Se envió al dueño una imagen de muestra en blanco sin abrirla (2026-12-07) → **abrir y mirar toda captura, PDF o
  Excel antes de enviarlo**; si no se puede ver, decirlo.
- El Dashboard quedó descuadrado por un `<a>` sin cerrar (#74 → arreglo #75) → **tras cambiar HTML, cargar la página y
  compararla con la de antes** (captura antes/después en PC y celular).
- Búsqueda y filtros pasaron a tardar 30+ s tras #82/#83 (arreglo: índice de búsqueda guardado) → **probar la velocidad
  con los ~12 000 productos reales, no solo con datos de prueba**.

## Hoja master y datos
- Al escribir en la Hoja master, las filas nuevas cayeron sobre la fila 6982 (con datos) porque no había filas libres
  → **antes de escribir, contar filas libres al final y agregar filas si faltan; nunca escribir sobre una fila con
  código; respaldo (CSV) antes**.
- Una lista «fuera de la hoja» salió obsoleta porque la sincronización era anterior al último pegado → **antes de
  cruzar datos, sincronizar (o leer la hoja en vivo) y anotar la hora de los datos en el reporte**.
- El export de KYTE (`.xlsx`) rompe openpyxl → **leerlo con pandas/calamine o pasarlo a CSV; no confiar en un solo
  lector de Excel**.
- Nombres de archivo con `.jpg` se tomaron como códigos → **quitar la extensión (y el «.» final) antes de comparar;
  usar el mismo helper del sync, no uno nuevo**.
- «$130,000.00» se leyó como 13.000.000 en Pedido de bodega → **el último «.xx»/«,xx» es decimal; probar con
  formatos «55000,00», «55,000.00» y «55.000»** (`node tests/extractor_test.mjs`).
- En el listado pegado «675B -4» salió «675B» a -$4 (2026-12-16) → **un precio nunca es negativo; un «-x» suelto tras el código es su variante**.
- En el Extractor la cantidad venía pegada a la descripción (866B-4/866B-5, #207) → **cada recibo real que falle se
  vuelve un caso en `tests/` antes de arreglarlo**.

- Un JOIN entre tablas con y sin `COLLATE` falló («Illegal mix of collations», fase 3) → **las tablas nuevas declaran `utf8mb4_unicode_ci`; al cruzar con una vieja, probar la consulta en una base migrada de cero**.

## Fotos y productos
- Un gemelo oculto (M8291-1 viejo) se quedaba con las fotos del producto visible (#44) → **el enlace foto ↔ código
  prefiere el producto visible y activo; un solo flujo: `DriveIndex::relink()`**.
- Una fila «RELOJ» (código sacado del nombre en KYTE, 2026-12-05) se quedó con las fotos «Reloj …» de otros relojes → **un código sin números nunca reclama archivos con sufijo; el código sacado del nombre debe tener números**.
- Portadas con `thumbnailLink` de la API caducaban → **guardar solo `lh3Url($fileId)`**.
- WhatsApp guarda en caché la vista previa por URL → **para probar una vista previa usar un enlace nunca compartido**.

## Conexiones y variables
- Reconectar Google falló porque `GOOGLE_REDIRECT_URI` apuntaba al dominio viejo (2026-11-10) → **al cambiar el dominio
  en Railway, cambiar también esa variable y la de Google Cloud**.
- Variables puestas en el entorno «PRUEBAS» en vez de producción → **confirmar el servicio/entorno de Railway antes
  de poner una variable**.
- `getenv()` falla a veces en Apache → **siempre `env('NOMBRE')`**.

## Seguridad
- Secretos visibles en capturas de chat (Shopify, KYTE) → **no pedir ni pegar capturas con claves; si sale una,
  avisar y rotarla ese mismo día**.
- Hojas compartidas como «cualquiera con el enlace: Editor» → **compartir solo con personas; revisar el permiso de
  cada hoja/carpeta nueva**.
- Claves por defecto en el código (borrar pedidos «3312», #184) → **ninguna clave en el código: solo variables de
  entorno, y si falta la variable la función queda cerrada**.
- En v2 se encontró que `.htaccess` dejaba abrir archivos internos (`migrate.php`, `migrations/`, `storage/`,
  `src/`, `tests/`, `scripts/`; arreglo #173) → **toda carpeta nueva que no sea pública se bloquea en `.htaccess`**.

## Forma de trabajar
- Cambios de esquema hechos en una petición web → **solo en `migrations/NNN_*.sql`**.
- PRs e hilos que quedaban abiertos → **fusionar solo con el «sí» del dueño y no dejar nada abierto al terminar**.
- Borrar sin preguntar → **nada se borra (código, ramas, productos, tablas) sin aprobación; primero reporte con riesgo**.
