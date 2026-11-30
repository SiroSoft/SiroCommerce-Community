<?php

declare(strict_types=1);

/**
 * MySQL 8.0 migration gate.
 *
 * Why this exists: v0.3.10 shipped extension migrations that the full
 * backend suite (SQLite) accepted but MySQL 8.0 rejected when the plugins
 * were enabled on production:
 *
 *   - Auto-generated index/unique names (`idx_<table>_<cols>`,
 *     `uq_<table>_<cols>`) longer than 64 characters — MySQL error 1059
 *     "Identifier name ... is too long" (Gift Cards, GDPR).
 *   - `smallint` maps to `TINYINT(1)` on MySQL, so
 *     `->default(280)` is out of range — MySQL error 1067
 *     "Invalid default value for 'message_max_length'" (Wishlist).
 *
 * SQLite accepts all of the above, so no SQLite run can catch this class
 * of bug. This gate runs EVERY migration — all core migrations plus every
 * extension migration in the tree — against a fresh, real MySQL 8.0
 * database and fails on any MySQL error, exactly as production enable
 * would hit it.
 *
 * Exit codes: 0 PASS, 1 FAIL (a migration broke on MySQL), 2 BLOCKED
 * (no usable MySQL 8.0 server reachable).
 *
 * Environment:
 *   TEST_DB_HOST       MySQL host (default localhost — the unix socket, so
 *                      the Ubuntu auth_socket root login works with no
 *                      password; use 127.0.0.1 for TCP with a password user)
 *   TEST_DB_PORT       MySQL port (default 3306)
 *   TEST_DB_USERNAME   MySQL user (default root)
 *   TEST_DB_PASSWORD   MySQL password (default empty)
 *   MYSQL_GATE_DATABASE  Gate database, dropped and recreated on every
 *                        run (default sirocommerce_migration_gate).
 *                        The name must be a safe identifier and must not
 *                        be a production/test database.
 *   MYSQL_GATE_EVIDENCE_FILE  Optional path to write a JSON evidence file.
 *
 * Run (from backend/):  php8.3 scripts/check-mysql-migrations.php
 *                        composer check:mysql-migrations
 * Release gate:          npm run release:gate (mysql-migrations step)
 *
 * The gate database is left in place after the run for inspection; the
 * next run drops and recreates it.
 */

use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionMigrationRunner;
use Siro\Core\Database;
use Siro\Core\Schema;

$backend = dirname(__DIR__);
if (!defined('BASE_PATH')) {
    define('BASE_PATH', $backend);
}
require $backend . '/vendor/autoload.php';

const MYSQL_GATE_EXIT_PASS = 0;
const MYSQL_GATE_EXIT_FAIL = 1;
const MYSQL_GATE_EXIT_BLOCKED = 2;

// Guard: the autoloader must resolve app classes from THIS checkout. A
// symlinked vendor/ from another checkout would silently run that
// checkout's migrations instead of this tree's — refuse rather than
// report a wrong result.
$guardFile = (new ReflectionClass(App\Modules\Extension\Application\ExtensionMigrationRunner::class))->getFileName();
if (!is_string($guardFile) || !str_starts_with($guardFile, $backend . DIRECTORY_SEPARATOR)) {
    fwrite(STDERR, 'mysql-migrations: BLOCKED: autoloader resolves app classes outside ' . $backend . ' (' . (string) $guardFile . '); run composer install in this checkout instead of symlinking vendor/' . PHP_EOL);
    exit(MYSQL_GATE_EXIT_BLOCKED);
}

/**
 * @var array{
 *   manifest_version: int,
 *   proof: string,
 *   status: string,
 *   started_at_utc: string,
 *   finished_at_utc?: string,
 *   reason?: string,
 *   mysql_version: string|null,
 *   database: string|null,
 *   core: array{total: int, migrated: int, failed: array{file: string, error: string}|null},
 *   extensions: array{discovered: int, with_migrations: int, migrated: int, skipped: int, failed: array{extension?: string, error?: string, uncovered_migration_dirs?: list<string>}|null},
 *   tables: int,
 *   longest_index_name: int,
 *   index_name_violations: list<string>
 * } $report
 */
$report = [
    'manifest_version' => 1,
    'proof' => 'mysql8-migrations',
    'status' => 'FAIL',
    'started_at_utc' => gmdate('c'),
    'mysql_version' => null,
    'database' => null,
    'core' => ['total' => 0, 'migrated' => 0, 'failed' => null],
    'extensions' => ['discovered' => 0, 'with_migrations' => 0, 'migrated' => 0, 'skipped' => 0, 'failed' => null],
    'tables' => 0,
    'longest_index_name' => 0,
    'index_name_violations' => [],
];

$fail = static function (string $message, int $exit = MYSQL_GATE_EXIT_FAIL) use (&$report): never {
    $report['status'] = $exit === MYSQL_GATE_EXIT_BLOCKED ? 'BLOCKED' : 'FAIL';
    $report['finished_at_utc'] = gmdate('c');
    $report['reason'] = $message;
    writeMysqlGateEvidence($report);
    fwrite(STDERR, 'mysql-migrations: ' . $report['status'] . ': ' . $message . PHP_EOL);
    exit($exit);
};

/** @param array<string, mixed> $report */
function writeMysqlGateEvidence(array $report): void
{
    $file = getenv('MYSQL_GATE_EVIDENCE_FILE');
    if (!is_string($file) || $file === '') return;
    $dir = dirname($file);
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    file_put_contents($file, json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL, LOCK_EX);
}

if (!extension_loaded('pdo_mysql')) {
    $fail('pdo_mysql is not loaded; a real MySQL 8.0 server is required', MYSQL_GATE_EXIT_BLOCKED);
}

$host = (string) (getenv('TEST_DB_HOST') ?: 'localhost');
$port = (int) (getenv('TEST_DB_PORT') ?: 3306);
$username = (string) (getenv('TEST_DB_USERNAME') ?: 'root');
$password = (string) (getenv('TEST_DB_PASSWORD') ?: '');
$database = (string) (getenv('MYSQL_GATE_DATABASE') ?: 'sirocommerce_migration_gate');

// The gate drops and recreates its database: never let it point at a
// production, staging, or shared test database.
$protected = ['mysql', 'information_schema', 'performance_schema', 'sys', 'siro_sales', 'sirocommerce', 'sirocommerce_test', 'siroerp_test', 'siroerp_repro'];
if (preg_match('/^[A-Za-z0-9_]+$/', $database) !== 1 || in_array(strtolower($database), $protected, true)) {
    $fail('refusing to run against database "' . $database . '"; set MYSQL_GATE_DATABASE to a dedicated gate database name', MYSQL_GATE_EXIT_BLOCKED);
}
$report['database'] = $database;

try {
    $server = new PDO(
        sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, $port),
        $username,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (Throwable $e) {
    $fail('MySQL connection failed (' . $host . ':' . $port . '): ' . $e->getMessage(), MYSQL_GATE_EXIT_BLOCKED);
}

$versionStmt = $server->query('SELECT VERSION()');
if (!$versionStmt instanceof PDOStatement) {
    $fail('could not read MySQL server version', MYSQL_GATE_EXIT_BLOCKED);
}
$versionValue = $versionStmt->fetchColumn();
if (!is_string($versionValue)) {
    $fail('could not read MySQL server version', MYSQL_GATE_EXIT_BLOCKED);
}
$version = $versionValue;
$report['mysql_version'] = $version;
if (preg_match('/^8\./', $version) !== 1) {
    $fail('MySQL 8.0 is required; server reports "' . $version . '"', MYSQL_GATE_EXIT_BLOCKED);
}
echo 'mysql-migrations: server ' . $version . ' at ' . $host . ':' . $port . PHP_EOL;

// Recreate a fresh gate database. Production deploy runs migrations with
// STRICT_TRANS_TABLES, so pin the session to the production sql_mode even
// if this server's default is laxer.
$server->exec('DROP DATABASE IF EXISTS `' . $database . '`');
$server->exec('CREATE DATABASE `' . $database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$server = null;

Database::purgeAll();
Schema::resetPdo();
Database::configure([
    'driver' => 'mysql',
    'host' => $host,
    'port' => $port,
    'database' => $database,
    'username' => $username,
    'password' => $password,
    'charset' => 'utf8mb4',
]);
$pdo = Database::connection();
$pdo->exec("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");

// --- Core migrations (backend/database/migrations/*.php) -----------------
$coreFiles = glob($backend . '/database/migrations/*.php') ?: [];
sort($coreFiles);
$report['core']['total'] = count($coreFiles);
foreach ($coreFiles as $file) {
    try {
        $migration = require $file;
        if (is_object($migration) && method_exists($migration, 'up')) {
            $migration->up();
        }
        $report['core']['migrated']++;
    } catch (Throwable $e) {
        $report['core']['failed'] = ['file' => basename($file), 'error' => $e->getMessage()];
        $fail('core migration ' . basename($file) . ' failed on MySQL 8.0: ' . $e->getMessage());
    }
}
echo 'mysql-migrations: core ' . $report['core']['migrated'] . '/' . $report['core']['total'] . ' OK' . PHP_EOL;

// --- Extension migrations (all discovered extensions) --------------------
$classes = ExtensionDiscovery::classes($backend);
$report['extensions']['discovered'] = count($classes);
$coveredDirs = [];
foreach ($classes as $class) {
    try {
        $dir = ExtensionMigrationRunner::extensionDir($class);
        if ($dir === null) continue;
        $coveredDirs[] = realpath($dir) ?: $dir;
        $files = ExtensionMigrationRunner::files($dir);
        if ($files === []) continue;
        $report['extensions']['with_migrations']++;
        $result = ExtensionMigrationRunner::migrate($class::id(), $dir);
        $report['extensions']['migrated'] += count($result['migrated']);
        $report['extensions']['skipped'] += count($result['skipped']);
    } catch (Throwable $e) {
        $report['extensions']['failed'] = ['extension' => $class, 'error' => $e->getMessage()];
        $fail('extension migration ' . $class . ' failed on MySQL 8.0: ' . $e->getMessage());
    }
}

// Coverage cross-check: every migrations/ directory in the tree must be
// owned by a discovered extension, otherwise the gate would silently skip
// a package that production can enable.
$dirs = array_merge(
    glob($backend . '/app/Extensions/*/migrations', GLOB_ONLYDIR) ?: [],
    glob($backend . '/app/Extensions/*/*/migrations', GLOB_ONLYDIR) ?: []
);
$uncovered = [];
foreach ($dirs as $dir) {
    $real = realpath($dir) ?: $dir;
    if (in_array(dirname($real), $coveredDirs, true)) continue;
    if ((glob($dir . '/*.php') ?: []) === []) continue;
    $uncovered[] = $dir;
}
if ($uncovered !== []) {
    $report['extensions']['failed'] = ['uncovered_migration_dirs' => $uncovered];
    $fail('migration directories with no discovered extension (gate would skip them): ' . implode(', ', $uncovered));
}
echo 'mysql-migrations: extensions ' . $report['extensions']['with_migrations'] . ' with migrations, '
    . $report['extensions']['migrated'] . ' migrated, ' . $report['extensions']['skipped'] . ' skipped' . PHP_EOL;

// --- Post-check: the 64-char identifier invariant, read back from MySQL --
// Execution above already fails on an over-long name (error 1059), but
// assert the invariant explicitly so the report names it.
$tablesStmt = $pdo->query('SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\'');
if (!$tablesStmt instanceof PDOStatement) {
    $fail('could not list tables in the gate database');
}
$tables = $tablesStmt->fetchAll(PDO::FETCH_COLUMN);
$report['tables'] = count($tables);
$namesStmt = $pdo->query(
    'SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()'
);
if (!$namesStmt instanceof PDOStatement) {
    $fail('could not read index names from information_schema');
}
$names = $namesStmt->fetchAll(PDO::FETCH_COLUMN);
$violations = [];
$longest = 0;
foreach ($names as $name) {
    if (!is_string($name)) continue;
    $longest = max($longest, strlen($name));
    if (strlen($name) > 64) $violations[] = $name;
}
$report['longest_index_name'] = $longest;
$report['index_name_violations'] = array_values(array_unique($violations));
if ($violations !== []) {
    $fail('index/constraint names over 64 chars on MySQL: ' . implode(', ', array_unique($violations)));
}

$report['status'] = 'PASS';
$report['finished_at_utc'] = gmdate('c');
writeMysqlGateEvidence($report);
echo 'mysql-migrations: PASS (' . $report['tables'] . ' tables, longest index name ' . $longest . ' chars, MySQL ' . $version . ')' . PHP_EOL;
exit(MYSQL_GATE_EXIT_PASS);
