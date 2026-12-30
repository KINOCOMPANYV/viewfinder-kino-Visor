<?php
/**
 * Viewfinder Kino Visor — Router principal.
 * Todas las peticiones pasan por aquí gracias a .htaccess
 * @deploy 2026-02-18
 */
// Páginas públicas (GET fuera de /admin): sin "no-store" de la sesión, para que el botón Atrás
// del celular vuelva al instante a la búsqueda o carpeta (caché de ida y vuelta) en vez de recargarla.
// "no-cache" obliga a pedirla de nuevo al navegar normal; cada controlador puede cambiarlo.
$reqPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) && strpos($reqPath, '/admin') !== 0) {
    session_cache_limiter('');
    header('Cache-Control: private, no-cache');
}
// Cookie de sesión protegida: JavaScript no la lee (HttpOnly), solo viaja por HTTPS en Railway
// (el proxy avisa con X-Forwarded-Proto) y no se manda desde otros sitios en peticiones POST (SameSite=Lax).
$isHttps = (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
ini_set('session.use_strict_mode', '1');
session_set_cookie_params(['path' => '/', 'httponly' => true, 'secure' => $isHttps, 'samesite' => 'Lax']);
session_start();

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/src/helpers.php';
require_once __DIR__ . '/src/services/ErrorLog.php';
ErrorLog::install(); // errores de PHP → tabla app_errors (Admin → 🧾 Registro)
restoreStaffSession(); // empleado con «Recordarme en este equipo»
restoreAdminSession(); // admin con «Recordarme en este equipo»

// ============================================================
// CORS — permitir llamadas desde orígenes configurados
// Configurar CORS_ALLOWED_ORIGINS en Railway para restringir
// Ejemplo: "https://poedagar.com,https://tu-dominio.com"
// ============================================================
$allowedOrigins = env('CORS_ALLOWED_ORIGINS', '*');
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($allowedOrigins === '*') {
    header('Access-Control-Allow-Origin: *');
} elseif ($origin) {
    $allowed = array_map('trim', explode(',', $allowedOrigins));
    if (in_array($origin, $allowed, true)) {
        header("Access-Control-Allow-Origin: {$origin}");
        header('Vary: Origin');
    }
}
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ============================================================
// Rate Limiting — protección básica contra abuso en APIs públicas
// Máximo N peticiones por minuto por IP (configurable)
// ============================================================
function checkRateLimit(int $maxPerMinute = 60): void
{
    $ip = getClientIP();
    $window = intdiv(time(), 60); // ventana fija de 60s

    // Contador por IP en disco: compartido entre peticiones aunque el cliente
    // no mande cookies (el contador en $_SESSION era evadible descartándolas).
    $dir = __DIR__ . '/storage/ratelimit';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }

    $count = 1;
    $file = $dir . '/' . md5($ip) . '.json';
    $fh = @fopen($file, 'c+');
    if ($fh !== false && flock($fh, LOCK_EX)) {
        $data = json_decode(stream_get_contents($fh), true) ?: [];
        if (($data['window'] ?? 0) === $window) {
            $count = ($data['count'] ?? 0) + 1;
        }
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode(['window' => $window, 'count' => $count]));
        flock($fh, LOCK_UN);
        fclose($fh);

        // Limpieza ocasional de contadores viejos (~1% de las peticiones)
        if (random_int(1, 100) === 1) {
            foreach ((glob($dir . '/*.json') ?: []) as $old) {
                if (@filemtime($old) < time() - 600) {
                    @unlink($old);
                }
            }
        }
    } else {
        // Fallback si el disco no es escribible: contador en sesión
        $key = 'rl_' . md5($ip);
        $sess = $_SESSION[$key] ?? ['count' => 0, 'window' => 0];
        if (($sess['window'] ?? 0) !== $window) {
            $sess = ['count' => 0, 'window' => $window];
        }
        $sess['count']++;
        $_SESSION[$key] = $sess;
        $count = $sess['count'];
    }

    if ($count > $maxPerMinute) {
        http_response_code(429);
        header('Retry-After: ' . (60 - (time() % 60)));
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Demasiadas peticiones. Intenta en un momento.']);
        exit;
    }
}

// Obtener la ruta antes de auto-migrar
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'GET' && !preg_match('#^/(api|health|og)(/|$)#', (string) $uri)) {
    ErrorLog::startPageCapture(); // mete el captador de errores de JS en el <head> de las páginas HTML
}

// Health debug — funciona SIN conexión a DB
// Solo accesible en desarrollo, o en producción con ?token=CRON_SECRET
if ($uri === '/health/debug') {
    header('Content-Type: application/json');
    $debugSecret = env('CRON_SECRET', '');
    $debugAllowed = (env('APP_ENV', 'development') !== 'production')
        || ($debugSecret !== '' && hash_equals($debugSecret, $_GET['token'] ?? ''));
    if (!$debugAllowed) {
        http_response_code(404);
        echo json_encode(['error' => 'Not found']);
        exit;
    }
    $url = env('MYSQL_URL', env('MYSQL_PUBLIC_URL', env('DATABASE_URL', '')));
    $resolved = ['host' => '127.0.0.1', 'port' => '3306', 'database' => 'viewfinder_kino', 'user' => 'root'];
    if ($url !== '') {
        $p = parse_url($url);
        $resolved = ['host' => $p['host'] ?? '?', 'port' => $p['port'] ?? '?', 'database' => ltrim($p['path'] ?? '', '/'), 'user' => $p['user'] ?? '?'];
    }
    echo json_encode([
        'mysql_url' => $url !== '' ? '✅ SET (' . strlen($url) . ' chars)' : '❌ NOT SET',
        'mysql_public_url' => env('MYSQL_PUBLIC_URL') !== '' ? '✅ SET' : '❌ NOT SET',
        'getenv_works' => getenv('PATH') !== false ? 'yes' : 'no',
        'individual_vars' => [
            'DB_HOST' => env('DB_HOST') ?: '(empty)',
            'MYSQLHOST' => env('MYSQLHOST') ?: '(empty)',
        ],
        'resolved' => $resolved,
    ], JSON_PRETTY_PRINT);
    exit;
}

// Ruta ya obtenida arriba

// ============================================================
// RUTAS PÚBLICAS (Portal del Distribuidor)
// ============================================================

// Entrada: página de bienvenida (Catálogo / Sistema KINO). No consulta la base.
// Los enlaces viejos con parámetros ("/?page=2") siguen abriendo el catálogo.
if (($uri === '/' || $uri === '') && empty($_GET)) {
    session_write_close();
    include __DIR__ . '/templates/client/welcome.php';
    exit;
}

// Catálogo público (antes en "/")
if ($uri === '/catalogo' || $uri === '/' || $uri === '') {
    session_write_close();
    include __DIR__ . '/templates/client/landing.php';
    exit;
}

// Vista previa de la tienda de V2. La página y su API exigen la misma sesión.
if ($uri === '/tienda' || $uri === '/api/tienda') {
    requireAdmin();
    session_write_close();
    header('Cache-Control: private, no-store');
    if ($method !== 'GET') {
        header('Allow: GET');
        http_response_code(405);
        exit;
    }
    checkRateLimit(120);
    include __DIR__ . '/src/controllers/tienda.php';
    exit;
}

if ($uri === '/buscar' || $uri === '/search') {
    // Búsqueda de productos
    session_write_close();
    include __DIR__ . '/src/controllers/search.php';
    exit;
}

if (preg_match('#^/producto/([^/]+)$#', $uri, $matches)) {
    // Ficha del producto por SKU
    session_write_close();
    $_GET['sku'] = urldecode($matches[1]);
    include __DIR__ . '/src/controllers/product.php';
    exit;
}

if (preg_match('#^/carpeta/([^/]+)$#', $uri, $matches)) {
    // Vista de carpeta de Drive — contenido real
    session_write_close();
    $_GET['folder_id'] = urldecode($matches[1]);
    include __DIR__ . '/src/controllers/folder_view.php';
    exit;
}

if (preg_match('#^/og/([A-Za-z0-9_-]+)\.jpg$#', $uri, $matches)) {
    // Imagen de vista previa para WhatsApp (etiqueta og:image) servida desde el propio dominio
    session_write_close();
    include __DIR__ . '/src/controllers/og_image.php';
    exit;
}

if ($uri === '/buscar-foto/estado') {
    // Búsqueda por foto: avance y causa general de error (sin datos de la clave)
    checkRateLimit(30);
    session_write_close();
    $imgAction = 'estado';
    include __DIR__ . '/src/controllers/image_search.php';
    exit;
}

if ($uri === '/buscar-foto' && $method === 'POST') {
    // Búsqueda por foto (botón 📸 junto a la búsqueda)
    checkRateLimit(20);
    session_write_close();
    include __DIR__ . '/src/controllers/image_search.php';
    exit;
}

if ($uri === '/api/error-js' && $method === 'POST') {
    // Errores de JavaScript del navegador (ErrorLog::jsCatcher). Sin sesión ni respuesta: solo se guarda.
    checkRateLimit(30);
    session_write_close();
    $in = json_decode((string) file_get_contents('php://input', false, null, 0, 20000), true);
    if (is_array($in)) {
        ErrorLog::recordJs($in);
    }
    http_response_code(204);
    exit;
}

if ($uri === '/api/search') {
    // API de búsqueda (para autocomplete AJAX)
    checkRateLimit(120); // 120 req/min — autocomplete es frecuente
    session_write_close();
    include __DIR__ . '/src/controllers/api_search.php';
    exit;
}

// Enviar catálogo por lista (público): pegar texto → códigos → fotos → WhatsApp. Solo lee la BD.
if ($uri === '/novedades') {
    include __DIR__ . '/src/controllers/news.php';
    exit;
}

// Catálogo por enlace (etapa I): /c/{código} público; crear / actualizar / desactivar desde Mi selección
if ($uri === '/c/crear' && $method === 'POST') {
    session_write_close();
    $sharedAction = 'create';
    include __DIR__ . '/src/controllers/shared_catalog.php';
    exit;
}
if (preg_match('#^/c/([A-Za-z0-9]{6,16})(?:/(actualizar|desactivar))?$#', $uri, $m)) {
    session_write_close();
    $sharedCode = $m[1];
    $sharedAction = !isset($m[2]) ? 'view' : ($m[2] === 'actualizar' ? 'update' : 'toggle');
    if ($sharedAction !== 'view' && $method !== 'POST') { http_response_code(405); exit; }
    include __DIR__ . '/src/controllers/shared_catalog.php';
    exit;
}

// Entrada única (admin y empleados). /admin/login y /vender/entrar quedan por los enlaces guardados.
if (in_array($uri, ['/entrar', '/admin/login', '/vender/entrar'], true)) {
    if ($method === 'POST') {
        include __DIR__ . '/src/controllers/admin_login.php';
    } elseif (currentUser()) {
        redirect(homeUrl());
    } else {
        include __DIR__ . '/templates/admin/login.php';
    }
    exit;
}

if ($uri === '/salir' || $uri === '/admin/logout') {
    logout();
    redirect('/entrar');
}

// Inicio y clave de cada empleado (el admin usa /admin y cambia su clave en Railway)
if ($uri === '/hoy' || $uri === '/mi-clave') {
    if (isAdminLoggedIn()) redirect('/admin');
    if (!staffUser()) denyAccess();
    include __DIR__ . ($uri === '/hoy' ? '/templates/admin/hoy.php' : '/src/controllers/my_password.php');
    exit;
}

// Clientes y cartera (etapa 4): del equipo y con el diseño nuevo. No depende de que los pedidos reales estén encendidos.
if (preg_match('#^/clientes(?:/(\d+))?$#', $uri, $matches) && adminUiV2()) {
    checkRateLimit(120);
    $customerId = (int) ($matches[1] ?? 0);
    include __DIR__ . '/src/controllers/customers.php';
    exit;
}

// Pedidos reales (fase 3). Apagado salvo kyteOrdersEnabled().
if ($uri === '/pedido-recibo' && kyteOrdersEnabled()) {
    checkRateLimit(60);
    include __DIR__ . '/src/controllers/order_receipt.php';
    exit;
}

if ($uri === '/api/pedidos' && kyteOrdersEnabled()) {
    checkRateLimit(180);
    include __DIR__ . '/src/controllers/api_pedidos.php';
    exit;
}

// Productos / Vender estilo KYTE (y modo Inventario, que comparte buscador). Es del equipo: un visitante va a /entrar (la API, 401)
if ($uri === '/vender' && kyteEnabled() && (($_GET['modo'] ?? '') !== 'inventario' || kyteInventoryEnabled())) {
    if (!currentUser()) denyAccess();
    include __DIR__ . '/templates/client/vender.php';
    exit;
}

if ($uri === '/api/vender' && kyteEnabled() && (($_GET['modo'] ?? '') !== 'inventario' || kyteInventoryEnabled())) {
    checkRateLimit(120);
    if (!currentUser()) jsonResponse(['error' => 'Inicia sesión.'], 401);
    include __DIR__ . '/src/controllers/api_vender.php';
    exit;
}

// Inventario por ubicaciones y conteo físico (plan v1.1, fase 2). Permiso de inventario y KINO_KYTE_INVENTARIO=1.
if ($uri === '/api/inventario' && kyteInventoryEnabled()) {
    checkRateLimit(240);
    include __DIR__ . '/src/controllers/api_inventario.php';
    exit;
}

if (($uri === '/inventario/contar' || $uri === '/inventario/conteos') && kyteInventoryEnabled()) {
    include __DIR__ . '/src/controllers/inventory_count.php';
    exit;
}

if ($uri === '/mi-seleccion') {
    include __DIR__ . '/templates/client/my_selection.php';
    exit;
}

// Precio público de una lista de códigos (para rellenar el Catálogo PDF): /api/precios?codes=A,B,C → {"A":"$100,000"}
if ($uri === '/api/precios') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $codes = array_slice(array_values(array_unique(array_filter(array_map('trim', explode(',', (string) ($_GET['codes'] ?? ''))), 'strlen'))), 0, 400);
    $out = [];
    if ($codes) {
        $st = getDB()->prepare("SELECT sku, price_suggested FROM products WHERE archived = 0 AND price_suggested > 0 AND sku IN (" . implode(',', array_fill(0, count($codes), '?')) . ")");
        $st->execute($codes);
        foreach ($st->fetchAll() as $r) $out[$r['sku']] = priceText($r['price_suggested']);
    }
    echo json_encode((object) $out, JSON_UNESCAPED_UNICODE);
    exit;
}

// Aviso de inventario al armar PDF/pedidos: /api/stock?codes=A,B → {"A":{"l":"bajo","n":2}}. «n» = cantidad exacta (decisión del dueño 2026-12-18: la ve cualquiera en estas pantallas).
if ($uri === '/api/stock') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $codes = array_slice(array_values(array_unique(array_filter(array_map('trim', explode(',', (string) ($_GET['codes'] ?? ''))), 'strlen'))), 0, 400);
    $out = [];
    if ($codes) {
        $st = getDB()->prepare("SELECT p.sku, " . stockSql('p') . " AS st FROM products p WHERE p.sku IN (" . implode(',', array_fill(0, count($codes), '?')) . ")");
        $st->execute($codes);
        foreach ($st->fetchAll() as $r) {
            $l = stockLevel($r['st']);
            if ($l === '') continue;
            $out[$r['sku']] = ['l' => $l, 'n' => (int) $r['st']];
        }
    }
    echo json_encode((object) $out, JSON_UNESCAPED_UNICODE);
    exit;
}

// Nombre y marca de una lista de códigos (Catálogo PDF: nombre encima del código y resumen por marcas): /api/nombres?codes=A,B → {"A":{"n":"Reloj …","m":"MARCA"}}
// Solo productos públicos; se omite el nombre que es igual al código (productos «Solo Drive»).
if ($uri === '/api/nombres') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $codes = array_slice(array_values(array_unique(array_filter(array_map('trim', explode(',', (string) ($_GET['codes'] ?? ''))), 'strlen'))), 0, 400);
    $out = [];
    if ($codes) {
        $st = getDB()->prepare("SELECT sku, name, brand FROM products WHERE archived = 0 AND sku IN (" . implode(',', array_fill(0, count($codes), '?')) . ")");
        $st->execute($codes);
        foreach ($st->fetchAll() as $r) {
            $n = trim(preg_replace('/\s+/u', ' ', (string) $r['name']));
            if ($n !== '' && mb_strtolower($n, 'UTF-8') === mb_strtolower($r['sku'], 'UTF-8')) $n = '';
            $m = trim((string) $r['brand']);
            if ($n !== '' || $m !== '') $out[$r['sku']] = ['n' => mb_substr($n, 0, 160, 'UTF-8'), 'm' => mb_substr($m, 0, 60, 'UTF-8')];
        }
    }
    echo json_encode((object) $out, JSON_UNESCAPED_UNICODE);
    exit;
}

// Lista de fotos para un catálogo PDF filtrado (mismo texto y filtros que /buscar), en JSON
if ($uri === '/catalogo-pdf/lista') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $db = getDB();
        $pdfQ = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
        $pdfF = catalogFiltersFromRequest($_GET);
        $out = catalogPdfItems($db, $pdfQ, $pdfF);
        // Nombre sugerido del catálogo: marcas, carpetas, categorías y texto elegidos
        $out['name'] = implode(' · ', array_slice(array_merge($pdfF['marca'],
            array_map(fn($id) => folderFilterLabel($db, $id), $pdfF['carpeta']),
            array_map(fn($c) => ucfirst(mb_strtolower($c, 'UTF-8')), $pdfF['cat']), $pdfQ !== '' ? [$pdfQ] : []), 0, 4));
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => 'No se pudo armar la lista.']);
    }
    exit;
}

if ($uri === '/catalogo-pdf') {
    include __DIR__ . '/templates/client/catalog_pdf.php';
    exit;
}

if ($uri === '/enviar-catalogo') {
    include __DIR__ . '/templates/client/catalog_send.php';
    exit;
}

if ($uri === '/extractor') {
    include __DIR__ . '/templates/client/extractor.php';
    exit;
}

if ($uri === '/lista-pedido') {
    include __DIR__ . '/templates/client/order_list.php';
    exit;
}

if ($uri === '/pedido-bodega') {
    if ((int) ($_GET['id'] ?? 0) > 0) {
        requireBodega(); // con ?id=N lee y guarda en el servidor; sin id es solo local
    }
    include __DIR__ . '/templates/client/warehouse_order.php';
    exit;
}

// Pedidos bodega (warehouse_orders): lista roja/verde y su API JSON. Solo admin o equipo con la clave de bodega.
if ($uri === '/pedidos-alistar/entrar' && $method === 'POST') {
    checkRateLimit(10); // frena probar claves a la fuerza
    $next = (string) ($_POST['next'] ?? '/pedidos-alistar');
    if (!preg_match('#^/(pedidos-alistar|pedido-bodega)([/?]|$)#', $next)) {
        $next = '/pedidos-alistar';
    }
    $want = bodegaCookieValue();
    if (!hash_equals($_SESSION['csrf_token'] ?? '', (string) ($_POST['csrf_token'] ?? ''))
        || $want === '' || !hash_equals((string) env('PEDIDOS_CLAVE', ''), (string) ($_POST['clave'] ?? ''))) {
        $_SESSION['bodega_error'] = 'Clave incorrecta.';
        redirect($next);
    }
    setcookie('kino_bodega', $want, ['expires' => time() + 180 * 86400, 'path' => '/', 'httponly' => true, 'secure' => $isHttps, 'samesite' => 'Lax']);
    redirect($next);
}
if (str_starts_with($uri, '/pedidos-alistar')) {
    requireBodega();
}
if ($uri === '/pedidos-alistar') {
    include __DIR__ . '/templates/client/warehouse_orders.php';
    exit;
}
if ($uri === '/pedidos-alistar/api' && $method === 'GET') {
    $woAction = 'list';
    include __DIR__ . '/src/controllers/warehouse_orders.php';
}
if ($uri === '/pedidos-alistar/api' && $method === 'POST') {
    checkRateLimit(30);
    $woAction = 'create';
    include __DIR__ . '/src/controllers/warehouse_orders.php';
}
if ($uri === '/pedidos-alistar/api/agotado' && $method === 'POST') { // alistador / listas: manda agotados a Google Fotos
    checkRateLimit(60);
    $woAction = 'agotado';
    include __DIR__ . '/src/controllers/warehouse_orders.php';
}
if ($uri === '/pedidos-alistar/api/ubicacion') { // antes de la ruta /api/{id}
    if ($method === 'POST') { checkRateLimit(60); $woAction = 'setloc'; } else { $woAction = 'getloc'; }
    include __DIR__ . '/src/controllers/warehouse_orders.php';
}
if (preg_match('#^/pedidos-alistar/api/(\d+)/borrar$#', $uri, $matches) && $method === 'POST') {
    checkRateLimit(10); // frena probar claves a la fuerza
    $woAction = 'delete';
    $woId = (int) $matches[1];
    include __DIR__ . '/src/controllers/warehouse_orders.php';
}
if (preg_match('#^/pedidos-alistar/api/(\d+)/(tomar|soltar)$#', $uri, $matches) && $method === 'POST') {
    checkRateLimit(120); // el celular avisa cada ~30 s que sigue alistando
    $woAction = $matches[2] === 'tomar' ? 'lock' : 'unlock';
    $woId = (int) $matches[1];
    include __DIR__ . '/src/controllers/warehouse_orders.php';
}
if (preg_match('#^/pedidos-alistar/api/(\d+)/facturado$#', $uri, $matches) && $method === 'POST') {
    checkRateLimit(60);
    $woAction = 'invoice';
    $woId = (int) $matches[1];
    include __DIR__ . '/src/controllers/warehouse_orders.php';
}
if (preg_match('#^/pedidos-alistar/api/(\d+)$#', $uri, $matches)) {
    if ($method === 'POST') {
        checkRateLimit(120); // el panel guarda el avance cada vez que se marca algo
    }
    $woAction = $method === 'POST' ? 'save' : 'get';
    $woId = (int) $matches[1];
    include __DIR__ . '/src/controllers/warehouse_orders.php';
}

// Logo subido de la plantilla de Remisión (Admin → 🚚 Remisión)
if (preg_match('#^/lista-pedido/logo/([a-z0-9_-]+)$#', $uri, $matches)) {
    require_once __DIR__ . '/src/services/RemisionTemplate.php';
    RemisionTemplate::serveLogo(getDB(), $matches[1]);
}

if ($uri === '/enviar-catalogo/extraer' && $method === 'POST') {
    checkRateLimit(30);
    $catalogAction = 'extract';
    include __DIR__ . '/src/controllers/catalog_send.php';
    exit;
}

if (preg_match('#^/enviar-catalogo/foto/([a-zA-Z0-9_-]+)$#', $uri, $matches)) {
    checkRateLimit(300); // fotos: precarga + reintentos de una lista larga
    $catalogAction = 'photo';
    $catalogFileId = $matches[1];
    include __DIR__ . '/src/controllers/catalog_send.php';
    exit;
}



// ============================================================
// RUTAS ADMIN
// ============================================================

if ($uri === '/admin' || $uri === '/admin/') {
    requireAdmin();
    include __DIR__ . (adminUiV2() ? '/templates/admin/hoy.php' : '/templates/admin/dashboard.php');
    exit;
}

// Tablero de siempre (con KINO_UI_V2=1, /admin abre «Hoy»)
if ($uri === '/admin/tablero') {
    requireAdmin();
    include __DIR__ . '/templates/admin/dashboard.php';
    exit;
}

// Enlace viejo de «vista anterior»: ya no existe; borra la cookie que haya quedado y vuelve
if ($uri === '/admin/vista') {
    setcookie('kino_vista', '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    redirect(isAdminLoggedIn() ? '/admin' : '/pedidos-alistar');
}

if ($uri === '/admin/usuarios') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_users.php';
    exit;
}

if ($uri === '/admin/products') {
    if (!userCan('products') && !userCan('inventory')) denyAccess(); // «Productos» o «Stock» (este solo edita el stock)
    include __DIR__ . '/src/controllers/admin_products.php';
    exit;
}

if ($uri === '/admin/problemas') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_problems.php';
    exit;
}

if ($uri === '/admin/sync') {
    requireAdmin();
    include __DIR__ . '/templates/admin/sync.php';
    exit;
}

if ($uri === '/admin/registro') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_log.php';
    exit;
}

if ($uri === '/admin/pedidos') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_orders_backup.php';
    exit;
}

if ($uri === '/admin/agotados') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_agotados.php';
    exit;
}

if ($uri === '/admin/condenados') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_condemned.php';
    exit;
}

if ($uri === '/admin/hoja') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_sheet_preview.php';
    exit;
}

if (in_array($uri, ['/admin/manifiestos', '/admin/manifiestos/buscar', '/admin/manifiestos/pdf'], true)) {
    requireAdmin();
    header('Cache-Control: private, no-store');
    require_once __DIR__ . '/src/services/KinoTrace.php';
    if (!KinoTrace::configured()) {
        http_response_code(404);
        exit;
    }
    $manifAction = basename($uri);
    $allowed = $manifAction === 'buscar' ? 'POST' : 'GET';
    if ($method !== $allowed) {
        header('Allow: ' . $allowed);
        http_response_code(405);
        exit;
    }
    if ($manifAction === 'manifiestos') {
        include __DIR__ . '/templates/admin/manifiestos.php';
    } else {
        session_write_close();
        include __DIR__ . '/src/controllers/manifiestos_api.php';
    }
    exit;
}

if ($uri === '/admin/shopify') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_shopify.php';
    exit;
}

if ($uri === '/admin/inventario') {
    requirePerm('inventory');
    include __DIR__ . '/src/controllers/admin_inventory.php';
    exit;
}

if ($uri === '/admin/remision') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_remision.php';
    exit;
}

if ($uri === '/admin/precios') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_prices.php';
    exit;
}

if ($uri === '/admin/photo-check') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_photo_check.php';
    exit;
}

// La importación por Excel se quitó: la hoja maestra es la única fuente
if ($uri === '/admin/import') {
    redirect('/admin/sync');
}

if ($uri === '/admin/products/price' && $method === 'POST') {
    requireAdmin(); // el precio solo lo cambia la cuenta principal (decisión del dueño 2026-12-30)
    include __DIR__ . '/src/controllers/admin_products_price.php';
    exit;
}

if ($uri === '/admin/products/stock' && $method === 'POST') {
    requirePerm('inventory'); // permiso «Stock»
    checkRateLimit(60);
    include __DIR__ . '/src/controllers/admin_products_stock.php';
    exit;
}

if ($uri === '/admin/products/active' && $method === 'POST') {
    requirePerm('products'); // «Registrar o alterar productos»
    include __DIR__ . '/src/controllers/admin_products_active.php';
    exit;
}

if ($uri === '/admin/product/set-cover' && $method === 'POST') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_set_cover.php';
    exit;
}

// ============================================================
// RUTAS GOOGLE DRIVE / MEDIA
// ============================================================

if ($uri === '/admin/media') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_media.php';
    exit;
}

if ($uri === '/admin/google/auth') {
    requireAdmin();
    require_once __DIR__ . '/src/services/GoogleDriveService.php';
    // Google devuelve el código a GOOGLE_REDIRECT_URI. Si ese dominio no es este,
    // la vuelta cae en otro servidor sin tu sesión y la conexión se pierde sin aviso.
    $cbHost = strtolower((string) parse_url(env('GOOGLE_REDIRECT_URI', ''), PHP_URL_HOST));
    $here = strtolower(explode(':', $_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? '')[0]);
    if ($cbHost === '' || ($here !== '' && $cbHost !== $here)) {
        $_SESSION['flash_error'] = 'No se puede conectar Google Drive: GOOGLE_REDIRECT_URI apunta a «'
            . htmlspecialchars($cbHost ?: '(vacío)', ENT_QUOTES, 'UTF-8') . '» pero este sitio es «'
            . htmlspecialchars($here, ENT_QUOTES, 'UTF-8') . '». En Railway pon GOOGLE_REDIRECT_URI = https://'
            . htmlspecialchars($here, ENT_QUOTES, 'UTF-8') . '/admin/google/callback y agrega esa misma URL en Google Cloud'
            . ' (Credenciales → cliente OAuth → URIs de redireccionamiento autorizados).';
        redirect('/admin/media');
    }
    $drive = new GoogleDriveService();
    header('Location: ' . $drive->getAuthUrl());
    exit;
}

if ($uri === '/admin/google/callback') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_google_callback.php';
    exit;
}

if ($uri === '/admin/media/upload' && $method === 'POST') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_media_upload.php';
    exit;
}

if ($uri === '/admin/media/delete' && $method === 'POST') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_media_delete.php';
    exit;
}

if ($uri === '/admin/media/sync-covers' && $method === 'POST') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_sync_covers.php';
    exit;
}

if ($uri === '/admin/media/sin-codigo.csv') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_media_report.php';
    exit;
}

if ($uri === '/admin/media/visibility' && $method === 'POST') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_media_visibility.php';
    exit;
}

if ($uri === '/admin/folders') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_folders.php';
    exit;
}

if ($uri === '/admin/folders/toggle' && $method === 'POST') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_folder_toggle.php';
    exit;
}


if ($uri === '/admin/cache/clear' && $method === 'POST') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_cache_clear.php';
    exit;
}

if ($uri === '/admin/sync-sheets' && $method === 'POST') {
    requireAdmin();
    include __DIR__ . '/src/controllers/admin_sync_sheets.php';
    exit;
}

if ($uri === '/api/cron/sync-covers') {
    session_write_close();
    include __DIR__ . '/src/controllers/admin_sync_covers.php';
    exit;
}

if (preg_match('#^/api/media/([^/]+)$#', $uri, $matches)) {
    // API para obtener media de un producto por SKU
    // Soporta búsqueda bidireccional (padre↔hijo) + caché de 5 min
    session_write_close();
    require_once __DIR__ . '/src/services/GoogleDriveService.php';
    $sku = urldecode($matches[1]);
    $folderId = env('GOOGLE_DRIVE_FOLDER_ID', '');
    $db = getDB();
    $freshRequested = !empty($_GET['fresh']);

    // === Índice local de Drive (sin llamadas a Drive; las portadas las asigna el sync) ===
    require_once __DIR__ . '/src/services/DriveIndex.php';
    if (DriveIndex::isReady($db)) {
        $result = DriveIndex::filesForSku($db, $sku);
        $files = filterHiddenFiles($db, $result['files']);
        header('Cache-Control: public, max-age=60');
        jsonResponse([
            'files' => $files,
            'sku' => $sku,
            'root_sku' => $result['root_sku'],
            'is_variant' => ($sku !== $result['root_sku']),
            'cached' => true,
        ]);
    }

    // Sin índice todavía (antes del primer sync): caché + búsqueda en Drive

    // === CACHÉ: verificar si hay respuesta en caché (TTL 30 min) ===
    if (!$freshRequested) {
        try {
            $cacheStmt = $db->prepare(
                "SELECT files_json, root_sku FROM media_search_cache 
                 WHERE sku = ? AND cached_at > NOW() - INTERVAL 30 MINUTE"
            );
            $cacheStmt->execute([$sku]);
            $cached = $cacheStmt->fetch();
            if ($cached) {
                $files = json_decode($cached['files_json'], true) ?: [];
                $files = filterHiddenFiles($db, $files);
                jsonResponse([
                    'files' => $files,
                    'sku' => $sku,
                    'root_sku' => $cached['root_sku'],
                    'is_variant' => ($sku !== $cached['root_sku']),
                    'cached' => true,
                ]);
            }
        } catch (Exception $e) {
            // Si la tabla no existe aún, ignorar y seguir sin caché
        }
    }

    // === Búsqueda en Drive API (lógica compartida en fetchAndCacheMediaForSku) ===
    $drive = new GoogleDriveService();
    $token = $drive->getValidToken($db);

    if ($token && $folderId) {
        $result = fetchAndCacheMediaForSku($db, $drive, $folderId, $sku);
        $files = filterHiddenFiles($db, $result['files']);

        jsonResponse([
            'files' => $files,
            'sku' => $sku,
            'root_sku' => $result['root_sku'],
            'is_variant' => ($sku !== $result['root_sku']),
            'cached' => false,
        ]);
    } else {
        jsonResponse(['files' => [], 'error' => 'Drive not connected'], 503);
    }
}

/**
 * Descarga un archivo público de Drive sin token (respaldo de /api/download). Solo archivos del índice
 * que no estén ocultos. Original desde drive.usercontent.google.com; si Drive responde una página en vez
 * del archivo y es una imagen, la imagen a tamaño completo de lh3. Devuelve false si no pudo.
 */
function downloadPublicDriveFile(PDO $db, string $fileId): bool
{
    try {
        $stmt = $db->prepare("SELECT name, mime_type FROM drive_index WHERE file_id = ? AND is_folder = 0 AND is_hidden = 0 LIMIT 1");
        $stmt->execute([$fileId]);
        $row = $stmt->fetch();
    } catch (\PDOException $e) {
        $row = false;
    }
    if (!$row) return false;

    $name = (string) $row['name'];
    $mime = (string) ($row['mime_type'] ?: 'application/octet-stream');
    $urls = ["https://drive.usercontent.google.com/download?id={$fileId}&export=download&confirm=t"];
    if (str_starts_with($mime, 'image/')) $urls[] = "https://lh3.googleusercontent.com/d/{$fileId}=s0";

    set_time_limit(0);
    foreach ($urls as $url) {
        $status = 0;
        $type = '';
        $started = false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$status, &$type) {
                if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) { $status = (int) $m[1]; $type = ''; }
                elseif (stripos($line, 'content-type:') === 0) $type = strtolower(trim(substr($line, 13)));
                return strlen($line);
            },
            // Solo empieza a enviar si Drive mandó el archivo (no una página HTML de aviso)
            CURLOPT_WRITEFUNCTION => function ($ch, $data) use (&$status, &$type, &$started, $name, $mime) {
                if (!$started) {
                    if ($status !== 200 || str_starts_with($type, 'text/html')) return 0; // corta y prueba la siguiente
                    $started = true;
                    while (ob_get_level() > 0) ob_end_clean();
                    header('Content-Type: ' . ($type && $type !== 'application/octet-stream' ? $type : $mime));
                    header('Content-Disposition: attachment; filename="' . addslashes($name) . '"');
                    header('Cache-Control: private, max-age=0, no-cache');
                }
                echo $data;
                flush();
                return strlen($data);
            },
        ]);
        curl_exec($ch);
        curl_close($ch);
        if ($started) return true;
    }
    return false;
}

// ============================================================
// DOWNLOAD PROXY — descarga directa de archivos de Drive
// GET /api/download/{fileId}
// Hace proxy autenticado con Drive API para que el usuario
// reciba el archivo sin pasar por la página de confirmación.
// ============================================================

if (preg_match('#^/api/download/([a-zA-Z0-9_-]+)$#', $uri, $matches)) {
    checkRateLimit(60); // 60 descargas/min por IP — evita uso como proxy de ancho de banda
    session_write_close();
    require_once __DIR__ . '/src/services/GoogleDriveService.php';

    $fileId = $matches[1];
    $db = getDB();

    // Solo se descargan archivos del catálogo: del índice de Drive y no ocultos. Sin esto, el token del
    // dueño (acceso a todo su Drive) bajaría cualquier archivo cuyo ID alguien conozca. El admin baja todo.
    if (!isAdminLoggedIn()) {
        $chk = $db->prepare("SELECT 1 FROM drive_index WHERE file_id = ? AND is_folder = 0 AND is_hidden = 0 LIMIT 1");
        $chk->execute([$fileId]);
        if (!$chk->fetchColumn()) {
            http_response_code(404);
            echo 'File not found';
            exit;
        }
    }

    $drive = new GoogleDriveService();
    $token = $drive->getValidToken($db);

    if (!$token) {
        // Sin conexión OAuth (token vencido o revocado): los archivos del índice son públicos,
        // así que se descargan por la URL pública de Drive en vez de mostrar un error.
        if (downloadPublicDriveFile($db, $fileId)) exit;
        http_response_code(503);
        echo 'Drive not connected';
        exit;
    }

    // 1) Get file metadata (name + mimeType)
    $meta = $drive->getFileMetadata($fileId, 'name,mimeType,size');

    if (empty($meta['name'])) {
        http_response_code(404);
        echo 'File not found';
        exit;
    }

    $fileName = $meta['name'];
    $mimeType = $meta['mimeType'] ?? 'application/octet-stream';
    $fileSize = $meta['size'] ?? 0;

    // 2) Stream file content via Drive API alt=media
    $downloadUrl = "https://www.googleapis.com/drive/v3/files/{$fileId}?alt=media";

    // Optimizar para archivos grandes: sin límite de tiempo y sin buffering
    set_time_limit(0);
    ignore_user_abort(true);
    while (ob_get_level() > 0)
        ob_end_flush();

    header('Content-Type: ' . $mimeType);
    header('Content-Disposition: attachment; filename="' . addslashes($fileName) . '"');
    if ($fileSize) {
        header('Content-Length: ' . $fileSize);
    }
    header('Cache-Control: private, max-age=0, no-cache');
    header('Pragma: no-cache');

    $ch = curl_init($downloadUrl);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => ["Authorization: Bearer {$token}"],
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_WRITEFUNCTION => function ($ch, $data) {
            echo $data;
            flush();
            return strlen($data);
        },
    ]);
    curl_exec($ch);
    curl_close($ch);
    exit;
}

// ============================================================
// BATCH COVERS API — una sola llamada para N portadas
// POST /api/covers/batch   body: {"skus": ["sku1","sku2",...]}
// Responde: {"covers": {"sku1": {"url":"...","video":false}, ...}}
// ============================================================

// Qué fotos de una lista siguen visibles (catálogos guardados y Mi selección marcan las que ya no están). Solo BD.
if ($uri === '/api/fotos-vigentes' && $method === 'POST') {
    session_write_close();
    checkRateLimit(60);
    $ids = json_decode(file_get_contents('php://input') ?: '[]', true);
    $ids = array_values(array_unique(array_filter(is_array($ids) ? $ids : [], fn($v) => is_string($v) && preg_match('/^[A-Za-z0-9_-]{10,100}$/', $v))));
    $ids = array_slice($ids, 0, 500);
    $ok = [];
    if ($ids) {
        $st = getDB()->prepare("SELECT file_id FROM drive_index WHERE is_folder = 0 AND is_hidden = 0 AND file_id IN ("
            . implode(',', array_fill(0, count($ids), '?')) . ")");
        $st->execute($ids);
        $ok = $st->fetchAll(PDO::FETCH_COLUMN);
    }
    jsonResponse(['vigentes' => $ok]);
}

if ($uri === '/api/covers/batch' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    checkRateLimit(60); // 60 req/min
    session_write_close(); // Unlock session to prevent blocking concurrent searches
    require_once __DIR__ . '/src/services/GoogleDriveService.php';

    $input = json_decode(file_get_contents('php://input'), true);
    $skus = array_slice(array_unique(array_map('strval', (array) ($input['skus'] ?? []))), 0, 50); // max 50

    if (empty($skus)) {
        jsonCachedResponse(['covers' => new \stdClass()], 300);
    }

    $db = getDB();
    $folderId = env('GOOGLE_DRIVE_FOLDER_ID', '');
    $covers = [];
    $uncachedSkus = [];

    // Con índice local: todas las portadas salen de la BD, sin límite ni Drive.
    // Además se auto-asignan, así la próxima visita ni siquiera llama a este endpoint.
    require_once __DIR__ . '/src/services/DriveIndex.php';
    if (DriveIndex::isReady($db)) {
        // Una sola consulta para saber qué productos aún no tienen portada guardada
        $in = implode(',', array_fill(0, count($skus), '?'));
        $coverStmt = $db->prepare("SELECT sku, cover_image_url FROM products WHERE sku IN ($in)");
        $coverStmt->execute($skus);
        $storedCovers = $coverStmt->fetchAll(PDO::FETCH_KEY_PAIR);

        foreach ($skus as $sku) {
            $files = filterHiddenFiles($db, DriveIndex::filesForSku($db, $sku)['files']);
            if (array_key_exists($sku, $storedCovers) && empty($storedCovers[$sku])) {
                autoAssignCover($db, $sku, $files);
            }
            $covers[$sku] = extractCoverFromFiles($files);
        }
        jsonCachedResponse(['covers' => $covers], 300);
    }

    // 1) Buscar en caché primero
    try {
        $placeholders = implode(',', array_fill(0, count($skus), '?'));
        $cacheStmt = $db->prepare(
            "SELECT sku, files_json FROM media_search_cache 
             WHERE sku IN ($placeholders) AND " . freshCoverCacheSql()
        );
        $cacheStmt->execute($skus);
        $cached = $cacheStmt->fetchAll();

        foreach ($cached as $row) {
            $files = json_decode($row['files_json'], true) ?: [];
            $covers[$row['sku']] = extractCoverFromFiles($files);
        }

        $cachedSkus = array_column($cached, 'sku');
        $uncachedSkus = array_diff($skus, $cachedSkus);
    } catch (Exception $e) {
        $uncachedSkus = $skus;
    }

    // 2) Búsqueda en Drive en vivo ACOTADA para SKUs sin caché.
    // La versión sin límite se deshabilitó por rendimiento (bloqueos de 15+ seg
    // cuando faltaban muchas portadas). Ahora se procesan máximo 5 SKUs por
    // petición: cada búsqueda se cachea y auto-asigna portada, así el catálogo
    // se va auto-sanando con cada visita sin bloquear la página.
    if (!empty($uncachedSkus)) {
        $drive = new GoogleDriveService();
        $token = $drive->getValidToken($db);
        if ($token && $folderId) {
            foreach (array_slice(array_values($uncachedSkus), 0, 5) as $liveSku) {
                try {
                    $result = fetchAndCacheMediaForSku($db, $drive, $folderId, $liveSku);
                    if (!empty($result['files'])) {
                        $covers[$liveSku] = extractCoverFromFiles($result['files']);
                    }
                } catch (Exception $e) {
                    // seguir con el resto de SKUs
                }
            }
        }
    }

    // 3) SKUs sin resultado → null
    foreach ($skus as $sku) {
        if (!isset($covers[$sku])) {
            $covers[$sku] = null;
        }
    }

    jsonCachedResponse(['covers' => $covers], 300);
}

// extractCoverFromFiles() ahora definida en src/helpers.php

// ============================================================
// WEBHOOK: Google Sheets → sincronización incremental automática
// POST /api/webhook/sheets   Header: X-Webhook-Secret: VALOR
// ============================================================

if ($uri === '/api/webhook/sheets' && $method === 'POST') {
    session_write_close();
    include __DIR__ . '/src/controllers/webhook_sheets.php';
    exit;
}

// ============================================================
// HEALTH CHECK
// ============================================================

// Resumen de la revisión del sistema (SystemReview): solo números y fechas, sin textos de error
if ($uri === '/api/estado-sistema') {
    require_once __DIR__ . '/src/services/SystemReview.php';
    try {
        jsonCachedResponse(SystemReview::publicSummary(getDB()), 60);
    } catch (\Throwable $e) {
        jsonResponse(['ok' => null], 500);
    }
}

if ($uri === '/health') {
    try {
        $db = getDB();
        $db->query("SELECT 1");
        jsonCachedResponse(['status' => 'ok', 'db' => 'connected'], 10);
    } catch (\Exception $e) {
        jsonResponse(['status' => 'error', 'db' => $e->getMessage()], 500);
    }
}

// ============================================================
// 404
// ============================================================
http_response_code(404);
include __DIR__ . '/templates/404.php';
