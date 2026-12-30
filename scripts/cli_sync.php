<?php
/**
 * Sincronización sin botones (la usa scripts/sync_loop.sh al arrancar y cada hora).
 *   php scripts/cli_sync.php hoja       = Admin → "Sincronizar hoja" (hoja maestra → productos, familias, fotos)
 *   php scripts/cli_sync.php portadas   = Admin → "Sincronizar portadas" (índice de Drive, carpetas, enlace y portadas)
 *   php scripts/cli_sync.php carpetas   = solo BD: oculta carpetas "archivado"/"desactivados" y recalcula carpetas ocultas
 *                                         (rápido; corre primero para no esperar a la hoja ni a Drive)
 *   php scripts/cli_sync.php indice     = índice de búsqueda (SearchIndex::rebuild); también lo rehacen relink y carpetas
 *   php scripts/cli_sync.php imagenes   = búsqueda por foto: huella de las portadas nuevas (solo con JINA_API_KEY;
 *                                         sync_loop.sh la corre en su propio ciclo cada 5 min)
 *   php scripts/cli_sync.php pedidos    = copia de Pedidos bodega (Excel + JSON) en Google Drive, una vez al día desde
 *                                         las PEDIDOS_BACKUP_HOUR (22) hora Colombia; `pedidos ya` = ahora mismo
 *   php scripts/cli_sync.php respaldobd = copia completa de MySQL (.sql.gz) en Google Drive, una vez al día desde
 *                                         las BACKUP_DB_HOUR (3) hora Colombia; `respaldobd ya` = ahora mismo
 *   php scripts/cli_sync.php rapido     = revisión barata (cada SYNC_QUICK_MINUTES): si el contenido de la hoja cambió, la respalda
 *                                         en Drive y sincroniza hoja + portadas; solo recorre Drive si la API de cambios dice que
 *                                         algo cambió dentro de la carpeta. SheetWriter la lanza también al escribir la hoja.
 *   php scripts/cli_sync.php comparar [ciclos] [pausa_seg] = fase 4: compara Hoja master ↔ visor ↔ Google Fotos SIN escribir nada (2 ciclos)
 *   php scripts/cli_sync.php revision   = 2 veces al día (REVISION_HORAS «7,14», hora Colombia): asegura hoja + portadas completas
 *                                         y revisa errores (SystemReview); informe en Admin → Registro; `revision ya` = ahora
 *   php scripts/cli_sync.php agotados   = reintenta enviar a Google Fotos (KINO CATÁLOGO CONTROL) los agotados que quedaron pendientes
 * Ejecuta el MISMO controlador que el botón del admin (con su seguro de "no ocultar medio catálogo").
 * Un proceso por paso: los controladores terminan con exit al responder.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../src/helpers.php';
require_once __DIR__ . '/../src/services/ErrorLog.php';
require_once __DIR__ . '/../src/services/DriveIndex.php';
ErrorLog::install(); // avisos y fatales de los pasos del sync también van al registro

$controllers = [
    'hoja' => __DIR__ . '/../src/controllers/admin_sync_sheets.php',
    'portadas' => __DIR__ . '/../src/controllers/admin_sync_covers.php',
];
$step = $argv[1] ?? '';
if ($step === 'carpetas') {
    require_once __DIR__ . '/../src/services/DriveIndex.php';
    $db = getDB();
    acquireSyncLock($db, 600); // si hay otro sync corriendo, esperar a que termine
    $s = DriveIndex::refreshFolderState($db);
    $link = $s['product_covers_cleared'] ? DriveIndex::relink($db) : null;
    echo '[' . date('Y-m-d H:i:s') . '] Sincronizar carpetas: ' . json_encode($s + ['relinked' => (bool) $link]) . "\n";
    exit(0);
}
if ($step === 'comparar') { // solo lectura
    require_once __DIR__ . '/../src/services/MasterCompare.php';
    try {
        $r = MasterCompare::cycles(getDB(), min(10, max(2, (int) ($argv[2] ?? 2))), max(0, (int) ($argv[3] ?? 0)));
    } catch (Throwable $e) {
        fwrite(STDERR, 'Comparación no realizada: ' . $e->getMessage() . "\n");
        exit(1);
    }
    foreach ($r['ciclos'] as $i => $c) echo 'Ciclo ' . ($i + 1) . " {$c['at']}: {$c['total']} diferencias " . json_encode($c['counts']) . ' huella ' . substr($c['fingerprint'], 0, 12) . "\n";
    echo ($r['estable'] ? 'ESTABLE: mismas diferencias en todos los ciclos.' : 'CAMBIÓ entre ciclos: revisar antes de actuar.') . "\n";
    foreach (array_slice($r['ultimo']['rows'], 0, 200) as $x) echo "{$x['tipo']}\t{$x['sku']}\t" . ($x['master'] ?? '') . "\t" . ($x['visor'] ?? '') . "\n";
    exit($r['estable'] ? 0 : 2);
}
if ($step === 'agotados') {
    require_once __DIR__ . '/../src/services/Agotados.php';
    $r = Agotados::flushAll(getDB(), 10, 25); // hasta 5.000 por vuelta (tandas de 500)
    echo '[' . date('Y-m-d H:i:s') . '] Agotados: ' . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
    exit(0);
}
if ($step === 'rapido') {
    require_once __DIR__ . '/../src/services/MasterSheet.php';
    require_once __DIR__ . '/../src/services/GoogleDriveService.php';
    require_once __DIR__ . '/../src/services/SheetBackup.php';
    $db = getDB();
    $log = fn(string $m) => print('[' . date('Y-m-d H:i:s') . '] Revisión rápida: ' . $m . "\n");
    // Ejecuta un paso completo en otro proceso y dice si terminó bien (mira sync_status; ocupado = no cuenta)
    $okAt = fn(string $n) => (string) $db->query("SELECT last_ok_at FROM sync_status WHERE name = " . $db->quote($n))->fetchColumn();
    $runStep = function (string $step, string $status) use ($okAt): bool {
        $before = $okAt($status);
        passthru('php ' . escapeshellarg(__FILE__) . ' ' . $step . ' 2>&1 | cut -c1-1000');
        return $okAt($status) !== $before;
    };
    $setting = function (string $k, ?string $v = null) use ($db): string {
        if ($v !== null) { setAppSetting($db, $k, $v); return $v; }
        try { $st = $db->prepare('SELECT value FROM app_settings WHERE name = ?'); $st->execute([$k]); return (string) $st->fetchColumn(); }
        catch (\Throwable $e) { return ''; }
    };

    // Una sola revisión rápida a la vez (la del ciclo de 10 min o la que lanza SheetWriter al escribir la hoja)
    try { if (!$db->query("SELECT GET_LOCK('vf_rapido', 0)")->fetchColumn()) exit(0); } catch (\Throwable $e) { /* sin candado, sigue */ }

    // 1) Hoja: misma huella que la última sincronizada → no hacer nada. Si cambió: respaldo en Drive, hoja y portadas
    //    (decisión del dueño 2026-12-19). Si mientras tanto el visor volvió a escribir la hoja, se repite (máx. 3).
    $coversDone = false;
    for ($round = 0; $round < 3; $round++) {
        $started = time();
        try {
            $csv = MasterSheet::fetchCsv();
            $hash = md5($csv);
            if ($hash !== $setting('sheet_csv_hash')) {
                $log('la hoja cambió, respaldando y sincronizando…');
                try { SheetBackup::save($db, $csv, 'cambio'); } catch (\Throwable $e) { $log('respaldo de la hoja falló (' . $e->getMessage() . ')'); }
                if ($runStep('hoja', 'hoja')) {
                    $setting('sheet_csv_hash', $hash);
                    $log('hoja lista, ahora portadas…');
                    $coversDone = $runStep('portadas', 'drive');
                }
            }
        } catch (\Throwable $e) {
            $log('hoja no disponible (' . $e->getMessage() . ')');
            break;
        }
        if ((int) $setting('sheet_sync_pending') < $started) break; // nadie escribió la hoja durante esta vuelta
        sleep(5); // la exportación CSV de Google tarda unos segundos en mostrar lo recién escrito
    }

    // 2) Drive: ¿cambió algo dentro de la carpeta raíz?
    $root = env('GOOGLE_DRIVE_FOLDER_ID', '');
    $drive = new GoogleDriveService();
    if ($root === '' || empty($drive->getValidToken($db)) || !DriveIndex::isReady($db)) exit(0);
    $tok = $setting('drive_changes_token');
    if ($tok === '') { // primera vez: marcar el punto de partida (la sync completa de cada hora cubre lo anterior)
        $start = $drive->getChangesStartToken();
        if ($start) $setting('drive_changes_token', $start);
        exit(0);
    }
    $res = $drive->listChangesSince($tok);
    if ($res === null) { $log('Drive no respondió (' . $drive->lastRequestError . ')'); exit(0); }
    $known = array_flip($db->query('SELECT file_id FROM drive_index')->fetchAll(PDO::FETCH_COLUMN));
    $known[$root] = true;
    $relevant = 0;
    foreach ($res['changes'] as $c) {
        if (isset($known[$c['fileId'] ?? ''])) { $relevant++; continue; }
        if (!empty($c['removed']) || !empty($c['file']['trashed'])) continue; // algo ajeno que ya no está
        foreach ($c['file']['parents'] ?? [] as $p) {
            if (isset($known[$p])) { $relevant++; break; }
        }
    }
    if ($relevant === 0 || $coversDone) { // portadas ya corrió por el cambio de la hoja: cubre esto también
        $setting('drive_changes_token', $res['next']);
        exit(0); // nada que ver con nuestra carpeta
    }
    $log("Drive: {$relevant} cambios en la carpeta, sincronizando…");
    if ($runStep('portadas', 'drive')) $setting('drive_changes_token', $res['next']);
    exit(0);
}
if ($step === 'revision') {
    // Dos veces al día (REVISION_HORAS, hora Colombia; «ya» = ahora): sync completa (hoja + portadas) y revisión
    // de errores. Si otra sync tiene el candado, reintenta hasta 3 veces con 60 s. Informe en Admin → 🧾 Registro.
    require_once __DIR__ . '/../src/services/SystemReview.php';
    $db = getDB();
    $slot = (($argv[2] ?? '') === 'ya') ? SystemReview::now()->format('Y-m-d H') . ' ya' : SystemReview::dueSlot($db);
    if ($slot === null) exit(0);
    $since = (SystemReview::latest($db)['_created'] ?? '') ?: (string) $db->query('SELECT NOW() - INTERVAL 12 HOUR')->fetchColumn();
    $okAt = fn(string $n) => (string) $db->query("SELECT last_ok_at FROM sync_status WHERE name = " . $db->quote($n))->fetchColumn();
    $run = [];
    foreach (['hoja' => 'hoja', 'portadas' => 'drive'] as $s => $status) {
        // la vuelta de cada hora la acaba de hacer (hace < 15 min): no repetir
        $run[$s] = (bool) $db->query("SELECT 1 FROM sync_status WHERE name = " . $db->quote($status) . " AND last_ok_at > NOW() - INTERVAL 15 MINUTE")->fetchColumn();
        for ($try = 0; $try < 3 && !$run[$s]; $try++) {
            if ($try) sleep(60);
            $before = $okAt($status);
            passthru('php ' . escapeshellarg(__FILE__) . ' ' . $s . ' 2>&1 | cut -c1-1000');
            $run[$s] = $okAt($status) !== $before;
        }
    }
    $r = SystemReview::check($db, $run, $since);
    SystemReview::save($db, $slot, $r);
    echo '[' . date('Y-m-d H:i:s') . '] Revisión del sistema: ' . ($r['ok'] ? 'todo bien' : implode(' | ', $r['problemas']))
        . " ({$r['errores_nuevos']} errores nuevos en el registro)\n";
    exit($r['ok'] ? 0 : 1);
}
if ($step === 'indice') {
    $r = SearchIndex::rebuild(getDB());
    echo '[' . date('Y-m-d H:i:s') . '] Índice de búsqueda: ' . json_encode($r) . "\n";
    exit(0);
}
if ($step === 'imagenes') {
    require_once __DIR__ . '/../src/services/ImageSearch.php';
    if (!ImageSearch::enabled()) {
        exit(0); // sin JINA_API_KEY la búsqueda por foto está apagada
    }
    // Sin saldo o clave mala: no reintentar cada 5 min (cada vuelta descarga fotos en vano); probar 1 vez por hora
    $last = ImageSearch::lastRun();
    if ($last && in_array($last['causa'] ?? '', ['saldo', 'clave'], true) && strtotime($last['at'] ?? '') > time() - 3600) {
        exit(0);
    }
    $r = ImageSearch::indexPending(getDB(), (int) env('IMAGE_INDEX_MAX_SECONDS', '1500'));
    if ($r['pendientes'] > 0 || $r['error']) { // sin nada pendiente no ensucia el log (corre cada 5 min)
        ImageSearch::saveLastRun($r);
        echo '[' . date('Y-m-d H:i:s') . '] Búsqueda por foto: ' . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
    }
    exit(0);
}
if ($step === 'pedidos') {
    require_once __DIR__ . '/../src/services/OrdersBackup.php';
    $now = (bool) (($argv[2] ?? '') === 'ya');
    if (!$now && (int) OrdersBackup::now()->format('G') < (int) env('PEDIDOS_BACKUP_HOUR', '22')) {
        exit(0); // aún no es de noche (hora Colombia)
    }
    $db = getDB();
    if (!$now && !(int) $db->query('SELECT COUNT(*) FROM warehouse_orders')->fetchColumn()) {
        exit(0); // sin pedidos no hay nada que copiar
    }
    $r = OrdersBackup::toDrive($db, $now);
    if (empty($r['skipped'])) {
        echo '[' . date('Y-m-d H:i:s') . '] Copia de pedidos: ' . $r['msg'] . "\n";
    }
    exit($r['ok'] ? 0 : 1);
}
if ($step === 'respaldobd') {
    require_once __DIR__ . '/../src/services/DbBackup.php';
    $now = (bool) (($argv[2] ?? '') === 'ya');
    if (!$now && (int) DbBackup::now()->format('G') < (int) env('BACKUP_DB_HOUR', '3')) {
        exit(0); // aún no es la hora (hora Colombia)
    }
    $r = DbBackup::toDrive(getDB(), $now);
    if (empty($r['skipped'])) {
        echo '[' . date('Y-m-d H:i:s') . '] ' . $r['msg'] . "\n";
        if (!$r['ok']) {
            ErrorLog::record('php', 'respaldo', $r['msg'], __FILE__, __LINE__); // un respaldo fallido se ve en Admin → 🧾 Registro
        }
    }
    exit($r['ok'] ? 0 : 1);
}
if (!isset($controllers[$step])) {
    fwrite(STDERR, "Uso: php scripts/cli_sync.php hoja|portadas|carpetas|indice|imagenes|pedidos|respaldobd|rapido|revision [ya]\n");
    exit(1);
}

// Los controladores piden el token CSRF del admin: en la línea de comandos se da por bueno
$_SESSION = ['csrf_token' => bin2hex(random_bytes(16))];
$_SERVER['HTTP_X_CSRF_TOKEN'] = $_SESSION['csrf_token'];
$_SERVER['REQUEST_METHOD'] = 'POST';

// Todo en un buffer (así header() no protesta) y una línea de log con fecha al terminar
$prefix = '[' . date('Y-m-d H:i:s') . "] Sincronizar {$step}: ";
ob_start(fn(string $out) => $out === '' ? '' : $prefix . $out . "\n");
include $controllers[$step];
