<?php
/**
 * Importar desde KYTE (solo admin): sube el Excel de productos, muestra la vista previa y solo escribe con «Aplicar».
 * El plan se guarda unos minutos en un archivo temporal ligado a la sesión (no en la base).
 */
require_once __DIR__ . '/../services/KyteImport.php';
require_once __DIR__ . '/../services/SheetWriter.php';
require_once __DIR__ . '/../services/MasterSheet.php';
require_once __DIR__ . '/../services/XlsxWriter.php';

header('Cache-Control: no-store');
$db = getDB();
$error = null;
$flash = $_SESSION['kyte_flash'] ?? null;
unset($_SESSION['kyte_flash']);
$tmp = fn(string $t) => sys_get_temp_dir() . '/kyte_plan_' . preg_replace('/[^a-f0-9]/', '', $t) . '.json';
$load = function () use ($tmp): ?array {
    $t = (string) ($_SESSION['kyte_token'] ?? '');
    if ($t === '' || !is_file($tmp($t)) || filemtime($tmp($t)) < time() - 3600) return null;
    return json_decode((string) file_get_contents($tmp($t)), true) ?: null;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if (empty($_SESSION['csrf_token']) || !verifyCsrf()) throw new RuntimeException('La sesión expiró. Recarga la página.');
        $action = (string) ($_POST['accion'] ?? '');
        if ($action === 'analizar') {
            $up = $_FILES['archivo'] ?? null;
            if (!$up || $up['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Selecciona el Excel de productos de KYTE (.xlsx).');
            $kyte = KyteImport::parseRows(InventoryImport::readFile($up['tmp_name'], (string) $up['name']));
            $plan = KyteImport::analyze($db, $kyte);
            $t = bin2hex(random_bytes(8));
            file_put_contents($tmp($t), json_encode(['kyte' => $kyte, 'plan' => $plan, 'file' => (string) $up['name']], JSON_UNESCAPED_UNICODE));
            $_SESSION['kyte_token'] = $t;
        } elseif ($action === 'aplicar') {
            $data = $load();
            if (!$data) throw new RuntimeException('La vista previa venció. Sube el Excel otra vez.');
            if (($_POST['confirmo'] ?? '') !== '1') throw new RuntimeException('Marca la casilla de confirmación.');
            set_time_limit(300);
            $res = KyteImport::apply($db, $data['kyte'], $data['plan']);
            if (!$res['ok']) throw new RuntimeException($res['msg']);
            @unlink($tmp((string) $_SESSION['kyte_token']));
            unset($_SESSION['kyte_token']);
            $_SESSION['kyte_flash'] = '✅ ' . $res['msg'];
            header('Location: /admin/kyte');
            exit;
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$data = $load();
if (($_GET['descargar'] ?? '') === '1' && $data) {
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="Previo_KYTE_' . date('Y-m-d') . '.xlsx"');
    echo KyteImport::reportXlsx($data['plan'], $data['kyte']);
    exit;
}
$plan = $data['plan'] ?? null;
$number = fn($n) => number_format((float) ($n ?? 0), 0, ',', '.');
include __DIR__ . '/../../templates/admin/kyte.php';
