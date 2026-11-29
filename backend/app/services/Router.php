<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Clean HTTP REST Router supporting GET, POST, PUT, PATCH, DELETE and {param} route segments.
 */
final class Router
{
    /**
     * @var array<int, array{
     *     method: string,
     *     pattern: string,
     *     regex: string,
     *     paramNames: array<int, string>,
     *     handler: callable
     * }>
     */
    private array $routes = [];

    public function get(string $path, callable $handler): void
    {
        $this->addRoute('GET', $path, $handler);
    }

    public function post(string $path, callable $handler): void
    {
        $this->addRoute('POST', $path, $handler);
    }

    public function put(string $path, callable $handler): void
    {
        $this->addRoute('PUT', $path, $handler);
    }

    public function patch(string $path, callable $handler): void
    {
        $this->addRoute('PATCH', $path, $handler);
    }

    public function delete(string $path, callable $handler): void
    {
        $this->addRoute('DELETE', $path, $handler);
    }

    public function addRoute(string $method, string $path, callable $handler): void
    {
        $normalized = '/' . trim($path, '/');
        $paramNames = [];

        $regex = preg_replace_callback(
            '/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/',
            static function (array $matches) use (&$paramNames): string {
                $paramNames[] = $matches[1];
                return '([^/]+)';
            },
            $normalized
        );

        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $normalized,
            'regex' => '#^' . $regex . '$#',
            'paramNames' => $paramNames,
            'handler' => $handler,
        ];
    }

    public function dispatch(string $requestMethod, string $requestUri): void
    {
        $method = strtoupper($requestMethod);
        $path = parse_url($requestUri, PHP_URL_PATH) ?: '/';

        $apiPos = strpos($path, '/api/');
        if ($apiPos !== false) {
            $path = substr($path, $apiPos);
        } elseif (str_ends_with($path, '/api')) {
            $path = '/api';
        }

        if (isset($_GET['route']) && is_string($_GET['route']) && $_GET['route'] !== '') {
            $path = '/' . ltrim($_GET['route'], '/');
        }

        $normalizedPath = '/' . trim($path, '/');
        $pathMatchedDifferentMethod = false;

        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $normalizedPath, $matches)) {
                if ($route['method'] !== $method) {
                    $pathMatchedDifferentMethod = true;
                    continue;
                }

                array_shift($matches);
                $params = [];
                foreach ($route['paramNames'] as $idx => $name) {
                    $params[$name] = $matches[$idx] ?? null;
                }

                ($route['handler'])($params);
                return;
            }
        }

        if ($pathMatchedDifferentMethod) {
            Response::error('Method Not Allowed', 405);
        }

        Response::error('API endpoint not found: ' . $normalizedPath, 404);
    }
}
