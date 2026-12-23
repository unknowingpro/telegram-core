<?php
declare(strict_types=1);

namespace App\Core;

/**
 * HTTP router — dispatches GET/POST to controller actions.
 * Supports parameterized routes and middleware groups.
 * Bot API method names are matched case-insensitively (Telegram allows any case).
 */
class Router
{
    private array $routes = [];
    private array $groups = [];
    /** @var array<int, array<int, string>> */
    private array $middleware = [];

    public function get(string $path, string $handler): self
    {
        return $this->addRoute('GET', $path, $handler);
    }

    public function post(string $path, string $handler): self
    {
        return $this->addRoute('POST', $path, $handler);
    }

    public function match(array $methods, string $path, string $handler): self
    {
        foreach ($methods as $method) {
            $this->addRoute(strtoupper($method), $path, $handler);
        }
        return $this;
    }

    public function group(string $prefix, callable $callback, array $middleware = []): void
    {
        $this->groups[] = $prefix;
        $this->middleware[] = $middleware;

        $callback($this);

        array_pop($this->groups);
        array_pop($this->middleware);
    }

    private function addRoute(string $method, string $path, string $handler): self
    {
        $prefix = implode('', $this->groups);
        $fullPath = $prefix . $path;

        $mw = [];
        foreach ($this->middleware as $groupMiddleware) {
            if (is_array($groupMiddleware)) {
                $mw = array_merge($mw, $groupMiddleware);
            }
        }

        $this->routes[] = [
            'method' => $method,
            'path' => $fullPath,
            'handler' => $handler,
            'middleware' => array_values($mw),
        ];

        // Auto-register /bot{token}/method alongside /bot/{token}/method (Telegram canonical form)
        if (preg_match('#^/bot/\{(\w+)\}/(.+)$#', $fullPath, $m)) {
            $this->routes[] = [
                'method' => $method,
                'path' => '/bot{' . $m[1] . '}/' . $m[2],
                'handler' => $handler,
                'middleware' => array_values($mw),
            ];
        }

        return $this;
    }

    public function any(string $path, string $handler): self
    {
        return $this->match(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], $path, $handler);
    }

    public function dispatch(Request $request): Response
    {
        $method = $request->method();
        $uri = $request->uri();

        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) {
                continue;
            }

            $params = $this->matchRoute($route['path'], $uri);
            if ($params === false) {
                continue;
            }

            $request->setRouteParams($params);

            foreach ($route['middleware'] as $mw) {
                $result = $this->runMiddleware($mw, $request);
                if ($result instanceof Response) {
                    return $result;
                }
            }

            return $this->callHandler($route['handler'], $params, $request);
        }

        return Response::error('Not Found', 404);
    }

    private function matchRoute(string $pattern, string $uri): array|false
    {
        $regex = preg_replace_callback('#\{(\w+):([^}]+)\}#', static function (array $m): string {
            $name = $m[1];
            $inner = str_replace('#', '\#', $m[2]);
            return '(?P<' . $name . '>' . $inner . ')';
        }, $pattern);
        $regex = preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $regex);
        $flags = str_starts_with($pattern, '/bot') ? 'i' : '';
        $regex = '#^' . $regex . '$#' . $flags;

        if (preg_match($regex, $uri, $matches)) {
            return array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
        }

        return false;
    }

    private function callHandler(string $handler, array $params, Request $request): Response
    {
        if (!str_contains($handler, '@')) {
            throw new \RuntimeException("Invalid route handler: {$handler}");
        }
        [$controllerClass, $action] = explode('@', $handler, 2);

        $container = App::getInstance()->getContainer();
        $controller = $container->has($controllerClass)
            ? $container->make($controllerClass)
            : new $controllerClass();

        if (!method_exists($controller, $action)) {
            return Response::error('Not Found', 404);
        }

        // Legacy controllers read some params from $_REQUEST.
        foreach ($params as $key => $value) {
            $_REQUEST[$key] = $value;
        }

        return $controller->$action($request, ...array_values($params));
    }

    private function runMiddleware(string $middlewareClass, Request $request): mixed
    {
        if (!class_exists($middlewareClass)) {
            return null;
        }
        $middleware = new $middlewareClass();
        return $middleware->handle($request);
    }

    public function getRoutes(): array
    {
        return $this->routes;
    }
}
