<?php
/**
 * Minimal migration runner. Tracks what's already applied in a
 * `migrations` table and runs any new .sql files in order.
 *
 * Usage: php database/migrate.php
 */
require __DIR__ . '/../vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->load();

use App\Database;

$pdo = Database::conn();

$pdo->exec("CREATE TABLE IF NOT EXISTS migrations (
  id INT AUTO_INCREMENT PRIMARY KEY,
  filename VARCHAR(255) NOT NULL UNIQUE,
  applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
)");

$applied = $pdo->query("SELECT filename FROM migrations")->fetchAll(PDO::FETCH_COLUMN);

$files = glob(__DIR__ . '/migrations/*.sql');
sort($files);

$ran = 0;
foreach ($files as $file) {
    $name = basename($file);
    if (in_array($name, $applied, true)) {
        continue;
    }
    $sql = file_get_contents($file);
    $pdo->exec($sql);
    $stmt = $pdo->prepare("INSERT INTO migrations (filename) VALUES (?)");
    $stmt->execute([$name]);
    echo "Applied: {$name}\n";
    $ran++;
}

echo $ran ? "\n{$ran} migration(s) applied.\n" : "Already up to date.\n";
