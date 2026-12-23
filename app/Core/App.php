<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Application bootstrap singleton: loads env/config, initializes the container,
 * dispatches the router and converts every failure into a JSON error envelope.
 */
class App
{
    private static ?self $instance = null;
    private Container $container;
    private Router $router;
    private bool $running = false;
    private bool $debug = false;

    private function __construct() {}

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function run(): void
    {
        if ($this->running) {
            return;
        }
        $this->running = true;

        require BASE_PATH . '/config/env.php';

        $config = require BASE_PATH . '/config/app.php';
        $dbConfig = require BASE_PATH . '/config/database.php';

        $this->debug = (bool) ($config['debug'] ?? false);
        error_reporting(E_ALL);
        ini_set('display_errors', $this->debug ? '1' : '0');
        ini_set('log_errors', '1');

        $this->container = new Container();
        $this->container->bind('config', $config);
        $this->container->bind('db_config', $dbConfig);
        $this->container->bind(Container::class, $this->container);

        $db = Database::getInstance($dbConfig);
        $this->container->bind(Database::class, $db);

        $this->router = new Router();
        $this->loadRoutes();

        date_default_timezone_set($config['timezone'] ?? 'UTC');

        $this->dispatch();
    }

    private function loadRoutes(): void
    {
        $routesDir = BASE_PATH . '/routes';
        $router = $this->router;
        foreach (['api.php', 'client.php', 'web.php'] as $file) {
            if (file_exists($routesDir . '/' . $file)) {
                require $routesDir . '/' . $file;
            }
        }
    }

    private function dispatch(): void
    {
        try {
            $request = Request::capture();
            $response = $this->router->dispatch($request);
        } catch (TelegramApiException $e) {
            $response = Response::error($e->getMessage(), $e->getErrorCode(), $e->getParameters());
        } catch (\InvalidArgumentException $e) {
            $message = $e->getMessage();
            if (!preg_match('/^(Bad Request|Forbidden|Conflict|Too Many Requests|Unauthorized|Not Found):?/i', $message)) {
                $message = 'Bad Request: ' . $message;
            }
            $response = Response::error($message, 400);
        } catch (\Throwable $e) {
            $this->logError($e);
            $response = Response::error('Internal Server Error', 500);
        }

        $response->send();
    }

    private function logError(\Throwable $e): void
    {
        $dir = BASE_PATH . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $line = sprintf(
            "[%s] %s: %s in %s:%d\n%s\n\n",
            gmdate('Y-m-d H:i:s'),
            get_class($e),
            $e->getMessage(),
            $e->getFile(),
            $e->getLine(),
            $this->debug ? $e->getTraceAsString() : ''
        );
        @file_put_contents($dir . '/app-' . gmdate('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
        error_log('[tg-backend] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    }

    public function getContainer(): Container
    {
        return $this->container;
    }

    public function getRouter(): Router
    {
        return $this->router;
    }
}
