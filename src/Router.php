<?php
namespace App;

/**
 * Tiny route table — matches method + path (with {param} segments) and
 * calls [ControllerClass, 'method']. Enough for this project's scope
 * without pulling in a full framework.
 */
class Router
{
    private array $routes = [];

    public function add(string $method, string $path, array $handler): void
    {
        $this->routes[] = compact('method', 'path', 'handler');
    }

    public function get(string $path, array $handler): void { $this->add('GET', $path, $handler); }
    public function post(string $path, array $handler): void { $this->add('POST', $path, $handler); }
    public function put(string $path, array $handler): void { $this->add('PUT', $path, $handler); }
    public function delete(string $path, array $handler): void { $this->add('DELETE', $path, $handler); }

    public function dispatch(string $method, string $uri): void
    {
        $path = parse_url($uri, PHP_URL_PATH);
        // When the API isn't served from the domain root (e.g. XAMPP's
        // htdocs/oaa-backend/public), REQUEST_URI still carries that
        // folder prefix — routes are defined from /api onward, so trim
        // anything before it instead of requiring a matching RewriteBase.
        $apiPos = strpos($path, '/api');
        if ($apiPos !== false) {
            $path = substr($path, $apiPos);
        }
        $path = rtrim($path, '/') ?: '/';

        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) {
                continue;
            }
            $pattern = preg_replace('#\{[a-zA-Z_]+\}#', '([^/]+)', $route['path']);
            $pattern = '#^' . $pattern . '$#';
            if (preg_match($pattern, $path, $matches)) {
                array_shift($matches);
                [$class, $methodName] = $route['handler'];
                $controller = new $class();
                call_user_func_array([$controller, $methodName], $matches);
                return;
            }
        }

        Response::error('Not found.', 404);
    }
}
