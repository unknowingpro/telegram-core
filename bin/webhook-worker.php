#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Webhook worker — delivers queued updates to bot webhook URLs.
 *
 * Usage:
 *   php bin/webhook-worker.php            long-running loop
 *   php bin/webhook-worker.php --once     single delivery pass, then exit
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

define('BASE_PATH', dirname(__DIR__));

require BASE_PATH . '/vendor/autoload.php';
require BASE_PATH . '/config/env.php';

use App\Core\Database;
use App\Services\WebhookService;

try {
    Database::getInstance(require BASE_PATH . '/config/database.php');
} catch (Throwable $e) {
    fwrite(STDERR, 'Database connection failed: ' . $e->getMessage() . "\n");
    exit(1);
}

$once = in_array('--once', $argv ?? [], true);
$worker = new WebhookService();

if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    $shutdown = static function (int $signal) use ($worker): void {
        echo "\nSignal {$signal} received, shutting down...\n";
        $worker->stop();
    };
    pcntl_signal(SIGINT, $shutdown);
    pcntl_signal(SIGTERM, $shutdown);
}

try {
    $worker->run($once);
} catch (Throwable $e) {
    fwrite(STDERR, 'Webhook worker crashed: ' . $e->getMessage() . "\n");
    exit(1);
}
