<?php
/**
 * Database backup script — dumps the full database to a timestamped .sql
 * file and prunes old backups beyond the retention count.
 *
 * Run manually:  php database/backup.php
 * Schedule it (recommended for real use):
 *   - Windows (local/XAMPP): Task Scheduler -> Create Task -> Trigger daily
 *     -> Action: C:\xampp\php\php.exe C:\xampp\htdocs\oaa-backend\database\backup.php
 *   - Linux (real hosting):  crontab -e
 *     0 3 * * * php /path/to/oaa-backend/database/backup.php
 *
 * Backups are written to storage/backups/ (outside public/, so they're
 * not web-accessible — same reasoning as .env). This is local backup
 * only: for real disaster recovery (server loss, not just "oops I broke
 * the data"), these files also need to be copied somewhere off this
 * machine — a cloud storage bucket, another server, etc. That off-site
 * copy step isn't done by this script and needs its own setup.
 */

require __DIR__ . '/../vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->load();

$dbHost = $_ENV['DB_HOST'] ?? '127.0.0.1';
$dbPort = $_ENV['DB_PORT'] ?? '3306';
$dbName = $_ENV['DB_NAME'] ?? 'oaa_db';
$dbUser = $_ENV['DB_USER'] ?? 'root';
$dbPass = $_ENV['DB_PASS'] ?? '';

$backupDir = __DIR__ . '/../storage/backups';
if (!is_dir($backupDir)) {
    mkdir($backupDir, 0775, true);
}

$timestamp = date('Y-m-d_His');
$outFile = "{$backupDir}/{$dbName}_{$timestamp}.sql";

// mysqldump location varies by OS/install; try common spots, fall back to PATH.
$candidates = [
    'C:\\xampp\\mysql\\bin\\mysqldump.exe',
    '/usr/bin/mysqldump',
    '/usr/local/bin/mysqldump',
    'mysqldump',
];
$mysqldump = null;
foreach ($candidates as $c) {
    if ($c === 'mysqldump' || is_file($c)) {
        $mysqldump = $c;
        break;
    }
}

$passArg = $dbPass !== '' ? '-p' . escapeshellarg($dbPass) : '';
$cmd = sprintf(
    '%s -h %s -P %s -u %s %s %s > %s',
    escapeshellarg($mysqldump),
    escapeshellarg($dbHost),
    escapeshellarg($dbPort),
    escapeshellarg($dbUser),
    $passArg,
    escapeshellarg($dbName),
    escapeshellarg($outFile)
);

exec($cmd, $output, $exitCode);

if ($exitCode !== 0 || !is_file($outFile) || filesize($outFile) === 0) {
    fwrite(STDERR, "Backup FAILED (exit code {$exitCode}).\n");
    if (is_file($outFile)) {
        unlink($outFile); // don't leave a broken/empty backup file around
    }
    exit(1);
}

echo "Backup created: {$outFile} (" . round(filesize($outFile) / 1024, 1) . " KB)\n";

// Keep only the most recent N backups.
$retain = 14;
$files = glob("{$backupDir}/{$dbName}_*.sql");
usort($files, fn($a, $b) => filemtime($b) - filemtime($a));
foreach (array_slice($files, $retain) as $old) {
    unlink($old);
    echo "Pruned old backup: {$old}\n";
}
