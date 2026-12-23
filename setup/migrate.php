<?php
declare(strict_types=1);

/**
 * Schema migration runner (CLI only).
 *   php setup/migrate.php            apply schema.sql + pending migrations
 *   php setup/migrate.php --fresh    drop and recreate the database first
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';
require BASE_PATH . '/config/env.php';

$config = require BASE_PATH . '/config/database.php';
$fresh = in_array('--fresh', $argv, true);
$dbName = (string) $config['database'];

if (!preg_match('/^[A-Za-z0-9_]+$/', $dbName)) {
    fwrite(STDERR, "Invalid database name: {$dbName}\n");
    exit(1);
}

try {
    $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $config['host'], (int) $config['port']);
    $pdo = new PDO($dsn, $config['username'], $config['password'] ?? '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => true,
    ]);

    if ($fresh) {
        $pdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
        echo "Dropped database `{$dbName}`\n";
    }
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE `{$dbName}`");

    $statements = split_sql_file(BASE_PATH . '/setup/database/schema.sql');
    foreach ($statements as $index => $statement) {
        try {
            $pdo->exec($statement);
        } catch (Throwable $e) {
            fwrite(STDERR, sprintf("Schema error in statement #%d: %s\nSQL: %s\n", $index + 1, $e->getMessage(), substr($statement, 0, 300)));
            exit(1);
        }
    }
    echo 'Schema applied (' . count($statements) . " statements)\n";

    // Apply incremental migrations when the ledger table exists / can be created.
    $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(191) NOT NULL PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');

    // Baseline schema.sql already creates the latest structure; mark it as migrated.
    $pdo->exec("INSERT IGNORE INTO schema_migrations (version) VALUES ('000_schema_v2')");

    $migrationsDir = BASE_PATH . '/setup/database/migrations';
    if (is_dir($migrationsDir)) {
        $files = glob($migrationsDir . '/*.sql') ?: [];
        sort($files);
        foreach ($files as $file) {
            $version = basename($file);
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM schema_migrations WHERE version = ?');
            $stmt->execute([$version]);
            if ((int) $stmt->fetchColumn() > 0) {
                continue;
            }
            echo "Applying {$version}...\n";
            foreach (split_sql_file($file) as $statement) {
                $pdo->exec($statement);
            }
            $ins = $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)');
            $ins->execute([$version]);
        }
    }

    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    echo "Migrations complete.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}

/**
 * Split a SQL file into statements on ';' at end of line, respecting quotes and comments.
 *
 * @return string[]
 */
function split_sql_file(string $path): array
{
    $sql = file_get_contents($path);
    if ($sql === false) {
        throw new RuntimeException("Cannot read {$path}");
    }

    $statements = [];
    $buffer = '';
    $inSingle = false;
    $inDouble = false;
    $inBacktick = false;
    $len = strlen($sql);

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = $sql[$i + 1] ?? '';

        if (!$inSingle && !$inDouble && !$inBacktick) {
            if ($ch === '-' && $next === '-') {
                // Line comment
                $end = strpos($sql, "\n", $i);
                if ($end === false) {
                    break;
                }
                $i = $end;
                $buffer .= "\n";
                continue;
            }
            if ($ch === '#') {
                $end = strpos($sql, "\n", $i);
                if ($end === false) {
                    break;
                }
                $i = $end;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                if ($end === false) {
                    break;
                }
                $i = $end + 1;
                continue;
            }
        }

        $escaped = ($i > 0 && $sql[$i - 1] === '\\');
        if ($ch === "'" && !$inDouble && !$inBacktick && !$escaped) {
            $inSingle = !$inSingle;
        } elseif ($ch === '"' && !$inSingle && !$inBacktick && !$escaped) {
            $inDouble = !$inDouble;
        } elseif ($ch === '`' && !$inSingle && !$inDouble) {
            $inBacktick = !$inBacktick;
        }

        if ($ch === ';' && !$inSingle && !$inDouble && !$inBacktick) {
            $trimmed = trim($buffer);
            if ($trimmed !== '') {
                $statements[] = $trimmed;
            }
            $buffer = '';
            continue;
        }

        $buffer .= $ch;
    }

    $trimmed = trim($buffer);
    if ($trimmed !== '') {
        $statements[] = $trimmed;
    }

    return $statements;
}
