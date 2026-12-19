<?php
/**
 * Respaldo de la «Hoja master» en Google Drive y sync automático tras cada cambio (decisión del dueño 2026-12-19:
 * «cuando haya cambios en la Hoja master que se respalde y el sistema mande a sincronizar, y las portadas también»).
 *   save(): sube un CSV con la hoja completa a la carpeta «Respaldos Hoja master (visor)» de Mi unidad
 *           (env HOJA_BACKUP_FOLDER_ID la cambia). Deja los últimos HOJA_BACKUP_KEEP (200). Nunca dentro de la
 *           carpeta del catálogo (GOOGLE_DRIVE_FOLDER_ID), así el índice no la recorre.
 *   requestSync(): marca «hoja pendiente» y lanza en segundo plano `cli_sync.php rapido` (hoja → portadas).
 * SheetWriter respalda ANTES de escribir; la revisión rápida respalda cada cambio que vea (también los hechos a mano).
 */
require_once __DIR__ . '/GoogleDriveService.php';

class SheetBackup
{
    const FOLDER_NAME = 'Respaldos Hoja master (visor)';
    const PREFIX = 'HojaMaster_';

    /** Sube $csv a Drive con la fecha y el motivo en el nombre. @return string nombre del archivo @throws RuntimeException */
    public static function save(PDO $db, string $csv, string $reason): string
    {
        $drive = new GoogleDriveService();
        if (!$drive->getValidToken($db)) throw new RuntimeException('no hay conexión a Google Drive para el respaldo (reconectar en Admin → Media)');
        $folder = trim((string) env('HOJA_BACKUP_FOLDER_ID', ''));
        if ($folder === '') {
            $folder = $drive->findChildByName('root', self::FOLDER_NAME, true)
                ?: ($drive->createFolder('root', self::FOLDER_NAME)['id'] ?? null);
            if (!$folder) throw new RuntimeException('no se pudo crear la carpeta de respaldos de la Hoja master en Drive');
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('America/Bogota'));
        $name = self::PREFIX . $now->format('Y-m-d_H-i-s') . '_' . preg_replace('/[^a-z0-9]+/', '-', strtolower($reason)) . '.csv';
        $path = tempnam(sys_get_temp_dir(), 'hoja');
        try {
            file_put_contents($path, $csv);
            $res = $drive->uploadFile($folder, $name, $path, 'text/csv');
            if (empty($res['id'])) throw new RuntimeException('no se pudo subir el respaldo de la Hoja master: ' . ($res['error']['message'] ?? 'sin respuesta'));
        } finally {
            @unlink($path);
        }
        setAppSetting($db, 'sheet_backup_at', (string) time());
        self::prune($drive, $folder);
        return $name;
    }

    /** Filas (como las da la API de Sheets) → texto CSV */
    public static function rowsToCsv(array $rows): string
    {
        $f = fopen('php://temp', 'r+');
        foreach ($rows as $r) fputcsv($f, array_map(fn($v) => is_scalar($v) ? (string) $v : '', $r), ',', '"', '');
        rewind($f);
        $csv = stream_get_contents($f);
        fclose($f);
        return $csv;
    }

    /** Segundos desde el último respaldo (muy grande si nunca hubo) */
    public static function age(PDO $db): int
    {
        try {
            $st = $db->prepare("SELECT value FROM app_settings WHERE name = 'sheet_backup_at'");
            $st->execute();
            return time() - (int) $st->fetchColumn();
        } catch (\Throwable $e) {
            return PHP_INT_MAX;
        }
    }

    /**
     * Tras escribir la Hoja master: deja marcado que hay cambios y lanza la revisión rápida en segundo plano
     * (sincroniza la hoja y luego las portadas). Si ya hay una corriendo, esa repite al terminar por la marca.
     */
    public static function requestSync(PDO $db): void
    {
        try { setAppSetting($db, 'sheet_sync_pending', (string) time()); } catch (\Throwable $e) { /* sin tabla: la vuelta de 10 min lo verá igual */ }
        if (env('AUTO_SYNC', '1') === '0' || !function_exists('exec')) return;
        $php = PHP_BINDIR . '/php';
        $script = realpath(__DIR__ . '/../../scripts/cli_sync.php');
        if (!is_file($php) || !$script) return;
        @exec('nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($script) . ' rapido > /dev/null 2>&1 &');
    }

    private static function prune(GoogleDriveService $drive, string $folder): void
    {
        $keep = max(20, (int) env('HOJA_BACKUP_KEEP', '200'));
        $files = array_filter($drive->listFiles($folder)['files'] ?? [], fn($f) => strncmp($f['name'], self::PREFIX, strlen(self::PREFIX)) === 0);
        if (count($files) <= $keep) return;
        usort($files, fn($a, $b) => strcmp($b['name'], $a['name']));
        foreach (array_slice($files, $keep) as $f) $drive->deleteFile($f['id']);
    }
}
